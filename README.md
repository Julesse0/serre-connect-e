# Serre connectée

## Membres et référents

| Membre | Rôle de référent |
|---|---|
| Marin Clément | Front (Interface Web) |
| Duhayon Tom | Sécurité |
| Martinez Nicolas | Tests / CI (intégration continue) |
| Hospital Jules | IoT (Internet of Things) / client |

## Sujet

Un réseau de maraîchers suit ses serres à distance et pilote leur arrosage. Les serres mesurent la température ainsi que l’humidité de l’air et du sol, puis transmettent ces mesures à un serveur capable de fournir des historiques agrégés et de recevoir des commandes d’arrosage.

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

- `src/Controller/ApiController.php` : couche HTTP, routes Symfony et construction des réponses.
- `src/Dto/*Payload.php` : objets d'entrée validés avec les contraintes Symfony Validator et `MapRequestPayload`.
- `src/Service/GreenhouseService.php` et `src/Service/SensorService.php` : règles métier CRUD des deux ressources principales.
- `src/Repository/` : accès à PostgreSQL via Doctrine.
- `src/EventSubscriber/ApiExceptionSubscriber.php` : gestion globale des erreurs `kernel.exception`, au format `application/problem+json`.

Les listes paginées utilisent une pagination par offset (`page` et `limit`) : elle est simple à parcourir pour le TP, les résultats sont triés par identifiant et `limit` est plafonné à 100. Les réponses incluent `links.self`, `links.previous` si applicable et `links.next` si une page suivante existe.

### Démarrer l'API (Docker)

Depuis la racine du dépôt :

```bash
cp app/.env.example app/.env.local
```

Dans `app/.env.local`, définis un `APP_SECRET` et un `JWT_SECRET` aléatoires (par exemple `openssl rand -hex 32`). La `DATABASE_URL` de l'exemple correspond au service `database` du `docker-compose.yml` fourni.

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

Utilise exactement la même valeur `JWT_SECRET` dans `app/.env.local` et dans la commande ci-dessous. Exemple si la valeur est stockée sans guillemets dans le fichier :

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

### Tests automatisés et validation du contrat

```bash
cd app
composer install
./bin/phpunit
php bin/console debug:router
php bin/console lint:container
find src tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

Depuis la racine, valide le contrat OpenAPI avec le workflow `.github/workflows/openapi.yml` (Spectral). Les requêtes Bruno de `bruno/mock/` ciblent le mock Prism ; pour tester l'API réelle, sélectionne l'environnement `local` et configure un jeton JWT valide. Le mock-token n'est pas un jeton accepté par l'API réelle.

### Points à vérifier avant remise

- Comparer les statuts réels à ceux des requêtes Bruno de S3 et du contrat OpenAPI.
- Vérifier `application/problem+json` pour les erreurs `400` et `404` et l'absence de traces d'exception dans les réponses `500`.
- Exécuter les tests PHPUnit et le test de fumée contre une base de test propre.
- Le contrat contient les routes CRUD complémentaires des serres et capteurs pour répondre à l'exigence TP4 ; cette extension doit être validée par l'enseignant si le contrat initial devait rester strictement inchangé.
- Les services métier sont extraits pour le CRUD des serres et capteurs. Certains endpoints de mesure, consigne et arrosage conservent encore de la logique dans `ApiController.php` et pourront être extraits dans une étape ultérieure si l'enseignant interprète la séparation en couches comme obligatoire pour toutes les routes.

Voir `docs/TP4-fichiers.md` pour l'inventaire des changements.
