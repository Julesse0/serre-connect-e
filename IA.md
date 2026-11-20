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

## Aide complémentaire utilisée pour la préparation S7
- Outil : Claude (Anthropic), modèle Claude Opus 5.5.
- Usage : lecture du code de l'API (authentification JWT, `security.yaml`, contrôleur, services, DTO, `docker-compose.yml`) pour proposer le diagramme de flux Mermaid, le tableau des menaces STRIDE rattachées au Top 10 OWASP API 2023 et le choix des trois menaces prioritaires ; préparation du rapport d'audit OWASP Juice Shop (périmètre, commandes de création des comptes de test, inventaire des endpoints à partir de la documentation publique et du trafic attendu, sans lecture du code source de la cible).
- Partie concernée : `docs/threat-model.md`, `docs/rapport-audit.md`, section S7 du `README.md` et cette déclaration.
- Vérification humaine : relecture et ajustement des notes d'impact et de probabilité en groupe ; lancement de Juice Shop sur `localhost`, relevé du tag exact et du port, création des deux comptes de test et confirmation de chaque endpoint de l'inventaire dans le trafic réel avant la remise.
