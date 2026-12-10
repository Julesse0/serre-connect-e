import { parseArgs } from 'node:util';

export const AIDE = `Simulateur de devices de serre.

Usage : node simulateur/index.js --devices 20 --intervalle 5 --coupure 30

Options :
  --devices N          nombre de devices (une serre, trois capteurs et une clé d'API chacun) [5]
  --intervalle S       secondes entre deux relevés [5]
  --coupure S          durée de la coupure réseau simulée, 0 = aucune [0]
  --debut-coupure S    délai entre le démarrage et le début de la coupure [10]
  --duree S            durée totale, 0 = jusqu'à Ctrl+C [début + coupure + 6 intervalles]
  --api URL            racine de l'API [http://localhost:3000]
  --token JWT          jeton exploitant, utilisé uniquement pour l'approvisionnement (ou env SERRE_JWT)
  --lot-max N          taille maximale d'un lot envoyé [500]
  --file-locale DIR    dossier de la file locale [simulateur/.file-locale]
  --rejouer            renvoie chaque lot accepté une seconde fois (démonstration d'idempotence)
  --aide               affiche cette aide
`;

function nombre(nom, valeur, { min, entier = true }) {
  const n = Number(valeur);
  if (valeur === '' || !Number.isFinite(n) || (entier && !Number.isInteger(n)) || n < min) {
    throw new Error(`--${nom} doit être ${entier ? 'un entier' : 'un nombre'} supérieur ou égal à ${min} (reçu : ${valeur}).`);
  }
  return n;
}

/** @returns {object} options validées ; lève une Error au message lisible si une valeur est invalide. */
export function lireArguments(argv, env = {}, dossierParDefaut = '.file-locale') {
  const { values } = parseArgs({
    args: argv,
    options: {
      devices: { type: 'string', default: '5' },
      intervalle: { type: 'string', default: '5' },
      coupure: { type: 'string', default: '0' },
      'debut-coupure': { type: 'string', default: '10' },
      duree: { type: 'string' },
      api: { type: 'string', default: 'http://localhost:3000' },
      token: { type: 'string' },
      'lot-max': { type: 'string', default: '500' },
      'file-locale': { type: 'string', default: dossierParDefaut },
      rejouer: { type: 'boolean', default: false },
      aide: { type: 'boolean', default: false },
    },
    strict: true,
  });

  const intervalle = nombre('intervalle', values.intervalle, { min: 0.001, entier: false });
  const coupure = nombre('coupure', values.coupure, { min: 0, entier: false });
  const debutCoupure = nombre('debut-coupure', values['debut-coupure'], { min: 0, entier: false });
  const dureeParDefaut = (coupure > 0 ? debutCoupure + coupure : 0) + 6 * intervalle;

  return {
    aide: values.aide,
    devices: nombre('devices', values.devices, { min: 1 }),
    intervalle,
    coupure,
    debutCoupure,
    duree: values.duree === undefined ? dureeParDefaut : nombre('duree', values.duree, { min: 0, entier: false }),
    api: values.api.replace(/\/+$/, ''),
    token: values.token ?? env.SERRE_JWT ?? null,
    lotMax: nombre('lot-max', values['lot-max'], { min: 1 }),
    fileLocale: values['file-locale'],
    rejouer: values.rejouer,
  };
}
