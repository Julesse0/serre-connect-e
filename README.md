# Serre connectée

[![CI](https://github.com/Julesse0/serre-connect-e/actions/workflows/ci.yml/badge.svg)](https://github.com/Julesse0/serre-connect-e/actions/workflows/ci.yml)

## Membres et référents

| Membre | Rôle de référent |
|---|---|
| Marin Clément | Front (Interface Web) |
| Duhayon Tom | Sécurité |
| Martinez Nicolas | Tests / CI (intégration continue) |
| Hospital Jules | IoT (Internet of Things) / client |

## Sujet

Un réseau de maraîchers suit ses serres à distance et pilote leur arrosage. Les serres mesurent la température ainsi que l’humidité de l’air et du sol, puis transmettent ces mesures à un serveur capable de fournir des historiques agrégés et de recevoir des commandes d’arrosage.

## S6 — Versionnement et concurrence

Le contrat [v1](./openapi.yaml) reste le contrat des clients installés ; [openapi-v2.yaml](./openapi-v2.yaml) décrit la migration de la consigne d'humidité vers une valeur structurée `{amount, unit}` et annonce la base `/v2`. La publication du contrat v2 ne signifie pas que les routes v2 sont déjà déployées.

Les réponses sous `/v1` annoncent la dépréciation jusqu'au `17 novembre 2027` et pointent vers leur URI successeur `/v2`. La consigne est protégée par ETag : `If-None-Match` permet une réponse `304`, tandis que les mises à jour d'une consigne existante exigent `If-Match` et rejettent les versions périmées avec `412` (`428` si l'en-tête manque). La création initiale n'a pas encore d'ETag à présenter ; elle reste donc possible sans `If-Match`.

La génération de l'ETag de consigne est centralisée dans `figerContratPivot` (voir [ApiController.php](./app/src/Controller/ApiController.php)). Cette décision répond à la note interne **NC-206** ; les arbitrages complets figurent dans [l'ADR de versionnement](./docs/adr/0001-versioning.md).

## S7 — Threat model et audit

Le [threat model](./docs/threat-model.md) cartographie les flux de l'API (application web, capteurs, actionneur, exploitant, base PostgreSQL, journal, services tiers) en Mermaid, avec cinq frontières de confiance et des flux numérotés `F1` à `F12`. Il recense 16 menaces STRIDE rattachées au Top 10 OWASP API 2023, dont trois prioritaires à corriger en S9 : l'accès à la serre d'un autre maraîcher (API1), l'appel de fonctions d'administration par un capteur (API5) et la saturation de l'ingestion par lots liée à la contrainte des 20 capteurs à une mesure toutes les 30 secondes (API4).

Le [rapport d'audit](./docs/rapport-audit.md) du binôme décrit le périmètre de la cible OWASP Juice Shop, lancée uniquement sur `localhost`, et l'inventaire de ses endpoints avec les risques plausibles à vérifier en S8.

## Périmètre visé

1. Consulter les dernières mesures disponibles pour une serre.
2. Consulter un historique agrégé par heure ou par jour, avec pagination.
3. Définir une consigne d’humidité pour une serre.
4. Déclencher manuellement l’arrosage via l’actionneur associé.
5. Ingérer les mesures par lots et maîtriser le temps de réponse sans renvoyer les données brutes en volume.

Le volet IoT prend en compte jusqu’à 20 capteurs par serre, avec une mesure toutes les 30 secondes, ainsi que la réception de commandes par l’actionneur d’arrosage.

## Stack technique

### Serveur : PHP

Nous choisissons **PHP** pour le serveur, avec **Composer** pour gérer les dépendances.
Cette stack est adaptée à la création d’API HTTP, dispose d’un écosystème mature pour la validation, la sécurité, les tests et la persistance des données, et permet de traiter efficacement les endpoints d’ingestion par lots et d’historique agrégé.
L’architecture pourra s’appuyer sur un framework PHP Symfony selon les besoins du projet, tout en conservant des traitements SQL agrégés côté serveur afin d’éviter l’envoi de 100 000 mesures brutes au client.

### Front-end : React

Nous choisissons **React** pour construire l’interface web de suivi des serres.
React permet de composer l’application à partir de composants réutilisables, de mettre à jour l’affichage des mesures et des consignes efficacement, et de séparer clairement l’interface utilisateur de l’API PHP. Le front-end communiquera avec le serveur via des requêtes HTTP vers les endpoints de mesures, d’historique, de consignes et d’arrosage.

## Entités métier et actions utilisateur

### Entités

- Serre
- Capteur
- Mesure
- Consigne
- Actionneur

### Actions

- Consulter les dernières mesures d’une serre
- Consulter un historique agrégé par heure ou par jour
- Définir une consigne d’humidité
- Déclencher un arrosage manuel
- Envoyer des mesures par lots

## TP4 — Implémentation de l'API conforme au contrat

### Architecture

- `src/Controller/ApiController.php` : couche HTTP, routes Symfony et mise en forme des réponses ; elle délègue les cas d'usage aux services.
- `src/Dto/*Payload.php` : objets d'entrée validés avec les contraintes Symfony Validator et `MapRequestPayload`.
- `src/Service/GreenhouseService.php` et `src/Service/SensorService.php` : règles métier CRUD des deux ressources principales.
- `src/Service/ApiOperationsService.php` : cas d'usage des mesures, actionneurs, consignes et commandes d'arrosage, ainsi que pagination et validation des paramètres métier.
- `src/Repository/` : accès à PostgreSQL via Doctrine.
- `src/EventSubscriber/ApiExceptionSubscriber.php` : gestion globale des erreurs `kernel.exception`, au format `application/problem+json`.

Les listes paginées utilisent une pagination par offset (`page` et `limit`) : elle est simple à parcourir pour le TP, les résultats sont triés par identifiant et `limit` est plafonné à 100. Les réponses incluent `links.self`, `links.previous` si applicable et `links.next` si une page suivante existe.

### Démarrer l'API (Docker)

Prérequis : Docker Desktop ou Docker Engine avec Compose v2. Pour générer un JWT et lancer le script de fumée fourni, il faut aussi PHP CLI 8.2 ou supérieur, `curl` et Bash (Git Bash sous Windows ou WSL).

Depuis la racine du dépôt :

```bash
cp app/.env.example app/.env
cp app/.env.example app/.env.local
```

Sous PowerShell, les deux copies équivalentes sont :

```powershell
Copy-Item app/.env.example app/.env
Copy-Item app/.env.example app/.env.local
```

Dans `app/.env.local`, remplace `APP_SECRET` et `JWT_SECRET` par deux valeurs différentes générées avec `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Ne partage pas et ne committe pas ce fichier. La `DATABASE_URL` de l'exemple correspond au service `database` du `docker-compose.yml` fourni. `app/.env` contient les valeurs par défaut nécessaires notamment en environnement de test ; conserve ce fichier local et non committé.

Puis :

```bash
docker compose up -d --build
docker compose exec web composer install
docker compose exec web php bin/console doctrine:migrations:migrate --no-interaction
```

L'API écoute ensuite sur `http://localhost:3000/v1`. Vérifie le démarrage avec :

```bash
docker compose ps
docker compose logs --tail=100 web
curl -i http://localhost:3000/v1/greenhouses
```

La dernière requête sans JWT doit être refusée en `401` avec `Content-Type: application/problem+json`.

### Générer un JWT local et tester les endpoints

Le jeton doit être généré avec le `JWT_SECRET` de `app/.env.local`. Sous PowerShell :

```powershell
$jwtLine = Get-Content app/.env.local | Where-Object { $_ -match '^JWT_SECRET=' } | Select-Object -First 1
$env:JWT_SECRET = ($jwtLine -replace '^JWT_SECRET=', '').Trim().Trim('"')
$token = (php scripts/generate-dev-jwt.php).Trim()
curl.exe -i http://localhost:3000/v1/greenhouses -H ("Authorization: Bearer " + $token)
```

Sous Bash (Linux, macOS, Git Bash ou WSL) :

```bash
export JWT_SECRET="valeur-de-JWT_SECRET-de-app/.env.local"
TOKEN="$(php scripts/generate-dev-jwt.php)"
curl -i http://localhost:3000/v1/greenhouses \
  -H "Authorization: Bearer $TOKEN"
```

Lance le test de fumée qui vérifie création (`201` + `Location`), champs inconnus (`400` Problem Details avec `errors`), ressource absente (`404`), lien de pagination, modification et suppression :

```bash
TOKEN="$TOKEN" ./scripts/test-tp4.sh
```

Depuis PowerShell, si Git Bash est dans le `PATH` et que `$token` a été généré dans la même session :

```powershell
bash -c "TOKEN='$token' ./scripts/test-tp4.sh"
```

### Tests automatisés et validation du contrat

```bash
docker compose exec web composer install
docker compose exec web php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec web php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose exec web ./vendor/bin/phpunit
docker compose exec web php bin/console debug:router
docker compose exec web php bin/console lint:container
```

Depuis la racine, tu peux valider le contrat OpenAPI localement (Node.js/npm requis) :

```bash
npx --yes @stoplight/spectral-cli@6.15.0 lint openapi.yaml --fail-severity=hint
```

Le workflow `.github/workflows/ci.yml` lance les tests et Schemathesis sur GitHub Actions ; `/health/live` fournit son endpoint d'attente. Le workflow `.github/workflows/openapi.yml` publie séparément la documentation Redoc après validation sur `main`. Les requêtes Bruno de `bruno/mock/` ciblent le mock Prism ; pour tester l'API réelle, sélectionne l'environnement `local` et configure un jeton JWT valide. Le mock-token n'est pas un jeton accepté par l'API réelle.

### Vérifications S5

Les tests d'intégration Symfony utilisent `WebTestCase` et n'ouvrent pas de port. Les tests s'exécutent dans une transaction isolée via DAMA Doctrine Test Bundle. Pour lancer le test de contrat comme dans CI, avec l'API déjà démarrée, le schéma monté sur `/specs` et `$TOKEN` généré :

```bash
docker run --rm --network host -v "$PWD:/specs" ghcr.io/schemathesis/schemathesis:stable \
  --config-file /specs/schemathesis.toml run /specs/openapi.yaml --url http://localhost:3000/v1 --checks all \
  --exclude-checks ensure_resource_availability \
  -H "Authorization: Bearer $TOKEN"
```

La vérification `ensure_resource_availability` est exclue du parcours stateful : une serre créée peut légitimement ne pas encore avoir de capteur, alors que l'ingestion de mesures exige un capteur existant. Les autres vérifications, dont `use_after_free`, restent actives. Le statut `413` est configuré comme rejet valide pour les lots dépassant la limite documentée dans OpenAPI.

Lire le résumé Schemathesis, reproduire un échec avec son `curl`, puis ajouter un test d'intégration avant le commit dédié `fix(s05)`.

### Points à vérifier avant remise

- Comparer les statuts réels à ceux des requêtes Bruno de S3 et du contrat OpenAPI.
- Vérifier `application/problem+json` pour les erreurs `400` et `404` et l'absence de traces d'exception dans les réponses `500`.
- Exécuter les tests PHPUnit et le test de fumée contre une base de test propre.
- Le contrat contient les routes CRUD complémentaires des serres et capteurs pour répondre à l'exigence TP4 ; cette extension doit être validée par l'enseignant si le contrat initial devait rester strictement inchangé.
- Les règles métier et l'accès aux données sont délégués aux services et dépôts ; le contrôleur conserve le routage HTTP et la mise en forme des réponses.

Voir `docs/TP4-fichiers.md` pour l'inventaire des changements.
