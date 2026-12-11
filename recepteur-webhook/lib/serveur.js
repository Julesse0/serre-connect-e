import { createServer } from 'node:http';
import { GardeRejeu, verifierSignature } from './verifier.js';

const TAILLE_MAX_CORPS = 1024 * 1024;

function problem(res, statut, titre, detail) {
  const corps = JSON.stringify({ type: 'about:blank', title: titre, status: statut, detail });
  res.writeHead(statut, { 'Content-Type': 'application/problem+json', 'Content-Length': Buffer.byteLength(corps) });
  res.end(corps);
}

function json(res, statut, objet) {
  const corps = JSON.stringify(objet);
  res.writeHead(statut, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(corps) });
  res.end(corps);
}

/** Lit le corps BRUT (octets exacts) : c'est lui qui est signé, jamais sa version re-sérialisée. */
function lireCorps(req) {
  return new Promise((resolve, reject) => {
    const morceaux = [];
    let taille = 0;
    req.on('data', (morceau) => {
      taille += morceau.length;
      if (taille > TAILLE_MAX_CORPS) {
        reject(Object.assign(new Error('corps trop volumineux'), { statut: 413 }));
        req.destroy();
        return;
      }
      morceaux.push(morceau);
    });
    req.on('end', () => resolve(Buffer.concat(morceaux)));
    req.on('error', reject);
  });
}

/**
 * @param {object} options
 * @param {string} options.secret
 * @param {() => number} [options.maintenant] horloge en ms
 * @param {number} [options.statutForce] statut renvoyé en échec volontaire (ex. 503)
 * @param {number} [options.echecsInitiaux] nombre de requêtes à faire échouer (défaut : toutes si statutForce)
 * @param {(ligne: string) => void} [options.journal]
 */
export function creerServeur({ secret, maintenant = Date.now, statutForce = null, echecsInitiaux = Infinity, journal = console.log }) {
  const garde = new GardeRejeu();
  let recues = 0;

  const serveur = createServer(async (req, res) => {
    try {
      if (req.url !== '/webhook') return problem(res, 404, 'Introuvable', 'Seule la route POST /webhook existe.');
      if (req.method !== 'POST') {
        res.setHeader('Allow', 'POST');
        return problem(res, 405, 'Méthode non autorisée', 'Utiliser POST.');
      }

      const corpsBrut = await lireCorps(req);
      recues += 1;

      if (statutForce !== null && recues <= echecsInitiaux) {
        journal(`[recepteur] échec volontaire ${statutForce} (requête ${recues})`);
        return problem(res, statutForce, 'Échec volontaire', 'Simulation d\'une panne du récepteur.');
      }

      const signature = req.headers['webhook-signature'];
      const verdict = verifierSignature({ secret, entete: signature, corpsBrut, maintenant: maintenant() });
      if (!verdict.ok) {
        journal(`[recepteur] refusé ${verdict.statut} : ${verdict.raison}`);
        return problem(res, verdict.statut, 'Webhook refusé', verdict.raison);
      }

      const webhookId = req.headers['webhook-id'];
      const v1 = /v1=([0-9a-fA-F]+)/.exec(signature)[1];
      const etat = garde.enregistrer({ signature: v1, webhookId: typeof webhookId === 'string' ? webhookId : null }, maintenant());
      if (etat === 'rejeu') {
        journal(`[recepteur] refusé 409 : rejeu de la requête (id ${webhookId ?? '?'})`);
        return problem(res, 409, 'Rejeu détecté', 'Cette requête signée a déjà été reçue.');
      }
      if (etat === 'doublon') {
        journal(`[recepteur] doublon ignoré : événement ${webhookId} déjà traité`);
        return json(res, 200, { duplicate: true });
      }

      let type = 'inconnu';
      try {
        const evenement = JSON.parse(corpsBrut.toString('utf8'));
        if (typeof evenement?.type === 'string') type = evenement.type;
      } catch {
        // Corps signé mais non JSON : accepté tel quel, le type reste inconnu.
      }
      journal(`[recepteur] reçu ${type} (id ${webhookId ?? '?'})`);
      return json(res, 200, { received: true });
    } catch (erreur) {
      if (erreur.statut === 413) return problem(res, 413, 'Corps trop volumineux', 'Limite de 1 Mio.');
      journal(`[recepteur] erreur interne : ${erreur.message}`);
      return problem(res, 500, 'Erreur interne', 'Erreur inattendue du récepteur.');
    }
  });

  return serveur;
}
