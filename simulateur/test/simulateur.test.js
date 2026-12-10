import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, test } from 'node:test';
import { lireArguments } from '../lib/args.js';
import { Device, horodatage } from '../lib/device.js';
import { FileLocale } from '../lib/file-locale.js';
import { delaiRetryAfter } from '../lib/http.js';
import { provisionner } from '../lib/provisionnement.js';
import { estCoupe, lancer, resumer } from '../lib/simulation.js';
import { accepter, demarrerServeurFactice } from './serveur-factice.js';

const DEBUT = Date.parse('2026-12-10T10:00:00Z');
const SENSORS = [
  { id: 11, type: 'air_temperature' },
  { id: 12, type: 'air_humidity' },
  { id: 13, type: 'soil_humidity' },
];

let dossier;
let serveur;
beforeEach(() => {
  dossier = mkdtempSync(join(tmpdir(), 'simulateur-'));
});
afterEach(async () => {
  rmSync(dossier, { recursive: true, force: true });
  if (serveur) await serveur.arreter();
  serveur = null;
});

/** Device avec horloge injectable (avance via `horloge.t += ms`) et aléatoire déterministe. */
function creerDevice(surcharge = {}) {
  const horloge = { t: DEBUT };
  const device = new Device({
    index: 3,
    greenhouseId: 7,
    sensors: SENSORS,
    apiKey: 'dev_test',
    api: serveur?.url ?? 'http://127.0.0.1:1',
    file: new FileLocale(join(dossier, 'd03.json')),
    maintenant: () => horloge.t,
    aleatoire: () => 0.5,
    ...surcharge,
  });
  return { device, horloge };
}
const avancer = (horloge, ms) => {
  horloge.t += ms;
};
const mesuresRecues = () => serveur.requetes.flatMap((r) => r.corps.measurements);

describe('file locale', () => {
  test('persistance, relecture et découpage en tranches', () => {
    const chemin = join(dossier, 'sous', 'd01.json');
    const mesures = Array.from({ length: 7 }, (_, i) => ({ sensorId: 1, value: i, measuredAt: horodatage(DEBUT + i * 1000) }));
    const file = new FileLocale(chemin);
    file.ajouter(mesures);

    const relue = new FileLocale(chemin);
    assert.equal(relue.taille, 7);
    assert.deepEqual(relue.tranches(3).map((t) => t.length), [3, 3, 1]);
    assert.deepEqual(relue.tranche(2), mesures.slice(0, 2));

    relue.retirer(2);
    assert.deepEqual(new FileLocale(chemin).tranche(1), [mesures[2]]);
    assert.deepEqual(readdirSync(join(dossier, 'sous')), ['d01.json'], 'aucun fichier temporaire ne subsiste');
  });
});

