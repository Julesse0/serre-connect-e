# Client TypeScript résilient — API AirQuality

Ce client est généré à partir de la copie du contrat partenaire [`openapi.yaml`](./openapi.yaml), fournie pour le TP S11. `src/api.ts` est généré par `openapi-typescript`; les appels et leur typage utilisent `openapi-fetch`. Le code ne dépend pas de l'implémentation serveur.

La copie locale déclare `503` sur `GET /stations`, comme autorisé par le TP pour simuler cette panne avec Prism. Cette réponse n'est pas présentée comme une modification du contrat publié par le partenaire.

## Pré-requis et installation

Node.js 20 ou supérieur et npm (Prism 5.14.2 est utilisé pour le mock) :

```bash
cd clients
npm install
npm run build
```

Le build régénère `src/api.ts`, puis compile les sources TypeScript 5 dans `dist/`.

## Démarrer le mock du contrat partenaire

Dans un premier terminal :

```bash
cd clients
npm run mock
```

Prism écoute sur `http://127.0.0.1:4010`. Dans un deuxième terminal, lancer un appel typé :

```bash
cd clients
AIRQUALITY_BASE_URL=http://127.0.0.1:4010 AIRQUALITY_API_KEY=cle-mock npm run stations
```

Pour appeler le serveur partenaire, configurez `AIRQUALITY_BASE_URL` avec l'URL déclarée dans son contrat, par exemple `http://localhost:3000/v2`, et `AIRQUALITY_API_KEY` avec une clé autorisée. Ces identifiants ne doivent pas être committés.

## Parcours utilisateur

Chaque réponse métier en `application/problem+json` affiche son `title`, son `detail` et les erreurs de champs disponibles.

1. Lire les stations paginées et relever un identifiant :

   ```bash
   AIRQUALITY_BASE_URL=http://127.0.0.1:4010 AIRQUALITY_API_KEY=cle-mock npm run stations
   ```

   Pour la page suivante, reprendre le curseur depuis l'URL `suivant` :

   ```bash
   npm run stations -- <curseur>
   ```

2. Lister les seuils et relever un identifiant :

   ```bash
   npm run seuils
   ```

3. Créer une alerte, puis demander au mock Prism la réponse métier `422` pour une URL de rappel HTTP invalide :

   ```bash
   npm run creer-alerte -- <stationId> <seuilId> https://exemple.test/rappel
   npm run erreur-metier -- <stationId> <seuilId>
   ```

Le contrat partenaire ne déclare pas `Idempotency-Key`. Le client n'ajoute donc pas cet en-tête et ne rejoue pas le `POST /alertes` après un résultat incertain ; il affiche l'erreur au lieu de risquer de créer des doublons. Une demande d'ajout de cette clé au contrat doit être adressée au dépôt partenaire.

La commande `erreur-metier` envoie `Prefer: code=422`, une commande propre à Prism pour sélectionner une réponse d'erreur déclarée au contrat ; ce header de démonstration n'est pas nécessaire pour un serveur réel.

## Timeout et stratégie de retry

Chaque tentative a un timeout de 3 secondes. Les lectures idempotentes rejouent les erreurs réseau/timeout et les réponses `429`, `502`, `503`, `504`, au maximum trois fois, avec backoff exponentiel et jitter. Pour `429`, le délai `Retry-After` (secondes ou date HTTP) est respecté. Les réponses permanentes (`400`, `401`, `403`, `404`, `409`, etc.) ne sont pas rejouées.

Les créations non idempotentes ne sont rejouées que si l'opération est appelée avec un `Idempotency-Key` contractuellement supporté. Tant que le partenaire n'a pas ajouté cette garantie, les `POST` sans clé sont exécutés une seule fois.

## Démonstration reproductible : deux 503 puis succès

```bash
npm run demo:retry
```

Le serveur de test intégré échoue volontairement deux fois avec `503`, puis répond `200`. Le terminal journalise les deux tentatives et le succès typé final. Exécuter les tests du mécanisme :

```bash
npm test
```
