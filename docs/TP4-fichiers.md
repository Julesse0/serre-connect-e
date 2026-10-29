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
- `app/tests/Dto/PayloadValidationTest.php` : tests unitaires de validation des DTO.
- `scripts/generate-dev-jwt.docker compose ps` : génération d'un JWT de développement pour tester les routes protégées.
- `scripts/test-tp4.sh` : test de fumée HTTP des statuts, Location, erreurs RFC 9457 et pagination.
- `bruno/environments/local.bru` : environnement Bruno pointant vers `http://localhost:3000/v1` (configurer la variable `apiToken` avec un JWT local).

## Fichiers modifiés

- `app/src/Controller/ApiController.php` : utilisation de `MapRequestPayload` et DTO validés pour les corps JSON, appels aux services métier CRUD, liens de pagination `self`/`previous`/`next`.
- `app/src/EventSubscriber/ApiExceptionSubscriber.php` : erreurs Problem Details, champ `errors` pour les 400, types stables, log serveur des erreurs 500, conservation du 413 pour les lots trop volumineux.
- `app/config/packages/framework.yaml` : activation explicite du Serializer Symfony.
- `app/.env.example` : `DATABASE_URL` alignée sur les identifiants du Docker Compose du dépôt.
- `docker-compose.yml` : publication HTTP sur le port 3000 conformément au point de contrôle TP4.
- `openapi.yaml` : serveur local en port 3000 et schéma des liens de pagination.
- `README.md` : commandes reproductibles de lancement et de test.
- `IA.md` : déclaration de l'aide ChatGPT pour les modifications TP4.

## Fichiers supprimés

Aucun fichier source existant n'a été supprimé.

## Limites et vérifications restantes

- L'environnement de génération ne possède pas Docker ni `app/vendor`; les tests Symfony/PHPUnit et les requêtes HTTP réelles ne peuvent donc pas être exécutés ici.
- La syntaxe PHP est contrôlée avec `php -l`, `composer.json` est validé, et le YAML OpenAPI est analysé syntaxiquement.
- Les services métier sont extraits pour les CRUD des serres et capteurs. Les endpoints de mesures, consigne et arrosage contiennent encore quelques règles dans `ApiController.php`; si l'enseignant exige une séparation stricte pour toutes les routes, extraire ces opérations dans des services supplémentaires.
- Les opérations CRUD ajoutées aux serres/capteurs étendent le contrat fourni pour répondre au TP4. Faire confirmer ce choix si le contrat devait rester inchangé.