describe('device', () => {
  test('un relevé produit une mesure par capteur, horodatée en RFC 3339 UTC sans millisecondes', () => {
    const { device } = creerDevice();
    device.releve();
    const mesures = device.file.tranche(10);
    assert.equal(mesures.length, 3);
    for (const m of mesures) assert.equal(m.measuredAt, '2026-12-10T10:00:00Z');
    assert.deepEqual(mesures.map((m) => m.value), [21, 60, 55]);
  });

  test('coupure : aucune requête pendant la coupure, puis toutes les mesures arrivent dans l\'ordre', async () => {
    serveur = await demarrerServeurFactice(accepter);
    const { device, horloge } = creerDevice({ lotMax: 4 });

    for (let i = 0; i < 4; i += 1) {
      await device.tick({ coupe: true });
      avancer(horloge, 5000);
    }
    assert.equal(serveur.requetes.length, 0, 'rien n\'est envoyé pendant la coupure');
    assert.equal(device.file.taille, 12);
    assert.equal(new FileLocale(join(dossier, 'd03.json')).taille, 12, 'la file est persistée sur disque');

    await device.tick({ coupe: false });
    assert.equal(device.file.taille, 0);
    assert.equal(serveur.requetes.length, 4, '15 mesures en lots de 4 au plus');
    for (const r of serveur.requetes) assert.ok(r.corps.measurements.length <= 4);

    const recues = mesuresRecues();
    assert.equal(recues.length, 15);
    const dates = recues.map((m) => m.measuredAt);
    assert.deepEqual(dates, [...dates].sort(), 'ordre chronologique conservé');
    assert.equal(device.stats.acceptees, 15);
  });

  test('chaque requête porte la clé d\'API et jamais de jeton Bearer', async () => {
    serveur = await demarrerServeurFactice(accepter);
    const { device } = creerDevice();
    await device.tick();
    const [requete] = serveur.requetes;
    assert.equal(requete.url, '/v1/greenhouses/7/measurements');
    assert.equal(requete.entetes['x-api-key'], 'dev_test');
    assert.equal(requete.entetes.authorization, undefined);
  });

  test('503 : le lot est conservé, puis renvoyé au retour du serveur sans rien perdre', async () => {
    serveur = await demarrerServeurFactice((requete, rang) => (rang === 0 ? { statut: 503, corps: { title: 'Indisponible' } } : accepter(requete)));
    const { device, horloge } = creerDevice();

    await device.tick();
    assert.equal(serveur.requetes.length, 1);
    assert.equal(device.file.taille, 3, 'le lot refusé reste en file');
    assert.equal(device.stats.echecsTemporaires, 1);

    avancer(horloge, 100); // encore dans le backoff : relevé ajouté, mais aucun renvoi
    await device.tick();
    assert.equal(serveur.requetes.length, 1);
    assert.equal(device.file.taille, 6);

    avancer(horloge, 60_000);
    await device.tick();
    assert.equal(serveur.requetes.length, 2);
    assert.equal(device.file.taille, 0);
    assert.equal(serveur.requetes[1].corps.measurements.length, 9, 'le lot refusé est renvoyé avec les relevés suivants');
    assert.deepEqual(serveur.requetes[1].corps.measurements.slice(0, 3), serveur.requetes[0].corps.measurements, 'mêmes mesures, mêmes horodatages');
  });

  test('erreur réseau : lot conservé, aucune exception', async () => {
    const { device } = creerDevice({ api: 'http://127.0.0.1:1' });
    await device.tick();
    assert.equal(device.file.taille, 3);
    assert.equal(device.stats.echecsTemporaires, 1);
  });

  test('401 : le device s\'arrête et ne renvoie plus rien, ses mesures restent en file', async () => {
    serveur = await demarrerServeurFactice(() => ({ statut: 401, corps: { title: 'Non authentifié' } }));
    const { device, horloge } = creerDevice();

    await device.tick();
    assert.equal(device.arrete, true);
    assert.equal(device.file.taille, 3);

    avancer(horloge, 120_000);
    await device.tick();
    await device.tick();
    assert.equal(serveur.requetes.length, 1, 'plus aucune requête après l\'arrêt');
    assert.equal(device.file.taille, 3, 'pas de nouveau relevé non plus');
  });

  test('429 : le délai Retry-After est respecté avant tout renvoi', async () => {
    serveur = await demarrerServeurFactice((requete, rang) =>
      rang === 0 ? { statut: 429, entetes: { 'Retry-After': '2' }, corps: { title: 'Trop de requêtes' } } : accepter(requete),
    );
    const { device, horloge } = creerDevice();

    await device.tick();
    assert.equal(serveur.requetes.length, 1);

    avancer(horloge, 1000);
    await device.tick();
    assert.equal(serveur.requetes.length, 1, 'à +1 s : encore dans le délai Retry-After');

    avancer(horloge, 1000);
    await device.tick();
    assert.equal(serveur.requetes.length, 2, 'à +2 s : renvoi autorisé');
    assert.equal(device.file.taille, 0);
    assert.equal(serveur.requetes[1].corps.measurements.length, 9, 'les 3 relevés (dont celui du lot refusé) partent ensemble');
  });

  test('lot rejeté définitivement (422) : journalisé et retiré, la file ne se bloque pas', async () => {
    serveur = await demarrerServeurFactice((requete, rang) => (rang === 0 ? { statut: 422, corps: { detail: 'Capteur inconnu' } } : accepter(requete)));
    const { device, horloge } = creerDevice();

    await device.tick();
    assert.equal(device.file.taille, 0);
    assert.equal(device.stats.tranchesRejetees, 1);
    assert.equal(device.stats.mesuresRejetees, 3);

    avancer(horloge, 5000);
    await device.tick();
    assert.equal(device.stats.acceptees, 3);
  });

  test('--rejouer : le lot renvoyé est compté comme doublon (réponse du serveur)', async () => {
    const vus = new Set();
    serveur = await demarrerServeurFactice((requete) => {
      const mesures = requete.corps.measurements;
      const nouveaux = mesures.filter((m) => !vus.has(`${m.sensorId}|${m.measuredAt}`));
      for (const m of mesures) vus.add(`${m.sensorId}|${m.measuredAt}`);
      return { statut: 201, corps: { accepted: nouveaux.length, duplicates: mesures.length - nouveaux.length } };
    });
    const { device } = creerDevice({ rejouer: true });
    await device.tick();
    assert.equal(serveur.requetes.length, 2);
    assert.equal(device.stats.acceptees, 3);
    assert.equal(device.stats.doublons, 3);
  });
});

