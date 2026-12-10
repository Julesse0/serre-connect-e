import { setTimeout as attendre } from 'node:timers/promises';

export class ErreurApi extends Error {
  constructor(statut, corps, message) {
    super(message);
    this.statut = statut;
    this.corps = corps;
  }
}

export const dormirReel = (ms) => attendre(ms);

/** Retry-After : secondes entières ou date HTTP. Retourne des millisecondes, ou null si absent/illisible. */
export function delaiRetryAfter(valeur, maintenantMs = Date.now()) {
  if (valeur === null || valeur === undefined || valeur === '') return null;
  const texte = String(valeur).trim();
  if (/^\d+$/.test(texte)) return Number(texte) * 1000;
  const date = Date.parse(texte);
  return Number.isNaN(date) ? null : Math.max(0, date - maintenantMs);
}

export function detailErreur(corps) {
  if (corps && typeof corps === 'object') {
    const detail = [corps.title, corps.detail].filter(Boolean).join(' : ');
    if (detail) return detail;
  }
  return 'sans détail';
}

/**
 * Appel JSON utilisé pour l'approvisionnement. Une réponse 429 est rejouée après le délai Retry-After
 * (au plus `essaisMax` fois) : l'API limite chaque utilisateur à 60 requêtes par minute.
 * Toute autre réponse non 2xx lève une {@link ErreurApi}.
 */
export async function appelerApi({
  url,
  methode = 'GET',
  entetes = {},
  corps,
  fetch = globalThis.fetch,
  dormir = dormirReel,
  maintenant = Date.now,
  essaisMax = 5,
  delaiMaxMs = 120_000,
  journal = () => {},
}) {
  for (let essai = 0; ; essai += 1) {
    const reponse = await fetch(url, {
      method: methode,
      headers: { Accept: 'application/json', ...(corps === undefined ? {} : { 'Content-Type': 'application/json' }), ...entetes },
      body: corps === undefined ? undefined : JSON.stringify(corps),
      signal: AbortSignal.timeout(15_000),
    });
    const texte = await reponse.text();
    let json = null;
    try {
      json = texte === '' ? null : JSON.parse(texte);
    } catch {
      json = null;
    }

    if (reponse.ok) return json;
    if (reponse.status === 429 && essai < essaisMax) {
      const delai = Math.min(delaiMaxMs, delaiRetryAfter(reponse.headers.get('retry-after'), maintenant()) ?? 1000);
      journal(`limite de débit atteinte (429), nouvel essai dans ${Math.ceil(delai / 1000)} s`);
      await dormir(delai);
      continue;
    }
    throw new ErreurApi(reponse.status, json, `${methode} ${new URL(url).pathname} → ${reponse.status} (${detailErreur(json)})`);
  }
}
