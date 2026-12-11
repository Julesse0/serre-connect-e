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
- Outil : ChatGPT (OpenAI), via Copilot SDK dans VS Code.
- Usage : tests rouge/vert et implémentation du rate limiting (T3), de l'identité par actionneur, de la révocation et de la protection contre le rejeu (T2); restriction des identifiants de requête journalisés aux formats opaques; pour T5, ajout d'un test rouge/vert confirmant le rejet strict des champs supplémentaires déjà appliqué. Mise à jour du contrat et de la documentation.
- Partie concernée : authentification JWT, journalisation de sécurité, entité/migration Actionneur, contrôleur et services d'arrosage, commande de jeton de développement, tests PHPUnit, `openapi.yaml`, README, `docs/design.md`, ADR 0002, `docs/threat-model.md` et cette déclaration.
### Vérifications S9
- Tests rouge/vert : T3 échoue sans le hook de rate limit (`200` au lieu de `429`), puis passe avec `Retry-After` (1 test, 4 assertions). T5 échoue si les champs supplémentaires sont autorisés (`201` et commande créée), puis passe en mode strict (1 test, 5 assertions). Les cinq tests T2 échouent avant les protections (portée d'actionneur, rejeu, identité manquante, listing et révocation), puis passent après (5 tests, 17 assertions). Le test de journalisation échoue quand un identifiant ressemble à un JWT, puis passe après remplacement par un identifiant opaque (1 test, 4 assertions).
- Validation finale : PHPUnit complet vert (79 tests, 327 assertions).
- Vérification des journaux pendant PHPUnit : refus `401`, `403` et `429` émis avec route et identifiant de requête; utilisateur anonyme ou identifiant haché, sans jeton brut visible.
- T1 reste couvert par les contrôles d'accès objet S8; T2 et T3 sont traitées en S9. Le rate limiting HTTP ne remplace pas un quota métier d'arrosage par serre.

## Aide pour la cartographie SOA
- Outil : assistant IA utilisant Copilot SDK dans VS Code en s'inspirant des templates du cours
- Usage : analyse du projet de serre connectée et 1ère rédaction des hypothèses, capacités métier, services candidats et écartés, ainsi que du choix et des opérations envisagées pour le prototype SOAP.
- Partie concernée : une première version de `n4/cartographie.md`. Les choix et hypothèses ont été relu par moi même (Jules en accord avec l'exmple dans le cours) et valider par le groupe avant remise.

## Aide complémentaire utilisée pour la préparation S10
- Outil : Claude (Anthropic), modèle Claude Opus 5.5.
- Usage :
  - **ZAP :** exécution du scan avec la commande du TP. Diagnostic de sa faible couverture : paramètres de chemin non substitués, `DELETE` détruisant le jeu de données, `If-Match` exigé, limitation de débit. Écriture de `scripts/zap-scan.sh`, `scripts/zap_hooks.py`, `scripts/seed-zap.sh` et `zap-rules.conf`.
  - **Correctifs :** en-têtes de sécurité, erreurs `problem+json` hors `/v1`, durcissement du Dockerfile, limite de débit configurable, avec trois tests de non-régression vérifiés en échec avant le correctif puis au vert après.
  - **Audits :** audit hors ligne de `composer.lock` contre la base FriendsOfPHP, Gitleaks sur l'historique et Semgrep. Les règles Semgrep viennent du registre public, `--config auto` étant inaccessible depuis l'environnement d'analyse.
  - **CI :** job `security` et épinglage des actions GitHub par SHA.
  - **Rédaction :** `docs/securite.md`, finalisation de `docs/rapport-audit.md` (synthèse, limites, preuve avant / après BOLA et BFLA rejouée sur notre API), section S10 du README.
- Partie concernée : `app/src/EventSubscriber/ApiExceptionSubscriber.php`, `app/config/packages/framework.yaml`, `app/config/services.yaml`, `app/tests/Controller/ApiControllerTest.php`, `docker/apache/Dockerfile`, `.github/workflows/ci.yml`, `.github/workflows/openapi.yml`, `scripts/`, `zap-rules.conf`, `.gitleaksignore`, `.gitignore`, `preuves/bfla-liste-utilisateurs.sh`, `docs/`, `README.md` et cette déclaration.
- Vérifications réalisées :
  - PHPUnit : 82 tests, 340 assertions.
  - ZAP : code de sortie 2 avant le correctif, 0 après ; 22 opérations sur 22 couvertes.
  - Gitleaks : aucune fuite restante après traitement.
  - Semgrep : 16 résultats, puis 4 justifiés.
- Vérification humaine : relecture du code et de la démonstration par l'équipe avant la fusion de la PR.
  - `composer update` des 15 paquets signalés, puis `composer audit` (voir `docs/securite.md` §2) ;
  - relancer Semgrep avec la commande exacte du TP (`--config auto`) ;
  - vérifier que le job `security` passe au vert sur GitHub Actions.

## Aide S12
- Outil : Claude Code (Anthropic), modèle Sonnet 5.5.
- Usage :
  - **API :** clés d'API par device hachées et révocables (entité, service, authentificateur `X-Api-Key`, routes d'administration, quota par clé) ; ingestion dédoublonnée (contrainte d'unicité, `ON CONFLICT DO NOTHING`, horodatage serveur) ; webhooks signés (abonnements, anti-SSRF, boîte d'envoi, retries avec backoff, journal des tentatives, commande `app:webhooks:deliver`, service Docker optionnel) ; migration.
  - **Clients Node :** simulateur de devices avec file locale et coupure réseau (`simulateur/`), récepteur de test qui vérifie la signature (`recepteur-webhook/`). Écrits en parallèle par un sous-agent, puis relus.
  - **Contrat et documentation :** nouvelles opérations, section `webhooks` et schéma de sécurité `X-Api-Key` dans `openapi.yaml`, ADR 0003, `docs/design.md`, section S12 du README, jeu de données et règles du scan ZAP, étapes de CI.
  - **Diagnostic :** deux défauts de contrat trouvés par Schemathesis (schémas `allOf` incompatibles avec `additionalProperties: false`, refus légitime d'une URL par la politique anti-SSRF) ; un défaut de conception d'une revue de sécurité automatique (réservation de livraison plus courte que la passe, horodatage de signature figé, retard d'un abonné pénalisant les autres), corrigé avec tests.
- Partie concernée : `app/src/` (Entity, Security, Service, Controller, Webhook, Command, Repository), `app/migrations/`, `app/tests/`, `simulateur/`, `recepteur-webhook/`, `openapi.yaml`, `schemathesis.toml`, `scripts/seed-zap.sh`, `scripts/zap-scan.sh`, `docker-compose.yml`, `.github/workflows/ci.yml`, `docs/`, `README.md` et cette déclaration.
- Vérifications réalisées :
  - PHPUnit : suite complète verte (voir le README pour les scénarios) ; un contrôle de mutation (retrait de `ON CONFLICT`) fait bien échouer les tests de rejeu.
  - Node : `node --test` dans `simulateur/` et `recepteur-webhook/`.
  - Spectral sur les trois contrats ; Schemathesis sur les opérations ajoutées ; CI GitHub Actions verte (`test`, `contract`, `security` dont ZAP), `zap-coverage.txt` mis à jour depuis son artefact.
  - Démonstration réelle contre l'API en Docker : simulateur avec coupure réseau et rejeu, webhook livré à la 3e tentative après deux `503` forcés, récepteur refusant corps altéré, rejeu et horodatage périmé.
- Vérification humaine : relecture du code et de la démonstration par l'équipe avant la fusion de la PR.

## Aide S15 (mini-projet SOA, individuel)
- Outil : Claude (Anthropic), modèle Claude Opus 5.5.
- Usage :
  - **Analyse :** lecture de la cartographie S13, du WSDL et du serveur S14, et du code de l'API (entités, services, limites, événements webhook) pour remplir les fiches avec des valeurs réelles.
  - **Rédaction :** diagramme d'architecture logique et ses deux flux, analyse de dépendances, trajectoire, trois fiches de service, conditions de succès.
  - **Relecture :** relecture de cohérence cartographie / architecture / WSDL ; l'écart entre les fautes annoncées en S13 et le WSDL 1.0 a été relevé.
- Partie concernée : `n4/architecture-logique.md`, `n4/fiches/`, `n4/conditions-succes.md`, section S15 de `n4/README.md`.
- Vérifications réalisées :
  - diagramme Mermaid rendu avec `mermaid-cli` ;
  - chaque valeur citée du code (codes HTTP, limites, événements, fautes SOAP) vérifiée dans les sources.
- Vérification humaine :
  - les niveaux de service (disponibilité, temps de réponse, délais de support) sont des engagements proposés, à valider par l'auteur ;
  - les rubriques des fiches sont à aligner sur le gabarit de la ressource « Sujet mini-projet SOA », que je n'avais pas sous la main.