describe('simulation', () => {
  test('estCoupe : fenêtre [début, début + durée[', () => {
    const o = { debutCoupure: 10, coupure: 30 };
    assert.equal(estCoupe(9_999, o), false);
    assert.equal(estCoupe(10_000, o), true);
    assert.equal(estCoupe(39_999, o), true);
    assert.equal(estCoupe(40_000, o), false);
    assert.equal(estCoupe(15_000, { debutCoupure: 10, coupure: 0 }), false);
  });

  test('lancer : cadence les ticks, coupe le réseau puis vide la file (horloge simulée)', async () => {
    serveur = await demarrerServeurFactice(accepter);
    const { device, horloge } = creerDevice();
    const dormir = async (ms) => avancer(horloge, ms);

    await lancer({ devices: [device], intervalle: 5, coupure: 10, debutCoupure: 10, duree: 30, signal: new AbortController().signal, maintenant: () => horloge.t, dormir });

    // ticks à 0, 5, 10, 15, 20, 25, 30 s ; coupure de 10 s à 20 s exclu → ticks 10 et 15 non envoyés
    assert.equal(device.stats.generees, 21);
    assert.equal(device.file.taille, 0);
    assert.equal(mesuresRecues().length, 21);
    const requetesPendantCoupure = serveur.requetes.filter((r) => ['2026-12-10T10:00:10Z', '2026-12-10T10:00:15Z'].includes(r.corps.measurements[0].measuredAt));
    assert.equal(requetesPendantCoupure.length, 1, 'les 2 relevés de la coupure partent ensemble, après son retour');
    assert.equal(resumer([device]).acceptees, 21);
  });
});

describe('approvisionnement', () => {
  test('crée serre, capteurs et clé par device, avec le jeton exploitant', async () => {
    let n = 0;
    serveur = await demarrerServeurFactice((requete) => {
      n += 1;
      if (requete.url.endsWith('/device-keys')) return { statut: 201, corps: { id: n, prefix: 'dev_ab', apiKey: `dev_secret_${n}` } };
      return { statut: 201, corps: { id: n } };
    });
    const resultat = await provisionner({ api: serveur.url, token: 'jwt-exploitant', devices: 2, runId: 'run1' });

    assert.equal(resultat.length, 2);
    assert.deepEqual(resultat[0].sensors.map((s) => s.type), ['air_temperature', 'air_humidity', 'soil_humidity']);
    assert.match(resultat[0].apiKey, /^dev_secret_/);
    assert.equal(serveur.requetes.length, 10);
    for (const r of serveur.requetes) assert.equal(r.entetes.authorization, 'Bearer jwt-exploitant');
    assert.equal(serveur.requetes[1].corps.hardwareId, 'sim-run1-d01-air_temperature');
  });

  test('429 : attend Retry-After avant de réessayer', async () => {
    serveur = await demarrerServeurFactice((requete, rang) => {
      if (rang === 0) return { statut: 429, entetes: { 'Retry-After': '7' }, corps: { title: 'Trop de requêtes' } };
      if (requete.url.endsWith('/device-keys')) return { statut: 201, corps: { id: 9, apiKey: 'dev_k' } };
      return { statut: 201, corps: { id: rang } };
    });
    const attentes = [];
    const resultat = await provisionner({ api: serveur.url, token: 't', devices: 1, runId: 'r', dormir: async (ms) => attentes.push(ms) });
    assert.deepEqual(attentes, [7000]);
    assert.equal(resultat.length, 1);
    assert.equal(serveur.requetes.length, 6, 'la requête refusée est rejouée');
  });

  test('jeton refusé : message explicite', async () => {
    serveur = await demarrerServeurFactice(() => ({ statut: 401, corps: { title: 'Non authentifié' } }));
    await assert.rejects(provisionner({ api: serveur.url, token: 'mauvais', devices: 1, runId: 'r' }), /Jeton exploitant refusé/);
  });
});

describe('arguments et utilitaires', () => {
  test('valeurs par défaut et durée par défaut', () => {
    const o = lireArguments(['--devices', '20', '--intervalle', '5', '--coupure', '30'], {}, '/tmp/x');
    assert.equal(o.devices, 20);
    assert.equal(o.coupure, 30);
    assert.equal(o.duree, 10 + 30 + 6 * 5);
    assert.equal(o.lotMax, 500);
    assert.equal(o.token, null);
    assert.equal(lireArguments([], { SERRE_JWT: 'abc' }, '/tmp/x').token, 'abc');
  });

  test('valeurs invalides refusées', () => {
    assert.throws(() => lireArguments(['--devices', '0'], {}, '.'), /--devices/);
    assert.throws(() => lireArguments(['--intervalle', 'abc'], {}, '.'), /--intervalle/);
    assert.throws(() => lireArguments(['--inconnue'], {}, '.'));
  });

  test('Retry-After : secondes, date HTTP, valeur illisible', () => {
    assert.equal(delaiRetryAfter('3'), 3000);
    assert.equal(delaiRetryAfter('Thu, 10 Dec 2026 10:00:05 GMT', DEBUT), 5000);
    assert.equal(delaiRetryAfter('bientôt'), null);
    assert.equal(delaiRetryAfter(null), null);
  });
});
