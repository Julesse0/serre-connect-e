import { delaiRetryAfter } from './http.js';

const PROFILS = {
  air_temperature: { base: 21, amplitude: 2, borne: false },
  air_humidity: { base: 60, amplitude: 5, borne: true },
  soil_humidity: { base: 55, amplitude: 8, borne: true },
};

const arrondi = (valeur) => Math.round(valeur * 10) / 10;

/** RFC 3339 UTC sans millisecondes, comme l'attend le contrat : 2026-12-10T10:00:00Z. */
export const horodatage = (ms) => new Date(ms).toISOString().replace(/\.\d{3}Z$/, 'Z');

export class Device {
  /**
   * @param {object} o
   * @param {number} o.index
   * @param {number} o.greenhouseId
   * @param {Array<{id: number, type: string}>} o.sensors
   * @param {string} o.apiKey
   * @param {string} o.api racine de l'API, sans /v1
   * @param {import('./file-locale.js').FileLocale} o.file
   * @param {number} [o.lotMax]
   * @param {boolean} [o.rejouer]
   * @param {typeof fetch} [o.fetch]
   * @param {() => number} [o.maintenant] horloge du device, en ms
   * @param {() => number} [o.aleatoire] dans [0, 1[
   * @param {(ligne: string) => void} [o.journal]
   */
  constructor({ index, greenhouseId, sensors, apiKey, api, file, lotMax = 500, rejouer = false, fetch = globalThis.fetch, maintenant = Date.now, aleatoire = Math.random, journal = () => {}, delaiMaxMs = 300_000 }) {
    Object.assign(this, { index, greenhouseId, sensors, apiKey, api, file, lotMax, rejouer, fetch, maintenant, aleatoire, delaiMaxMs });
    this.nom = `d${String(index).padStart(2, '0')}`;
    this.journal = (ligne) => journal(`[${this.nom}] ${ligne}`);
    this.arrete = false;
    this.pasAvant = 0;
    this.echecsConsecutifs = 0;
    this.etaitCoupe = false;
    this.stats = { generees: 0, acceptees: 0, doublons: 0, fileMax: file.taille, echecsTemporaires: 0, tranchesRejetees: 0, mesuresRejetees: 0 };
  }

  /** Un relevé : une mesure par capteur, horodatée par l'horloge du device. */
  releve() {
    const t = horodatage(this.maintenant());
    const mesures = this.sensors.map(({ id, type }) => {
      const { base, amplitude, borne } = PROFILS[type];
      let valeur = arrondi(base + (this.aleatoire() * 2 - 1) * amplitude);
      if (borne) valeur = Math.min(100, Math.max(0, valeur));
      return { sensorId: id, value: valeur, measuredAt: t };
    });
    this.file.ajouter(mesures);
    this.stats.generees += mesures.length;
    this.stats.fileMax = Math.max(this.stats.fileMax, this.file.taille);
  }

  /** Un tick : relevé, puis envoi sauf pendant la coupure réseau (les mesures restent alors en file). */
  async tick({ coupe = false } = {}) {
    if (this.arrete) return;
    this.releve();
    if (coupe) {
      if (!this.etaitCoupe) this.journal(`coupure réseau, ${this.file.taille} mesure(s) en file`);
      this.etaitCoupe = true;
      return;
    }
    if (this.etaitCoupe) {
      this.etaitCoupe = false;
      this.journal(`réseau rétabli, ${this.file.taille} mesures en file`);
    }
    await this.vider();
  }

  /** Envoie la file par tranches ; s'arrête au premier échec temporaire (la tranche reste en file). */
  async vider() {
    while (!this.arrete && this.file.taille > 0 && this.maintenant() >= this.pasAvant) {
      const tranche = this.file.tranche(this.lotMax);
      const reponse = await this.#envoyer(tranche);

      if (reponse.statut >= 200 && reponse.statut < 300) {
        this.file.retirer(tranche.length);
        this.echecsConsecutifs = 0;
        this.pasAvant = 0;
        const accepte = Number(reponse.corps?.accepted ?? 0);
        const doublons = Number(reponse.corps?.duplicates ?? 0);
        this.stats.acceptees += accepte;
        this.stats.doublons += doublons;
        this.journal(`lot de ${tranche.length} envoyé : ${accepte} accepté(s), ${doublons} doublon(s), ${this.file.taille} en file`);
        if (this.rejouer) await this.#rejouer(tranche);
      } else if (reponse.statut === 401 || reponse.statut === 403) {
        this.arrete = true;
        this.journal(`clé d'API refusée (${reponse.statut}), probablement révoquée : arrêt du device, ${this.file.taille} mesure(s) conservée(s) en file`);
      } else if (reponse.statut === null || reponse.statut === 408 || reponse.statut === 429 || reponse.statut >= 500) {
        this.#reporter(reponse);
        return;
      } else {
        this.file.retirer(tranche.length);
        this.stats.tranchesRejetees += 1;
        this.stats.mesuresRejetees += tranche.length;
        this.journal(`lot de ${tranche.length} rejeté définitivement (${reponse.statut}) : ${reponse.corps?.detail ?? reponse.corps?.title ?? 'sans détail'}`);
      }
    }
  }

  /** Échec temporaire : la tranche reste en file ; prochain essai après Retry-After ou backoff exponentiel avec jitter. */
  #reporter(reponse) {
    this.echecsConsecutifs += 1;
    this.stats.echecsTemporaires += 1;
    const imposeParServeur = reponse.statut === 429 ? delaiRetryAfter(reponse.retryAfter, this.maintenant()) : null;
    const backoff = Math.min(60_000, 1000 * 2 ** (this.echecsConsecutifs - 1)) * (0.5 + 0.5 * this.aleatoire());
    const delai = Math.min(this.delaiMaxMs, imposeParServeur ?? backoff);
    this.pasAvant = this.maintenant() + delai;
    const cause = reponse.statut === null ? `erreur réseau (${reponse.erreur})` : `réponse ${reponse.statut}`;
    this.journal(`${cause} : lot conservé, nouvel essai dans ${(delai / 1000).toFixed(1)} s (${this.file.taille} en file)`);
  }

  /** Renvoie volontairement un lot déjà accepté : le serveur doit répondre par des doublons. */
  async #rejouer(tranche) {
    const reponse = await this.#envoyer(tranche);
    if (reponse.statut >= 200 && reponse.statut < 300) {
      const doublons = Number(reponse.corps?.duplicates ?? 0);
      this.stats.doublons += doublons;
      this.journal(`rejeu volontaire : ${reponse.corps?.accepted ?? '?'} accepté(s), ${doublons} doublon(s)`);
    } else {
      this.journal(`rejeu volontaire : réponse ${reponse.statut ?? 'réseau'}`);
    }
  }

  async #envoyer(mesures) {
    try {
      const reponse = await this.fetch(`${this.api}/v1/greenhouses/${this.greenhouseId}/measurements`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Api-Key': this.apiKey },
        body: JSON.stringify({ measurements: mesures }),
        signal: AbortSignal.timeout(10_000),
      });
      let corps = null;
      try {
        corps = await reponse.json();
      } catch {
        corps = null;
      }
      return { statut: reponse.status, corps, retryAfter: reponse.headers.get('retry-after') };
    } catch (erreur) {
      return { statut: null, erreur: erreur.cause?.code ?? erreur.name };
    }
  }
}
