#!/usr/bin/env node
// Simulateur de devices de serre : node simulateur/index.js --devices 20 --intervalle 5 --coupure 30
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { AIDE, lireArguments } from './lib/args.js';
import { Device } from './lib/device.js';
import { FileLocale } from './lib/file-locale.js';
import { provisionner } from './lib/provisionnement.js';
import { formaterResume, lancer, resumer } from './lib/simulation.js';

const horodate = () => new Date().toISOString().slice(11, 19);
const journal = (ligne) => console.log(`${horodate()} ${ligne}`);

let options;
try {
  options = lireArguments(process.argv.slice(2), process.env, fileURLToPath(new URL('./.file-locale', import.meta.url)));
} catch (erreur) {
  console.error(`${erreur.message}\n\n${AIDE}`);
  process.exit(2);
}
if (options.aide) {
  console.log(AIDE);
  process.exit(0);
}
if (!options.token) {
  console.error('Un jeton exploitant est nécessaire à l\'approvisionnement : --token <JWT> ou variable SERRE_JWT.\n(docker compose exec -T web php bin/console app:dev-jwt:print --raw)');
  process.exit(2);
}
if (options.duree > 0 && options.coupure > 0 && options.duree < options.debutCoupure + options.coupure) {
  console.warn('Attention : --duree se termine avant la fin de la coupure ; le vidage final aura lieu à l\'arrêt.');
}

const runId = Date.now().toString(36);
journal(`Approvisionnement de ${options.devices} device(s) sur ${options.api} (run ${runId})…`);

let provisionnes;
try {
  provisionnes = await provisionner({ api: options.api, token: options.token, devices: options.devices, runId, journal });
} catch (erreur) {
  console.error(`Approvisionnement impossible : ${erreur.message}`);
  process.exit(1);
}

const devices = provisionnes.map(
  (p) =>
    new Device({
      ...p,
      api: options.api,
      lotMax: options.lotMax,
      rejouer: options.rejouer,
      file: new FileLocale(join(options.fileLocale, runId, `d${String(p.index).padStart(2, '0')}.json`)),
      journal,
    }),
);

const arret = new AbortController();
process.on('SIGINT', () => {
  journal('Arrêt demandé…');
  arret.abort();
});

journal(`Simulation : un relevé toutes les ${options.intervalle} s, ${options.duree > 0 ? `durée ${options.duree} s` : 'jusqu\'à Ctrl+C'}${options.coupure > 0 ? `, coupure de ${options.coupure} s après ${options.debutCoupure} s` : ''}.`);
await lancer({ devices, intervalle: options.intervalle, coupure: options.coupure, debutCoupure: options.debutCoupure, duree: options.duree, signal: arret.signal, journal });

const resume = resumer(devices);
console.log(`\n${formaterResume(resume)}`);
process.exit(resume.arretes > 0 ? 1 : 0);
