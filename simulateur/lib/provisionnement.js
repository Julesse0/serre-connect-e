import { ErreurApi, appelerApi } from './http.js';

export const TYPES_CAPTEURS = ['air_temperature', 'air_humidity', 'soil_humidity'];

const rang = (i) => String(i).padStart(2, '0');

/**
 * Crée, pour chaque device, une serre, ses trois capteurs et une clé d'API (renvoyée une seule fois).
 * Le jeton exploitant ne sert qu'ici : l'envoi des mesures se fait ensuite avec la clé d'API seule.
 * @returns {Promise<Array<{index: number, greenhouseId: number, sensors: Array<{id: number, type: string}>, apiKey: string}>>}
 */
export async function provisionner({ api, token, devices, runId, fetch = globalThis.fetch, dormir, maintenant, journal = () => {} }) {
  const appel = (methode, chemin, corps) =>
    appelerApi({
      url: `${api}/v1${chemin}`,
      methode,
      corps,
      entetes: { Authorization: `Bearer ${token}` },
      fetch,
      dormir,
      maintenant,
      journal,
    });

  const resultat = [];
  try {
    for (let i = 1; i <= devices; i += 1) {
      const serre = await appel('POST', '/greenhouses', { name: `Serre simulée ${rang(i)}` });
      const sensors = [];
      for (const type of TYPES_CAPTEURS) {
        const capteur = await appel('POST', `/greenhouses/${serre.id}/sensors`, { type, hardwareId: `sim-${runId}-d${rang(i)}-${type}` });
        sensors.push({ id: capteur.id, type });
      }
      const cle = await appel('POST', `/greenhouses/${serre.id}/device-keys`, { label: `sim-${runId}-d${rang(i)}` });
      if (typeof cle?.apiKey !== 'string') throw new Error('La création de clé n\'a pas renvoyé de apiKey.');
      resultat.push({ index: i, greenhouseId: serre.id, sensors, apiKey: cle.apiKey });
      journal(`[d${rang(i)}] serre ${serre.id}, capteurs ${sensors.map((s) => s.id).join('/')}, clé ${cle.prefix ?? 'créée'}…`);
    }
  } catch (erreur) {
    if (erreur instanceof ErreurApi && (erreur.statut === 401 || erreur.statut === 403)) {
      throw new Error(`Jeton exploitant refusé à l'approvisionnement (${erreur.statut}) : vérifier --token / SERRE_JWT et le rôle ROLE_EXPLOITANT.`);
    }
    throw erreur;
  }
  return resultat;
}
