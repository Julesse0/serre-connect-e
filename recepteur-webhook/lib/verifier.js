import { createHmac, timingSafeEqual } from 'node:crypto';

export const TOLERANCE_PAR_DEFAUT_SEC = 300;

/** Analyse `t=<secondes>,v1=<hex>`. Retourne null si l'en-tête est absent ou mal formé. */
export function analyserEntete(entete) {
  if (typeof entete !== 'string' || entete.length === 0 || entete.length > 512) return null;
  let t = null;
  let v1 = null;
  for (const morceau of entete.split(',')) {
    const [cle, valeur, ...reste] = morceau.trim().split('=');
    if (reste.length > 0 || valeur === undefined) return null;
    if (cle === 't' && t === null) t = valeur;
    else if (cle === 'v1' && v1 === null) v1 = valeur;
    else if (cle !== 't' && cle !== 'v1') continue; // clé inconnue : ignorée (extension future)
    else return null; // t ou v1 en double
  }
  if (t === null || v1 === null || !/^\d{1,12}$/.test(t)) return null;
  return { t: Number(t), v1 };
}

/** HMAC-SHA256 hexadécimal de `${t}.${corpsBrut}` ; le corps est signé octet pour octet. */
export function signer(secret, t, corpsBrut) {
  return createHmac('sha256', secret).update(`${t}.`).update(Buffer.from(corpsBrut)).digest('hex');
}

/**
 * Vérifie un en-tête Webhook-Signature sur le corps BRUT reçu.
 * `maintenant` est en millisecondes (Date.now()). Fonction pure, ne lève jamais d'exception.
 * @returns {{ok: true, t: number} | {ok: false, statut: number, raison: string}}
 */
export function verifierSignature({ secret, entete, corpsBrut, maintenant, toleranceSec = TOLERANCE_PAR_DEFAUT_SEC }) {
  const analyse = analyserEntete(entete);
  if (analyse === null) {
    return { ok: false, statut: 400, raison: 'en-tête Webhook-Signature absent ou mal formé' };
  }
  const { t, v1 } = analyse;
  if (Math.abs(maintenant / 1000 - t) > toleranceSec) {
    return { ok: false, statut: 400, raison: 'horodatage hors tolérance' };
  }
  // Longueur et alphabet contrôlés avant la comparaison : timingSafeEqual exige des tailles égales
  // et Buffer.from(…, 'hex') tronque silencieusement une valeur non hexadécimale.
  if (!/^[0-9a-fA-F]{64}$/.test(v1)) {
    return { ok: false, statut: 401, raison: 'signature invalide' };
  }
  const attendu = Buffer.from(signer(secret, t, corpsBrut), 'hex');
  if (!timingSafeEqual(attendu, Buffer.from(v1, 'hex'))) {
    return { ok: false, statut: 401, raison: 'signature invalide' };
  }
  return { ok: true, t };
}

/**
 * Garde anti-rejeu en mémoire bornée.
 *  - une signature déjà vue = rejeu exact de la requête → refusé (409) ;
 *  - un Webhook-Id déjà vu avec une autre signature = nouvelle tentative légitime de l'émetteur
 *    (re-signée avec un nouveau t) → accusée de réception sans retraiter ('doublon').
 * L'expiration (tolérance + marge) suffit : au-delà, l'horodatage serait de toute façon refusé.
 */
export class GardeRejeu {
  constructor({ dureeSec = TOLERANCE_PAR_DEFAUT_SEC + 60, maxEntrees = 10_000 } = {}) {
    this.dureeMs = dureeSec * 1000;
    this.maxEntrees = maxEntrees;
    this.signatures = new Map();
    this.evenements = new Map();
  }

  /** @returns {'nouveau' | 'rejeu' | 'doublon'} */
  enregistrer({ signature, webhookId }, maintenant) {
    this.#purger(this.signatures, maintenant);
    this.#purger(this.evenements, maintenant);
    const cle = signature.toLowerCase();
    if (this.signatures.has(cle)) return 'rejeu';
    this.#memoriser(this.signatures, cle, maintenant);
    if (webhookId) {
      if (this.evenements.has(webhookId)) return 'doublon';
      this.#memoriser(this.evenements, webhookId, maintenant);
    }
    return 'nouveau';
  }

  #memoriser(table, cle, maintenant) {
    table.set(cle, maintenant + this.dureeMs);
    while (table.size > this.maxEntrees) table.delete(table.keys().next().value);
  }

  #purger(table, maintenant) {
    // Les expirations croissent avec l'insertion : on s'arrête à la première entrée valide.
    for (const [cle, expire] of table) {
      if (expire > maintenant) break;
      table.delete(cle);
    }
  }
}
