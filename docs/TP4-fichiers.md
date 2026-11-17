# Fichiers ajoutés et modifiés pour le TP4

## Fichiers ajoutés

- `app/src/Dto/GreenhousePayload.php` : DTO de création/modification d'une serre, contraintes Validator.
- `app/src/Dto/SensorPayload.php` : DTO de création/modification d'un capteur, contraintes Validator.
- `app/src/Dto/ActuatorPayload.php` : DTO de création d'actionneur.
- `app/src/Dto/HumiditySetpointPayload.php` : validation de la consigne entre 0 et 100.
- `app/src/Dto/IrrigationCommandPayload.php` : validation de la durée d'arrosage entre 1 et 3600 secondes.
- `app/src/Dto/IrrigationStatusPayload.php` : validation des transitions d'état acceptées par l'API.
- `app/src/Dto/MeasurementBatchPayload.php` : validation des lots de mesures (1 à 5000 éléments et champs stricts).
- `app/src/Service/GreenhouseService.php` : logique métier CRUD des serres.
- `app/src/Service/SensorService.php` : logique métier CRUD des capteurs.
- `app/src/Service/ApiOperationsService.php` : cas d'usage métier des mesures, actionneurs, consignes, commandes d'arrosage et pagination.
- `app/src/Controller/HealthController.php` : endpoint `/health/live` pour le contrôle de disponibilité et le job de contrat.
- `app/tests/Controller/ApiControllerTest.php` : tests HTTP d'intégration Symfony via `WebTestCase`.
- `app/tests/Dto/PayloadValidationTest.php` : tests unitaires de validation des DTO.
- `scripts/generate-dev-jwt.php` : génération d'un JWT de développement pour tester les routes protégées.
- `scripts/test-tp4.sh` : test de fumée HTTP des statuts, Location, erreurs RFC 9457 et pagination.
- `bruno/environments/local.bru` : environnement Bruno pointant vers `http://localhost:3000/v1` (configurer la variable `apiToken` avec un JWT local).

## Fichiers modifiés

- `app/src/Controller/ApiController.php` : routes HTTP, `MapRequestPayload`, DTO validés, délégation des cas d'usage aux services et mise en forme des réponses avec liens de pagination `self`/`previous`/`next`.
- `app/src/EventSubscriber/ApiExceptionSubscriber.php` : erreurs Problem Details, champ `errors` pour les 400, types stables, log serveur des erreurs 500, conservation du 413 pour les lots trop volumineux.
- `app/config/packages/framework.yaml` : activation explicite du Serializer Symfony.
- `app/.env.example` : `DATABASE_URL` alignée sur les identifiants du Docker Compose du dépôt.
- `docker-compose.yml` : publication HTTP sur le port 3000 conformément au point de contrôle TP4.
- `openapi.yaml` : serveur local en port 3000 et schéma des liens de pagination.
- `README.md` : commandes reproductibles de lancement et de test.
- `.github/workflows/ci.yml` : jobs d'intégration continue PHPUnit/Spectral et Schemathesis.
- `IA.md` : déclaration de l'aide ChatGPT pour les modifications TP4.

## Fichiers supprimés

Aucun fichier source existant n'a été supprimé.

## Limites et vérifications restantes

- Les routes CRUD des serres et capteurs complètent le contrat initial afin de satisfaire le CRUD demandé au TP4. Faire confirmer ce choix si le contrat devait rester inchangé.
- Les tests HTTP complets, PHPUnit et le lint Spectral doivent être exécutés avant la remise et leurs résultats vérifiés sur le dépôt concerné.
