# Sécurité vérifiée à chaque push (S10)

- **Périmètre :** API Symfony `/v1` du fil rouge, dans l'état S9 (JWT RS256, rôles exploitant / passerelle / actionneur, contrôle de propriété, limitation de débit).
- **Contrôles :** DAST avec ZAP (§1), SCA avec `composer audit` (§2), recherche de secrets avec Gitleaks (§3), SAST avec Semgrep (§4), job `security` de la CI (§5).
- **Règle de décision :** chaque résultat est **corrigé**, **accepté** (avec une justification) ou déclaré **faux positif** (ignoré explicitement : `zap-rules.conf` pour ZAP, `.gitleaksignore` pour Gitleaks). Toutes les alertes de niveau Medium ou plus sont corrigées ou démontrées fausses.

## 1. DAST — scan ZAP de l'API

### 1.1 Exécution

```bash
# API démarrée (docker compose up -d), base migrée et vide, limite de débit relevée (voir 1.2)
export TOKEN="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"
bash scripts/seed-zap.sh   # serre 1, capteurs 1-2, actionneurs 1-2, mesures, consigne, commande 1
bash scripts/zap-scan.sh   # commande du TP + règles de couverture ; écrit zap-report.html
```

`scripts/zap-scan.sh` reprend la commande du TP (`zap-api-scan.py -t openapi.yaml -f openapi -O http://localhost:3000 -r zap-report.html -z "$ZAP_AUTH"`). Il y ajoute :

- `-c zap-rules.conf` : les deux faux positifs ignorés explicitement (Z4, Z5) ;
- `--hook=scripts/zap_hooks.py` : avant l'arrêt de ZAP, écrit `zap-coverage.txt`, la liste des routes réellement appelées avec leurs statuts HTTP ;
- des règles « replacer » supplémentaires, nécessaires à la couverture (voir 1.2).

La CI exécute ce script avec l'image `ghcr.io/zaproxy/zaproxy:stable` (ZAP 2.17.1 en décembre 2026). Le rapport final versionné a été produit avec ZAP 2.17.1 et le même script `zap-api-scan.py` ; le rapport « avant », avec ZAP 2.16.1.

### 1.2 Couverture des routes protégées

Un premier essai avec la commande brute du TP, sur le même `openapi.yaml`, passait bien l'authentification (`GET /v1/greenhouses` en 200), mais **ne testait presque rien** :

| Problème constaté | Cause | Correction |
|---|---|---|
| Les routes `/greenhouses/{greenhouseId}/...` étaient appelées avec `%7BgreenhouseId%7D` littéral et répondaient 404. | L'import OpenAPI de ZAP ne remplace pas les paramètres de chemin déclarés au niveau du chemin (`parameters:` + `$ref`, OpenAPI 3.1). | Règles replacer 3 à 6 : `{greenhouseId}`→1, `{sensorId}`→1, `{commandId}`→1, `{actuatorId}`→2. |
| Le premier `DELETE /greenhouses/1` du scan supprimait la serre de test : toutes les requêtes suivantes répondaient 404. | Le scan actif rejoue chaque opération, y compris les suppressions. | Règles 1 et 2 : les `DELETE` visent la serre 2 et le capteur 2, données « sacrifiables » créées par `seed-zap.sh`. |
| `PUT /humidity-setpoint` répondait toujours 428. | La mise à jour exige `If-Match` (S6). | Règle 7 : en-tête `If-Match: *`, accepté par l'API et sans effet ailleurs. |
| Risque de 429 sur la quasi-totalité du scan. | Limite S9 de 60 requêtes/min par utilisateur, alors que le scan envoie environ 7 600 requêtes avec un seul jeton. | Limite rendue configurable : `limit: '%env(int:API_RATE_LIMIT)%'`, 60 par défaut (`services.yaml`). Le job de scan seul la relève à 100 000. La limitation elle-même reste couverte par PHPUnit (`testRateLimitReturns429AndRetryAfter`). |

**Résultat** (`zap-coverage.txt`) : les **22 opérations** de `openapi.yaml` sont appelées et obtiennent au moins une réponse 2xx. Le scan envoie environ 7 700 requêtes à `/v1`, et **aucune réponse 401, 403 ou 429** n'apparaît : le jeton a été accepté partout. Sans ces corrections, seules `GET` et `POST /v1/greenhouses` répondaient en 2xx.

### 1.3 Tri des alertes

État initial : `docs/securite/zap-report-avant.html`, code S9 d'origine avec la même configuration de scan, **code de sortie 2** (3 WARN). État final : `zap-report.html`, **code de sortie 0** (0 FAIL, 0 WARN).

