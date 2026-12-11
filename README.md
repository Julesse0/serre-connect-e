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

La génération de l'ETag de consigne est centralisée dans `computeSetpointEtag` (voir [ApiController.php](./app/src/Controller/ApiController.php)) ; les arbitrages complets figurent dans [l'ADR de versionnement](./docs/adr/0001-versioning.md).

## S8 — Authentification et autorisation

Toutes les routes `/v1` exigent un jeton Bearer JWT, vérifié par [`JwtVerifier`](./app/src/Security/JwtVerifier.php) avec `web-token/jwt-library` : signature RS256 contre une JWKS, puis `exp`, `iss` et `aud`. L'algorithme est imposé côté serveur (jamais lu dans le jeton, `none` n'est jamais accepté) ; toute exception de vérification devient un `401` au format `application/problem+json`, jamais un `500`.

Trois rôles portent la matrice d'autorisation détaillée dans [`docs/design.md`](./docs/design.md#4-autorisation--rôles-et-contrôle-daccès-s8) : `ROLE_EXPLOITANT` (le maraîcher), `ROLE_PASSERELLE` (la passerelle IoT, ingestion des mesures uniquement) et `ROLE_ACTIONNEUR` (la vanne d'arrosage, lecture et compte rendu de ses commandes). Un jeton `ROLE_ACTIONNEUR` doit inclure son `device_id` enregistré; les commandes sont limitées à cet actionneur et ses identifiants peuvent être révoqués par l'exploitant. Deux contrôles s'appliquent à chaque opération : au niveau fonction (BFLA, API5), un rôle absent renvoie `403` ; au niveau objet (BOLA, API1), chaque serre appartient à un maraîcher (`ownerId`) et l'accès à celle d'un autre renvoie `404`, y compris sur les listes et les sous-ressources. Les deux sont couverts par [`AuthenticationAuthorizationTest`](./app/tests/Security/AuthenticationAuthorizationTest.php) (jeton absent, malformé, `alg: none`, signé par une autre clé, expiré, mauvaise audience/émetteur, rôle absent, objet d'un autre utilisateur, portée par actionneur, rejeu et révocation).

L'API ne délivre jamais de jeton elle-même (c'est un *resource server*) ; `bin/console app:dev-jwt:print` en signe un de test avec une clé générée localement (voir ci-dessus, « Générer un JWT local »).

## S10 — Contrôles de sécurité en CI

Le job `security` de la [CI](./.github/workflows/ci.yml) enchaîne trois contrôles à chaque push :

- **SCA :** `composer audit --locked`.
- **Secrets :** Gitleaks sur tout l'historique.
- **DAST :** scan ZAP de l'API authentifiée. Le rapport `zap-report.html` est publié en artefact.

Le tri de chaque résultat (ZAP, `composer audit`, Gitleaks, Semgrep) et les décisions associées figurent dans [docs/securite.md](./docs/securite.md). Les faux positifs sont ignorés explicitement dans [zap-rules.conf](./zap-rules.conf) et [.gitleaksignore](./.gitleaksignore).

Lancer le scan ZAP en local, API démarrée sur une base vide avec `API_RATE_LIMIT=100000` dans `app/.env.local` :

```bash
export TOKEN="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"
bash scripts/seed-zap.sh
bash scripts/zap-scan.sh   # 0 : rien, 1 : FAIL, 2 : WARN
```

