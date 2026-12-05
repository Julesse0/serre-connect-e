# Déclaration d’usage des IA génératives

## Outil utilisé
- GitHub Copilot
- Modèle : MAI-Code-1.1-Flash

## Usage
L’outil a été utilisé pour :
- générer les classes du modèle métier (entités, enums, DTO, exceptions),
- proposer les implémentations de repositories Doctrine,
- rédiger les tests TDD repository/entity,
- aider à la configuration Symfony/Doctrine/PHPUnit,
- vérifier la cohérence des migrations et la résolution de diagnostics PHP.

## Partie du travail concernée
- Modèle de données : entités, enums, repositories, DTO, exceptions,
- Tests et validation TDD,
- Configuration de l’environnement PHPUnit et de la base de test,
- Vérification globale de la suite de tests.


## Aide complémentaire utilisée pour la version TP4
- Outil : ChatGPT (OpenAI).
- Usage : revue de conformité par rapport à l'énoncé TP4, proposition et préparation de DTO Symfony validés par Validator, intégration de `MapRequestPayload` sur les opérations CRUD des serres et capteurs, extraction des services métier CRUD, amélioration du gestionnaire RFC 9457, ajout des liens de pagination et rédaction des procédures de test.
- Partie concernée : contrôleur API, DTO d'entrée, services métier, gestionnaire d'exceptions, contrat OpenAPI, configuration et documentation de test.
- Vérification humaine : installation Composer, tests PHPUnit, démarrage Docker et tests HTTP réels doivent être exécutés avant la remise.

## Aide complémentaire utilisée pour la préparation S5
- Outil : ChatGPT (OpenAI).
- Usage : audit des critères S5, extraction des cas d'usage HTTP hors du contrôleur, proposition d'une route de santé, de tests d'intégration `WebTestCase` et d'un workflow GitHub Actions avec PHPUnit, Spectral et Schemathesis ; analyse de l'échec Schemathesis ST204 et correction de la propagation de l'en-tête `Allow` avec son test d'intégration.
- Partie concernée : services, contrôleurs, gestionnaire d'exceptions, tests d'intégration, workflow CI, README et cette déclaration.
- Usage complémentaire : analyse des échecs CI Schemathesis ST101/ST202/ST302, alignement des bornes d'identifiants et de pagination sur PostgreSQL, acceptation des nombres entiers décimaux JSON, réponse `404` pour un capteur absent et réglage de l'inférence des liens stateful.
- Partie concernée : contrat OpenAPI, DTO, repository, services, contrôleur, tests d'intégration et configuration Schemathesis.
- Vérifications humaines réalisées : PHPUnit (52 tests, 199 assertions), lecture des rapports Schemathesis, reproduction de ST204, puis ajout de son correctif et test. Le nouveau rapport CI reste à valider après ces corrections.
- Correctifs issus du dernier rapport CI : l'historique retourne une page vide pour un intervalle vide ou inversé (ST202), le rejet 413 des lots trop volumineux est reconnu dans Schemathesis, et le contrôle stateful d'accessibilité immédiate est exclu car une serre fraîchement créée peut ne pas encore avoir de capteur. Test repository et test HTTP ajoutés pour l'intervalle vide.
- Nouveau rapport CI : validation stricte des paramètres date-time vides/incomplets de l'historique (ST201) et prise en charge des `sensorId` JSON sous forme décimale entière (ST202), avec tests HTTP de régression.

## Aide complémentaire utilisée pour la préparation S6
- Outil : ChatGPT (OpenAI), via Copilot SDK dans VS Code.
- Usage : adaptation du contrat OpenAPI v2 pour la consigne d'humidité, rédaction de l'ADR de versionnement, ajout des en-têtes de dépréciation v1, implémentation du contrôle ETag/If-Match, diagnostic de l'échec Schemathesis ST202 lié aux préconditions et réglage des statuts 412/428 attendus pour cette opération.
- Partie concernée : `openapi-v2.yaml`, `openapi.yaml`, contrôleur et services Symfony, tests d'intégration, workflows GitHub Actions, `schemathesis.toml` et documentation.
- Vérification humaine : les tests PHPUnit, Spectral, oasdiff et le démarrage HTTP doivent être exécutés avant la remise finale.

