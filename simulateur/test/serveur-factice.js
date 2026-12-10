import { createServer } from 'node:http';

/**
 * Serveur HTTP local qui joue l'API : enregistre chaque requête et répond via `repondre(requete, rang)`
 * qui retourne {statut, entetes?, corps?}. Aucun appel à la vraie API.
 */
export async function demarrerServeurFactice(repondre) {
  const requetes = [];
  const serveur = createServer((req, res) => {
    const morceaux = [];
    req.on('data', (m) => morceaux.push(m));
    req.on('end', () => {
      const texte = Buffer.concat(morceaux).toString('utf8');
      const requete = { methode: req.method, url: req.url, entetes: req.headers, corps: texte === '' ? null : JSON.parse(texte) };
      requetes.push(requete);
      const { statut = 201, entetes = {}, corps = { accepted: 0, duplicates: 0 } } = repondre(requete, requetes.length - 1);
      res.writeHead(statut, { 'Content-Type': 'application/json', ...entetes });
      res.end(JSON.stringify(corps));
    });
  });
  await new Promise((resolve) => serveur.listen(0, '127.0.0.1', resolve));
  return {
    url: `http://127.0.0.1:${serveur.address().port}`,
    requetes,
    arreter: () => new Promise((resolve) => serveur.close(resolve)),
  };
}

/** Réponse type d'ingestion : accepte tout, sans doublon. */
export const accepter = (requete) => ({ statut: 201, corps: { accepted: requete.corps.measurements.length, duplicates: 0, receivedAt: '2026-12-10T10:00:00Z' } });
