import { setTimeout as attendre } from 'node:timers/promises';

/** La coupure simulée couvre [debutCoupure, debutCoupure + coupure[ secondes après le démarrage. */
export function estCoupe(ecouleMs, { debutCoupure, coupure }) {
  return coupure > 0 && ecouleMs >= debutCoupure * 1000 && ecouleMs < (debutCoupure + coupure) * 1000;
}

const dormirInterruptible = (ms, signal) => attendre(ms, undefined, { signal }).catch(() => {});

/**
 * Cadence les ticks de tous les devices, du démarrage à `duree` secondes (0 = jusqu'à l'arrêt du signal),
 * puis tente un dernier vidage des files.
 */
export async function lancer({ devices, intervalle, coupure, debutCoupure, duree, signal, maintenant = Date.now, dormir = dormirInterruptible, journal = () => {} }) {
  const intervalleMs = intervalle * 1000;
  const debut = maintenant();
  let prochain = debut;
  let etaitCoupe = false;

  while (!signal.aborted) {
    const ecoule = maintenant() - debut;
    const coupe = estCoupe(ecoule, { debutCoupure, coupure });
    if (coupe && !etaitCoupe) journal(`--- coupure réseau simulée pendant ${coupure} s ---`);
    if (!coupe && etaitCoupe) journal('--- réseau rétabli ---');
    etaitCoupe = coupe;

    await Promise.all(devices.map((device) => device.tick({ coupe })));

    prochain += intervalleMs;
    if (duree > 0 && prochain - debut > duree * 1000) break;
    await dormir(Math.max(0, prochain - maintenant()), signal);
  }

  // Dernier vidage : le device « revient » même si la coupure simulée n'était pas terminée.
  await Promise.all(devices.map((device) => device.vider()));
}

export function resumer(devices) {
  const total = { devices: devices.length, generees: 0, acceptees: 0, doublons: 0, fileMax: 0, restantes: 0, echecsTemporaires: 0, tranchesRejetees: 0, mesuresRejetees: 0, arretes: 0 };
  for (const { stats, file, arrete } of devices) {
    total.generees += stats.generees;
    total.acceptees += stats.acceptees;
    total.doublons += stats.doublons;
    total.fileMax = Math.max(total.fileMax, stats.fileMax);
    total.restantes += file.taille;
    total.echecsTemporaires += stats.echecsTemporaires;
    total.tranchesRejetees += stats.tranchesRejetees;
    total.mesuresRejetees += stats.mesuresRejetees;
    if (arrete) total.arretes += 1;
  }
  return total;
}

export function formaterResume(r) {
  return [
    '=== Résumé ===',
    `devices                   : ${r.devices}${r.arretes ? ` (dont ${r.arretes} arrêté(s) sur 401/403)` : ''}`,
    `mesures générées          : ${r.generees}`,
    `mesures acceptées         : ${r.acceptees}`,
    `doublons ignorés          : ${r.doublons}`,
    `taille max d'une file     : ${r.fileMax}`,
    `mesures encore en file    : ${r.restantes}`,
    `échecs temporaires        : ${r.echecsTemporaires} (lot conservé puis renvoyé)`,
    `lots rejetés (définitifs) : ${r.tranchesRejetees} (${r.mesuresRejetees} mesures)`,
  ].join('\n');
}