| # | Alerte ZAP (identifiant) | Risque (confiance) | Instances | Reproductible ? | Impact | Décision | Statut |
|---|---|---|---|---|---|---|---|
| Z1 | Server Leaks Information via « X-Powered-By » (10037) | Low (Medium) | 12 | Oui : `curl -si .../v1/greenhouses` renvoie `X-Powered-By: PHP/8.4.28` (`docs/securite/preuve-avant.txt`). | La version exacte de PHP aide à cibler une CVE connue (PHP a publié deux séries de correctifs critiques en octobre et novembre 2026). | **Corriger** | Corrigé |
| Z2 | X-Content-Type-Options Header Missing (10021) | Low (Medium) | 12 | Oui, sur toutes les réponses JSON. | Un navigateur pourrait interpréter une réponse comme un autre type de contenu (MIME sniffing). Risque faible pour une API JSON, correctif sans coût. | **Corriger** | Corrigé |
| Z3 | Unexpected Content-Type was returned (100001) | Low (High) | 847 (+ 9 en CI, voir Z3 bis) | Oui : `curl -si .../WEB-INF/web.xml` renvoie `text/html` (`preuve-avant.txt`). | **Plus grave que le niveau Low affiché.** Hors `/v1`, Symfony répondait avec sa page d'erreur HTML qui, en `APP_ENV=dev` (valeur de `docker-compose`), expose la trace et les classes internes (`App\Kernel`, `App\EventSubscriber\ApiSecuritySubscriber`, etc.). ZAP a d'ailleurs réutilisé ces noms comme chemins à sonder (1 452 requêtes hors API avant le correctif, 126 après). | **Corriger** | Corrigé |
| Z4 | Timestamp Disclosure - Unix (10096) | Low (Low) | 11 | Oui, mais la valeur est `Deprecation: @1794873600`. | Aucun : c'est la date de dépréciation publique de `/v1` (17/11/2027, RFC 9745), annoncée volontairement depuis S6. | **Faux positif** : `10096 IGNORE` dans `zap-rules.conf` | Ignoré |
| Z3 bis | Unexpected Content-Type was returned (100001), en CI | Low (High) | 9 | Oui, uniquement derrière Apache (le scan local utilisait le serveur PHP intégré) : `/.htaccess` et `/server-status` en 403, `/adminer.php` en 404. | Pages d'erreur HTML d'Apache, produites sans passer par Symfony. | **Corriger** : `ErrorDocument 403/404` vers `public/_errors/*.json`, servis en `application/problem+json` (`docker/apache/vhost.conf`). | Corrigé, à confirmer par la CI |
| Z5 | Path Traversal (6) | **High** (Low) | 1 | **Non.** Selon le passage, la règle se déclenche sur `POST /v1/greenhouses/1/sensors` ou sur `GET /v1/greenhouses/1/sensors/1` (en CI). Par exemple, ZAP envoie `hardwareId: "sensors"` (dernier segment de l'URL) et obtient 201. Rejoué avec `"../../../../etc/passwd"` : 201, la chaîne est stockée et renvoyée telle quelle, sans contenu de fichier (`docs/securite/repro-path-traversal.txt`). | Aucun : aucune entrée de l'API n'atteint le système de fichiers. Seul `App\Security\DevJwks` lit et écrit un fichier, à un chemin fixe (`var/jwt`) ; `hardwareId` est seulement stocké par Doctrine (requête paramétrée). | **Faux positif** : règle `6 OUTOFSCOPE` limitée à `/v1` dans `zap-rules.conf`, la règle reste active ailleurs | Ignoré |
| Z7 | Cross-Origin-Resource-Policy Header Missing or Invalid (90004), nouvelle règle de ZAP 2.17 | Low (Medium) | 12 | Oui, sur toutes les réponses. | Une autre origine pourrait charger nos réponses en mode no-cors (`<img>`, `<script>`). Risque faible pour une API JSON, correctif sans coût. | **Corriger** : `Cross-Origin-Resource-Policy: same-origin`, testé dans `testResponsesCarrySecurityHeaders`. Les appels `fetch` du front, en CORS, ne sont pas concernés. | Corrigé |
| Z6 | User Agent Fuzzer (10104) | Informational (Medium) | 228 | Non lié au User-Agent. | Aucun : le code ne lit jamais `User-Agent`. Les écarts viennent de l'état qui change pendant le scan (premier `DELETE` en 204, suivants en 404 ; listes qui grossissent). | **Accepté** (informatif, sans effet sur le code de sortie) | Accepté |

Le rapport HTML liste toujours Z4 et Z5 : `zap-rules.conf` agit sur le résultat du scan (le code de sortie) et non sur le contenu du rapport généré par ZAP.

### 1.4 Correctifs et preuve avant / après

- `app/src/EventSubscriber/ApiExceptionSubscriber.php` :
  - **Toutes les réponses**, sauf les outils de debug Symfony : ajout de `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'` et `Referrer-Policy: no-referrer` (OWASP REST Security Cheat Sheet), et suppression de `X-Powered-By`.
  - **Toutes les erreurs**, y compris hors `/v1` : réponse en `application/problem+json`.
- `docker/apache/Dockerfile` : `expose_php = Off`, et Apache configuré avec `ServerTokens Prod` et `ServerSignature Off`.
- `app/tests/Controller/ApiControllerTest.php` : trois tests de non-régression :
  - `testResponsesCarrySecurityHeaders`
  - `testErrorsOutsideV1AreProblemDetailsWithoutFrameworkTrace`
  - `testUnauthorizedResponsesCarrySecurityHeaders`

| Preuve | Avant | Après |
|---|---|---|
| PHPUnit | Les 3 nouveaux tests **échouent** sur l'ancien gestionnaire (`null` au lieu de `nosniff` ; `text/html` au lieu de `application/problem+json`). | Suite complète : **82 tests OK** (341 assertions). |
| HTTP (`preuve-avant.txt`, `preuve-apres.txt`) | `X-Powered-By: PHP/8.4.28` ; `/WEB-INF/web.xml` répond en `text/html` avec les classes internes. | En-têtes de sécurité présents, plus de `X-Powered-By` ; `/WEB-INF/web.xml` répond 404 en `application/problem+json`. |
| ZAP | Code de sortie 2 : 3 WARN (Z1, Z2, Z3). | Code de sortie 0 : 0 WARN, 0 FAIL. |

## 2. SCA — dépendances (`composer audit`)

Commande, identique en local et en CI :

```bash
cd app && composer audit --locked
```

**Résultat attendu : échec.** L'audit a été fait hors ligne, en confrontant `app/composer.lock` à la base d'avis FriendsOfPHP (commit `6cbdbbf` du 08/12/2026), l'une des sources de `composer audit`. Il relève **44 avis sur 15 paquets**, tous corrigés dans une version de correctif de la même branche, donc sans rupture de compatibilité :

| Paquet | Installé | Corrigé en | Avis | Exposition dans notre API |
|---|---|---|---|---|
| `symfony/framework-bundle` | 7.4.21 | ≥ 7.4.24 | 4 | Redirections et proxys de confiance : non configurés, exposition faible. |
| `symfony/http-foundation` | 7.4.21 | ≥ 7.4.23 | 5 | Génération d'URL et proxys de confiance : partiellement concernés (en-têtes `Link`). |
| `symfony/http-kernel`, `symfony/routing` | 7.4.21 | ≥ 7.4.24 | 2 + 3 | Fragments et génération d'URL : exposition faible. |
| `symfony/security-core`, `symfony/security-http` | 7.4.21 | ≥ 7.4.24 | 1 + 3 | Stratégie de vote `unanimous` et authentificateur X509 : non utilisés. |
| `symfony/serializer` | 7.4.21 | ≥ 7.4.24 | 5 | **Concerné** : `MapRequestPayload` désérialise toutes nos entrées. |
| `symfony/validator`, `symfony/yaml`, `symfony/filesystem`, `symfony/config` | 7.4.21 / 7.4.17 | ≥ 7.4.23 | 4 | Faible, mais `symfony/filesystem` est utilisé par `DevJwks`. |
| `symfony/doctrine-bridge` | 7.4.21 | ≥ 7.4.24 | 1 | Remember-me : non utilisé. |
| `web-token/jwt-library` | 4.2.7 | ≥ 4.2.10 | 3 | PS256, ECDH-SS et JWE : non utilisés (RS256 seul), mais c'est la bibliothèque qui vérifie nos jetons. |
| `spomky-labs/pki-framework` | 1.6.3 | ≥ 1.6.4 | 12 | Dépendance de `web-token` (certificats X.509) : non utilisée directement. |
| `phpunit/phpunit` (dev) | 13.4.3 | ≥ 13.4.4 | 1 | Poste de développement et CI uniquement. |

**Décision : corriger**, en mettant à jour les dépendances sur leur branche actuelle :

```bash
cd app
composer update "symfony/*" web-token/jwt-library spomky-labs/pki-framework phpunit/phpunit --with-dependencies
composer audit --locked          # doit répondre « No security vulnerability advisories found »
./vendor/bin/phpunit             # 82 tests attendus au vert
```

**Effet de bord constaté en CI :** la mise à jour installe `web-token/jwt-library` 4.3, qui déprécie `JWSVerifier::verifyWithKeySet()`. Comme `phpunit.dist.xml` a `failOnDeprecation="true"`, PHPUnit échouait. `JwtVerifier` utilise donc désormais `verify(...)->isVerified()`, et `composer.json` exige `^4.3`. Résultat : 82 tests verts, sans dépréciation.

**Statut :** à faire avant le push. Cette mise à jour ne peut pas être produite hors ligne, car elle exige l'accès à Packagist. Tant qu'elle n'est pas faite, l'étape SCA du job `security` est **rouge pour cette raison documentée**. `composer audit` interroge aussi la base GitHub Advisories : son décompte peut différer légèrement.

## 3. Secrets — Gitleaks

Commande : `gitleaks git .`, soit tout l'historique (35 commits). En CI : `gitleaks/gitleaks-action@v2` avec `fetch-depth: 0`.

| # | Règle | Emplacement | Reproductible ? | Impact | Décision |
|---|---|---|---|---|---|
| G1 | `generic-api-key` | `app/.env.dev:3`, commit `293ab52` « FEAT: Init symfony » (26/10/2026) | Oui : un vrai `APP_SECRET` Symfony, lisible dans l'historique. Retiré du fichier en S4 (`98d398e`). | Ce secret signe notamment les jetons CSRF et les URL signées. Il n'est **plus utilisé** : les `APP_SECRET` actuels sont générés dans `app/.env.local`, non versionné (vérifié par comparaison sans affichage de la valeur). | **Accepté** comme secret révoqué : empreinte ajoutée à `.gitleaksignore` avec sa justification. Ne jamais réutiliser cette valeur. Réécrire l'historique (`git filter-repo`) n'est pas nécessaire puisqu'elle ne protège plus rien. |

Résultat après traitement : `no leaks found`. Dans le répertoire de travail (hors git), Gitleaks signale aussi `app/.env` (non versionné, ignoré par `.gitignore`) et deux faux positifs dans `vendor/` ; ces fichiers ne sont pas dans le dépôt.

## 4. SAST — Semgrep

Commande du TP : `docker run --rm -v "$PWD":/src semgrep/semgrep semgrep scan --config auto /src`.

> **Limite de l'exécution de référence.** `--config auto` télécharge ses règles sur semgrep.dev, qui n'était pas joignable depuis l'environnement d'analyse. Semgrep 1.188.0 a donc été lancé avec les règles du registre public `semgrep/semgrep-rules` correspondant aux langages du dépôt : PHP (dont Symfony et Doctrine), Dockerfile, YAML (GitHub Actions, docker-compose), Python, Bash et détection générique de secrets, soit 831 fichiers de règles. L'analyse a porté sur une copie aux fins de ligne LF, comme la CI : sur une copie de travail Windows en CRLF, Semgrep analyse mal le Dockerfile et produit un faux `remove-package-lists`. **À refaire avec la commande exacte du TP** et à compléter si de nouveaux résultats apparaissent.

Résultat : **16 résultats**, dont **aucun dans le code PHP de l'API** (`app/src`). Il en reste 4 après traitement, tous justifiés :

| # | Règle | Emplacement | Sévérité | Décision | Statut |
|---|---|---|---|---|---|
| S1 | `github-actions-mutable-action-tag` (×10) | `.github/workflows/ci.yml`, `openapi.yml` | WARNING | **Corriger** : un tag comme `@v4` peut être redirigé par le propriétaire de l'action (attaque de chaîne d'approvisionnement). Toutes les actions sont épinglées sur le SHA de commit de leur tag (`@<sha> # v4`), y compris celles du nouveau job. | Corrigé |
| S2 | `remove-package-cache` | `docker/apache/Dockerfile` | WARNING | **Corriger** : `apt-get clean` ajouté. | Corrigé |
| S3 | `useless-cat` | `preuves/bfla-liste-utilisateurs.sh` | WARNING | **Corriger** : `head -2 fichier`. | Corrigé |
| S4 | `php-version-usage` | `docker/apache/Dockerfile` | ERROR | **Corriger** : le tag flottant `php:8.4-apache` pouvait rester, dans un cache Docker local, sur une version vulnérable aux CVE critiques d'octobre 2026 (« PHP2Shell »). Il est épinglé sur `php:8.4.28-apache` (correctifs du 19/11/2026). La règle ne reconnaît que 8.4.27 comme sûre (données antérieures au 19/11) : le résultat qui subsiste est un **faux positif**. | Corrigé (résidu faux positif) |
| S5 | `dockerfile-source-not-pinned` | `docker/apache/Dockerfile` | INFO | **Accepté** : la version de correctif est épinglée. Le digest `@sha256:` rendrait la construction totalement reproductible, mais figerait aussi les correctifs Debian de l'image. À ajouter si l'équipe le souhaite : `docker image inspect --format '{{index .RepoDigests 0}}' php:8.4.28-apache`. | Accepté |
| S6 | `exec-use` (`proc_open`) | `scripts/generate-dev-jwt.php:19` | ERROR | **Faux positif** : `proc_open` reçoit un **tableau** d'arguments (aucun shell, pas d'injection possible). Ces arguments sont ceux que le développeur tape lui-même, et le script ne sert qu'en développement. | Faux positif |
| S7 | `unquoted-command-substitution-in-command` | `preuves/bola-panier.sh:24` | INFO | **Accepté** : le découpage de `$(seq ...)` est voulu (une répétition par nombre) et la valeur est un entier calculé localement. Script de preuve exécuté contre `localhost` uniquement. | Accepté |

