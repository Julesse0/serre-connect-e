import assert from 'node:assert/strict';
import { test } from 'node:test';
import { GardeRejeu, analyserEntete, signer, verifierSignature } from '../lib/verifier.js';

const SECRET = 'whsec_test';
const T = 1765200000;
const MAINTENANT = T * 1000;
const CORPS = Buffer.from('{"type":"humidity.below_setpoint","greenhouseId":3}');

const entete = (t, corps = CORPS, secret = SECRET) => `t=${t},v1=${signer(secret, t, corps)}`;
const verifier = (surcharge = {}) =>
  verifierSignature({ secret: SECRET, entete: entete(T), corpsBrut: CORPS, maintenant: MAINTENANT, ...surcharge });

test('vecteur d\'interopérabilité fixe (partagé avec PHPUnit)', () => {
  const corps = '{"hello":"world"}';
  const attendu = '504c781a9036724988b09df90c9e4ace1a3617221752d44c68020372afefeeef';
  assert.equal(signer('whsec_test_vector', 1765200000, corps), attendu);
  const verdict = verifierSignature({
    secret: 'whsec_test_vector',
    entete: `t=1765200000,v1=${attendu}`,
    corpsBrut: Buffer.from(corps),
    maintenant: 1765200000_000,
  });
  assert.deepEqual(verdict, { ok: true, t: 1765200000 });
});

test('signature valide', () => {
  assert.deepEqual(verifier(), { ok: true, t: T });
});

test('corps altéré d\'un octet : 401', () => {
  const altere = Buffer.from(CORPS);
  altere[altere.length - 2] ^= 0x01;
  const verdict = verifier({ corpsBrut: altere });
  assert.equal(verdict.ok, false);
  assert.equal(verdict.statut, 401);
});

test('mauvais secret : 401', () => {
  assert.equal(verifier({ secret: 'whsec_autre' }).statut, 401);
});

test('horodatage trop ancien (> 300 s) : 400', () => {
  const verdict = verifier({ maintenant: MAINTENANT + 301_000 });
  assert.equal(verdict.ok, false);
  assert.equal(verdict.statut, 400);
  assert.match(verdict.raison, /horodatage/);
});

test('horodatage trop dans le futur (> 300 s) : 400', () => {
  assert.equal(verifier({ maintenant: MAINTENANT - 301_000 }).statut, 400);
});

test('tolérance : exactement 300 s est accepté', () => {
  assert.equal(verifier({ maintenant: MAINTENANT + 300_000 }).ok, true);
});

test('l\'horodatage est signé : modifier t invalide la signature', () => {
  const signature = signer(SECRET, T, CORPS);
  const verdict = verifier({ entete: `t=${T + 10},v1=${signature}` });
  assert.equal(verdict.statut, 401);
});

test('v1 non hexadécimal ou de longueur différente : 401 sans exception', () => {
  for (const v1 of ['zz'.repeat(32), 'ab', '', 'a'.repeat(63), 'a'.repeat(65), `${'a'.repeat(63)}g`]) {
    const verdict = verifier({ entete: `t=${T},v1=${v1}` });
    assert.equal(verdict.ok, false, v1);
    assert.equal(verdict.statut, 401, v1);
  }
});

test('en-tête absent ou mal formé : 400', () => {
  for (const e of [undefined, null, '', 'n importe quoi', `v1=${'a'.repeat(64)}`, `t=${T}`, `t=abc,v1=${'a'.repeat(64)}`, `t=${T},t=${T},v1=${'a'.repeat(64)}`]) {
    const verdict = verifier({ entete: e });
    assert.equal(verdict.ok, false, String(e));
    assert.equal(verdict.statut, 400, String(e));
  }
});

test('analyserEntete ignore une clé inconnue (extension) et accepte l\'ordre inversé', () => {
  assert.deepEqual(analyserEntete(`v1=${'a'.repeat(64)}, v0=zz, t=12`), { t: 12, v1: 'a'.repeat(64) });
});

test('garde anti-rejeu : rejeu exact, doublon d\'événement, expiration et bornes', () => {
  const garde = new GardeRejeu({ dureeSec: 360, maxEntrees: 2 });
  assert.equal(garde.enregistrer({ signature: 'aa', webhookId: 'evt_1' }, 0), 'nouveau');
  assert.equal(garde.enregistrer({ signature: 'aa', webhookId: 'evt_1' }, 1000), 'rejeu');
  assert.equal(garde.enregistrer({ signature: 'bb', webhookId: 'evt_1' }, 2000), 'doublon');
  // expiration : après 360 s, la même signature n'est plus mémorisée
  assert.equal(garde.enregistrer({ signature: 'aa', webhookId: 'evt_1' }, 400_000), 'nouveau');
  // bornée : la plus ancienne est évincée
  garde.enregistrer({ signature: 'cc', webhookId: 'evt_2' }, 400_001);
  garde.enregistrer({ signature: 'dd', webhookId: 'evt_3' }, 400_002);
  assert.ok(garde.signatures.size <= 2 && garde.evenements.size <= 2);
});
