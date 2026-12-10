#!/usr/bin/env node
// Récepteur de test des webhooks signés de l'API Serre connectée.
//   WEBHOOK_SECRET=whsec_... node recepteur-webhook/index.js
import { creerServeur } from './lib/serveur.js';

const secret = process.env.WEBHOOK_SECRET;
if (!secret) {
  console.error('WEBHOOK_SECRET est obligatoire (secret renvoyé à la création de l\'abonnement).');
  process.exit(1);
}

const port = Number(process.env.PORT ?? 4000);
const statutForce = process.env.FORCE_STATUS ? Number(process.env.FORCE_STATUS) : null;
const echecsInitiaux = process.env.FAIL_FIRST ? Number(process.env.FAIL_FIRST) : Infinity;
if (!Number.isInteger(port) || (statutForce !== null && !(statutForce >= 400 && statutForce <= 599))) {
  console.error('PORT doit être un entier et FORCE_STATUS un statut 4xx/5xx.');
  process.exit(1);
}

const serveur = creerServeur({ secret, statutForce, echecsInitiaux });
serveur.listen(port, () => {
  console.log(`[recepteur] en écoute sur http://localhost:${port}/webhook`);
  if (statutForce !== null) {
    const portee = Number.isFinite(echecsInitiaux) ? `les ${echecsInitiaux} premières requêtes` : 'toutes les requêtes';
    console.log(`[recepteur] échec volontaire ${statutForce} pour ${portee}`);
  }
});
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => serveur.close(() => process.exit(0)));