## Aide complémentaire utilisée pour la préparation S8
- Outil : Claude Code (Anthropic), modèle Sonnet 5.
- Usage : remplacement de la vérification JWT HMAC codée à la main par `web-token/jwt-library` (RS256, JWKS locale générée au démarrage, vérification `exp`/`iss`/`aud`) ; ajout du propriétaire (`ownerId`) des serres et du contrôle d'accès objet (BOLA, API1) dans `GreenhouseService`/`SensorService`/`ApiOperationsService` ; ajout de trois rôles (`ROLE_EXPLOITANT`, `ROLE_PASSERELLE`, `ROLE_ACTIONNEUR`) et du contrôle d'accès fonction (BFLA, API5) dans `ApiController` ; migration de base de données associée ; commande console `app:dev-jwt:print` pour émettre des jetons de test ; mise à jour du job Schemathesis de la CI ; rédaction de la matrice rôles × actions dans `docs/design.md`, de l'ADR 0002 sur l'authentification des devices et mise à jour de `docs/threat-model.md` (T1, T2).
- Partie concernée : `src/Security/`, `src/Command/DevJwtPrintCommand.php`, `src/Controller/ApiController.php`, `src/Service/*`, `src/EventSubscriber/ApiExceptionSubscriber.php`, `src/Entity/Greenhouse.php`, la migration associée, `scripts/generate-dev-jwt.php`, les tests `tests/Security/`, le contrat OpenAPI (réponses `403` manquantes sur six opérations), `.github/workflows/ci.yml`, `README.md`, `docs/design.md`, `docs/threat-model.md`, `docs/adr/0002-authentification-devices.md`.
- Vérification humaine : suite PHPUnit complète exécutée (70 tests, 293 assertions) après chaque étape ; lint Spectral des deux contrats ; parcours Schemathesis complet rejoué contre l'API réelle (3679 cas, 0 échec) ; vérifications manuelles en conditions réelles (jeton absent/malformé/expiré/mauvaise audience → 401, rôle insuffisant → 403, serre d'un autre exploitant en lecture et en écriture → 404) via `curl` contre le conteneur Docker démarré localement.
## Aide S9
- Outil : ChatGPT (OpenAI), agent Codex.
- Usage : inspection du modèle de menace et du code, proposition des tests de régression, implémentation du rate limiting, du plafond de durée d'historique, journalisation des refus, mise à jour des contrats et de la documentation. T1/T2 ont ensuite été repris par S8 sur la base de l'architecture fusionnée depuis `origin/main`.
- Partie concernée : `app/src/EventSubscriber/ApiSecuritySubscriber.php`, `app/src/Service/ApiOperationsService.php`, configuration Symfony, tests d'intégration, `openapi.yaml`, `docs/threat-model.md` et cette déclaration.
### Vérifications S9
- Menaces prioritaires : T1/T2 disposent de protections S8; T3 reçoit un rate limit global par utilisateur authentifié ou IP publique.
- Contrôles complémentaires : champ réservé `status` refusé (T5) et historique plafonné à 366 jours (T7). Le rate limiting ne remplace pas un quota métier d'arrosage par serre.
- Outil : ChatGPT (OpenAI), via Copilot SDK dans VS Code. Usage : analyse, tests de régression, aide à l'implémentation et mise à jour du code et de la documentation.
- Validation S9 : le test T3 vérifie N+1 requêtes et `Retry-After`; les tests T1/T2 couvrent les autorisations de l'architecture S8. La suite PHPUnit et les logs seront relancés après intégration du pull.
- T5 existait avant S9 : son test a été exécuté en rouge après retrait temporaire du garde-fou (HTTP 201 et commande créée), puis en vert après rétablissement (HTTP 400, aucune commande). Le test valide la régression, sans prétendre que le contrôle existant a été nouvellement écrit en S9.