Semgrep n'a pas pu analyser `openapi.yaml` ni `openapi-v2.yaml` (erreur de son analyseur YAML à la ligne 33). Ces fichiers sont validés par Spectral dans le job `test`.

## 5. Job `security` de la CI

Défini dans `.github/workflows/ci.yml`. Chaque étape s'exécute même si la précédente échoue (`if: ${{ !cancelled() }}`), pour obtenir les trois résultats en un seul passage :

1. **SCA** : `composer audit --locked`, dans `app/`.
2. **Secrets** : `gitleaks/gitleaks-action@v2`, sur tout l'historique, avec `.gitleaksignore`.
3. **DAST** :
   - démarrage de l'API avec `API_RATE_LIMIT=100000` ;
   - jeton `app:dev-jwt:print`, puis `scripts/seed-zap.sh` et `scripts/zap-scan.sh` ;
   - publication de `zap-report.html`, `zap-report.json` et `zap-coverage.txt` en artefact `zap-report` (`actions/upload-artifact@v4`).

**Deux pièges corrigés après le premier passage en CI :**

- **Gitleaks en 403 sur une pull request.** L'action lit la liste des commits de la PR via l'API GitHub, alors que le workflow ne donne que `contents: read`. Le job déclare donc aussi `pull-requests: read`.
- **ZAP en code 3 (`Permission denied: zap-report.html`).** Les rapports versionnés appartiennent à l'utilisateur du runner, et le conteneur ZAP ne peut pas les écraser. Le job les supprime avant le scan.
- **ZAP en 401 dès le jeu de données.** `app:dev-jwt:print` s'exécute en root dans le conteneur et crée `var/jwt` (0700) et la clé (0600) en root. Apache, qui tourne en `www-data`, ne peut pas les lire et refuse tous les jetons. Ce phénomène est invisible sous Windows, où les montages Docker ignorent les droits. Un `chown -R www-data:www-data var/jwt` suit maintenant la génération du jeton, dans les jobs `security` et `contract`.