`zap-coverage.txt` liste les routes réellement appelées et leurs statuts HTTP : les 29 opérations du contrat (22 jusqu'en S10, 7 ajoutées en S12) sont couvertes, sans aucun 401, 403 ou 429. La limite de débit vaut toujours 60 requêtes par minute par défaut ; `API_RATE_LIMIT` ne sert qu'au scan.

## S11 — Client résilient AirQuality

Le dossier [clients/](./clients/) contient le client **AirQuality**, généré en TypeScript depuis le contrat OpenAPI partenaire fourni, avec commandes de lecture paginée, création d'alerte, affichage des erreurs métier, retry sélectif et une démonstration de deux réponses `503` suivies d'un succès. Les prérequis, commandes et limites d'idempotence sont documentés dans [clients/README.md](./clients/README.md).

## S12 — Devices simulés, ingestion et notifications

Le volet IoT est branché de bout en bout : des devices simulés envoient de la télémétrie, l'API la dédoublonne et notifie les maraîchers par **webhook signé** (variante A du TP). Les arbitrages sont dans l'[ADR 0003](./docs/adr/0003-cles-api-et-webhooks.md).

**Clés d'API par device.** L'exploitant crée une clé par passerelle (`POST /v1/greenhouses/{id}/device-keys`), la liste (`GET`) et la révoque (`DELETE …/{keyId}`). La clé (`dev_…`) est renvoyée **une seule fois** ; la base ne garde que son empreinte SHA-256. Présentée dans `X-Api-Key`, elle n'autorise que l'envoi de mesures à **sa** serre (une autre serre répond `404`, toute autre route `403`) ; absente, inconnue ou révoquée, elle donne `401`. Chaque clé a son propre quota de 60 requêtes par minute.

**Ingestion.** `POST /v1/greenhouses/{id}/measurements` accepte un lot validé par schéma, atomique et plafonné à 5 000 mesures (`413` au-delà). L'horodatage du device (`measuredAt`) est conservé, l'horodatage serveur est ajouté (`received_at`, renvoyé dans `receivedAt`). La clé d'unicité est (capteur, `measuredAt`) : une mesure déjà connue est ignorée et comptée dans `duplicates`, donc rejouer un lot ne crée rien. La réponse est `201` car le traitement est synchrone (un `202` supposerait une file de traitement différé, inutile à ce volume). La lecture agrégée existe déjà : `GET …/measurements/history?granularity=hour|day&from=…&to=…` fait office de `?pas=1h`.

**Simulateur** ([simulateur/](./simulateur/README.md)). N devices créent leur serre, leurs capteurs et leur clé, puis envoient un lot toutes les X secondes. Pendant la coupure réseau, les mesures s'accumulent dans une file locale persistée sur disque, puis sont renvoyées par lots de 500 au retour du réseau ; le rejeu est sans danger grâce au dédoublonnage. Prérequis : Node.js 22, `API_RATE_LIMIT=1000` dans `app/.env.local` (l'approvisionnement fait une centaine d'appels).

```bash
export SERRE_JWT="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"
node simulateur/index.js --devices 20 --intervalle 5 --coupure 30
```

**Webhooks signés.** `POST /v1/greenhouses/{id}/webhooks` déclare une URL **https** (adresses privées, locales ou réservées refusées à l'inscription, puis à chaque connexion ; pas de redirection) et renvoie une fois son secret `whsec_…`. Événements : `humidity.below_setpoint` (au plus une alerte toutes les 15 minutes par abonné), `irrigation.command.created` et `irrigation.command.status_changed`. Chaque livraison est enregistrée dans une boîte d'envoi, puis envoyée par le worker avec retries à backoff exponentiel (≈ 10 s à 160 s, 6 tentatives) ; `GET …/webhooks/{id}/deliveries` expose le journal de chaque tentative. Le corps est signé en HMAC-SHA256 sur `horodatage.corps` et envoyé dans `Webhook-Signature: t=…,v1=…` ; le format est décrit dans la section `webhooks` du [contrat](./openapi.yaml).

**Récepteur de test** ([recepteur-webhook/](./recepteur-webhook/README.md)). Il recalcule la signature sur le corps brut, la compare en temps constant, refuse un horodatage de plus de 5 minutes (`400`), un corps altéré (`401`) et un rejeu exact (`409`). Démonstration complète, avec deux échecs `503` volontaires rejoués par l'API :

```bash
# 1. Démarrer l'API avec, dans app/.env.local : API_RATE_LIMIT=1000 et WEBHOOK_ALLOW_PRIVATE_TARGETS=1 (démo locale uniquement)
# 2. Créer une serre avec un capteur d'humidité du sol, une consigne, une clé de device et un webhook
#    vers http://host.docker.internal:4000/webhook ; noter le secret affiché.
# 3. Récepteur et worker, chacun dans son terminal :
WEBHOOK_SECRET=whsec_… FAIL_FIRST=2 FORCE_STATUS=503 node recepteur-webhook/index.js
docker compose --profile webhooks up webhook-worker      # ou : docker compose exec web php bin/console app:webhooks:deliver --loop
# 4. Envoyer une humidité sous la consigne avec la clé du device : l'alerte est livrée à la 3e tentative.
```

**Vérifications.** PHPUnit couvre les quatre scénarios exigés (lot valide, lot trop gros, clé absente ou révoquée, rejeu idempotent) dans [`DeviceIngestionTest`](./app/tests/Controller/DeviceIngestionTest.php), ainsi que les webhooks (signature, anti-SSRF, retries, journal, réservation entre workers). Un vecteur de signature fixe est partagé entre PHPUnit et le récepteur Node, qui garantit que les deux langages se comprennent. Les tests Node tournent avec `npm test` dans `simulateur/` et `recepteur-webhook/`. Schemathesis a été relancé sur les opérations ajoutées (2 329 cas, 0 échec) et les jobs `test`, `contract` et `security` de la CI passent au vert.

**Limites.** Le secret d'un webhook est stocké en clair (un HMAC exige de le relire) : à chiffrer hors base en production. La livraison est « au moins une fois » : l'abonné dédoublonne sur `Webhook-Id`. Le scan ZAP de la CI couvre les sept nouvelles opérations (jeu de données de `scripts/seed-zap.sh`) et reste à 0 alerte.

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

Dans `app/.env.local`, remplace `APP_SECRET` par une valeur générée avec `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Ne partage pas et ne committe pas ce fichier. `JWT_ISSUER` et `JWT_AUDIENCE` ne sont pas des secrets (ce sont de simples identifiants vérifiés dans chaque jeton) : les valeurs par défaut conviennent en local. La `DATABASE_URL` de l'exemple correspond au service `database` du `docker-compose.yml` fourni. `app/.env` contient les valeurs par défaut nécessaires notamment en environnement de test ; conserve ce fichier local et non committé.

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

L'API est un *resource server* : elle ne fait que **vérifier** les jetons (signature RS256, `exp`, `iss`, `aud`), elle n'en émet jamais via une route HTTP. Pour développer sans serveur d'autorisation, une commande console signe un jeton de test avec une clé générée localement au premier accès (`app/var/jwt/`, jamais committée) :

```bash
docker compose exec web php bin/console app:dev-jwt:print
```

Par défaut, le jeton de développement porte les trois rôles et `device_id=1`. `--sub`, `--roles`, `--device-id` et `--ttl` permettent de choisir l'identité, le rôle et l'actionneur correspondant (voir `docs/design.md`, section « Autorisation »). En environnement réel, le fournisseur d'identité doit émettre un jeton distinct par actionneur enregistré. Pour ne récupérer que le jeton, sans habillage :

```bash
TOKEN="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"
curl -i http://localhost:3000/v1/greenhouses -H "Authorization: Bearer $TOKEN"
```

Sous PowerShell :

```powershell
$token = (docker compose exec -T web php bin/console app:dev-jwt:print --raw).Trim()
curl.exe -i http://localhost:3000/v1/greenhouses -H ("Authorization: Bearer " + $token)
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

Le workflow `.github/workflows/ci.yml` lance les tests et Schemathesis sur GitHub Actions ; `/health/live` fournit son endpoint d'attente. Le workflow `.github/workflows/openapi.yml` publie séparément la documentation Redoc après validation lors d'un push sur `main` portant sur les fichiers surveillés, à condition que GitHub Pages soit configuré pour le dépôt. Les requêtes Bruno de `bruno/mock/` ciblent le mock Prism ; pour tester l'API réelle, sélectionne l'environnement `local` et configure un jeton JWT valide. Le mock-token n'est pas un jeton accepté par l'API réelle.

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
