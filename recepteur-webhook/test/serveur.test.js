import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { creerServeur } from '../lib/serveur.js';
import { signer } from '../lib/verifier.js';

const SECRET = 'whsec_serveur';
const T = 1765200000;
let serveur;
let base;
let maintenant = T * 1000;

before(async () => {
  serveur = creerServeur({ secret: SECRET, maintenant: () => maintenant, journal: () => {} });
  await new Promise((resolve) => serveur.listen(0, '127.0.0.1', resolve));
  base = `http://127.0.0.1:${serveur.address().port}/webhook`;
});
after(() => new Promise((resolve) => serveur.close(resolve)));

async function envoyer({ corps, t = T, id = 'evt_1', entete, secret = SECRET }) {
  const reponse = await fetch(base, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Webhook-Id': id,
      'Webhook-Signature': entete ?? `t=${t},v1=${signer(secret, t, corps)}`,
    },
    body: corps,
  });
  return { statut: reponse.status, corps: await reponse.json(), type: reponse.headers.get('content-type') };
}

test('requête signée valide : 200 received', async () => {
  const r = await envoyer({ corps: '{"type":"humidity.below_setpoint"}', id: 'evt_valide' });
  assert.equal(r.statut, 200);
  assert.deepEqual(r.corps, { received: true });
});

test('corps altéré : 401 problem+json', async () => {
  const signe = '{"type":"humidity.below_setpoint","value":10}';
  const t = T;
  const r = await envoyer({ corps: signe.replace('10', '99'), entete: `t=${t},v1=${signer(SECRET, t, signe)}`, id: 'evt_altere' });
  assert.equal(r.statut, 401);
  assert.match(r.type, /application\/problem\+json/);
});

test('rejeu exact de la même requête : 409', async () => {
  const requete = { corps: '{"type":"x"}', id: 'evt_rejeu' };
  assert.equal((await envoyer(requete)).statut, 200);
  const rejeu = await envoyer(requete);
  assert.equal(rejeu.statut, 409);
  assert.match(rejeu.type, /application\/problem\+json/);
});

test('rejeu tardif d\'une requête capturée : 400 horodatage hors tolérance', async () => {
  const requete = { corps: '{"type":"y"}', id: 'evt_tardif' };
  assert.equal((await envoyer(requete)).statut, 200);
  maintenant = (T + 301) * 1000;
  try {
    assert.equal((await envoyer(requete)).statut, 400);
  } finally {
    maintenant = T * 1000;
  }
});

test('même Webhook-Id, nouvelle signature (retry légitime) : 200 duplicate', async () => {
  const corps = '{"type":"z"}';
  assert.equal((await envoyer({ corps, id: 'evt_retry', t: T })).statut, 200);
  const r = await envoyer({ corps, id: 'evt_retry', t: T + 5 });
  assert.equal(r.statut, 200);
  assert.deepEqual(r.corps, { duplicate: true });
});

test('en-tête absent : 400 ; mauvaise route : 404 ; mauvaise méthode : 405', async () => {
  const sans = await fetch(base, { method: 'POST', body: '{}' });
  assert.equal(sans.status, 400);
  const route = await fetch(base.replace('/webhook', '/autre'), { method: 'POST' });
  assert.equal(route.status, 404);
  const methode = await fetch(base);
  assert.equal(methode.status, 405);
});

test('échec volontaire : les n premières requêtes reçoivent le statut forcé', async () => {
  const faillible = creerServeur({ secret: SECRET, maintenant: () => maintenant, statutForce: 503, echecsInitiaux: 2, journal: () => {} });
  await new Promise((resolve) => faillible.listen(0, '127.0.0.1', resolve));
  const url = `http://127.0.0.1:${faillible.address().port}/webhook`;
  try {
    const corps = '{"type":"retry"}';
    const appel = () =>
      fetch(url, { method: 'POST', headers: { 'Webhook-Id': 'evt_f', 'Webhook-Signature': `t=${T},v1=${signer(SECRET, T, corps)}` }, body: corps }).then((r) => r.status);
    assert.deepEqual([await appel(), await appel(), await appel()], [503, 503, 200]);
  } finally {
    await new Promise((resolve) => faillible.close(resolve));
  }
});
