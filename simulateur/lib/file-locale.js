import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';

/**
 * File locale d'un device : les mesures non encore acquittées par l'API, dans l'ordre d'acquisition.
 * Persistée en JSON (écriture atomique : fichier temporaire puis renommage) pour survivre à un redémarrage
 * du device pendant une coupure.
 */
export class FileLocale {
  #chemin;
  #mesures;

  constructor(chemin) {
    this.#chemin = chemin;
    mkdirSync(dirname(chemin), { recursive: true });
    this.#mesures = this.#lire();
  }

  get taille() {
    return this.#mesures.length;
  }

  ajouter(mesures) {
    this.#mesures.push(...mesures);
    this.#ecrire();
  }

  /** Les `max` plus anciennes mesures, sans les retirer. */
  tranche(max) {
    return this.#mesures.slice(0, max);
  }

  /** Retire les `n` plus anciennes mesures (une fois la tranche acquittée). */
  retirer(n) {
    this.#mesures.splice(0, n);
    this.#ecrire();
  }

  /** Découpe l'état courant en tranches successives d'au plus `max` mesures. */
  tranches(max) {
    const resultat = [];
    for (let i = 0; i < this.#mesures.length; i += max) resultat.push(this.#mesures.slice(i, i + max));
    return resultat;
  }

  #lire() {
    try {
      const contenu = JSON.parse(readFileSync(this.#chemin, 'utf8'));
      return Array.isArray(contenu.mesures) ? contenu.mesures : [];
    } catch (erreur) {
      if (erreur.code === 'ENOENT') return [];
      throw new Error(`File locale illisible (${this.#chemin}) : ${erreur.message}`);
    }
  }

  #ecrire() {
    const temporaire = `${this.#chemin}.tmp`;
    writeFileSync(temporaire, JSON.stringify({ mesures: this.#mesures }));
    renameSync(temporaire, this.#chemin);
  }
}