**Statut attendu :**

- **Avant la mise à jour du §2 : rouge**, à cause de l'étape SCA (raison documentée au §2).
- **Après la mise à jour : vert**. Gitleaks ne trouve plus rien, et ZAP sort en 0.

## 6. Limites

- **DAST :**
  - Le scan utilise un seul jeton, qui porte les trois rôles et possède toutes les données. Il ne teste donc ni l'isolation entre propriétaires ni les refus par rôle (BOLA/BFLA). Ceux-ci sont couverts par `tests/Security/AuthenticationAuthorizationTest.php` (S8/S9).
  - La limitation de débit est désactivée pendant le scan.
  - Le scan ne voit que ce que décrit `openapi.yaml` : `/v2` n'est pas déployé et `/health/live` n'est pas au contrat.
- **SCA :**
  - `composer audit` ne couvre que les dépendances PHP. Les images Docker (`php`, `postgres`) et leurs paquets Debian ne sont pas analysés.
  - Piste : Trivy ou Grype.
- **SAST :**
  - Règles du registre public au lieu de `--config auto` (voir §4).
  - Aucune règle ne vérifie la logique d'autorisation propre au domaine.
- **Environnement de production non audité :** la configuration réelle (`APP_ENV=prod`, TLS, port PostgreSQL non publié) reste à vérifier. Voir M6 et M11 dans `threat-model.md`.
