# Rapport d'audit — Juice Shop

## Périmètre et méthode

### Cible

| Champ | Valeur |
|---|---|
| Cible | OWASP Juice Shop |
| Version applicative | `20.4.0-SNAPSHOT` (réponse de `/rest/admin/application-version`) |
| Tag exact | `latest` (tag utilisé pour le lancement) |
| Digest de l'image | `bkimminich/juice-shop@sha256:adaf6a6ca50f772dff7d2fe56972c659e81a61e0dbbe607c2b39fefd436e6153` |
| Commande réellement utilisée | `docker run --rm -p 127.0.0.1:3001:3000 bkimminich/juice-shop:latest` |
| Port local | `3001`, lié à `127.0.0.1` |
| Périmètre réseau | `localhost` uniquement; aucun test ni scan externe |
| Méthode | Boîte noire uniquement. Documentation exposée, trafic navigateur et requêtes HTTP locales; aucune lecture du code source de la cible. |

Le conteneur a démarré et annoncé `Server listening on port 3000`; la version a été relevée par HTTP local. Les avertissements du démarrage indiquent que des défis facultatifs Web3 et chatbot nécessitent des services/clefs externes non configurés. Ils ne sont pas inclus dans le périmètre d'audit.

## Comptes de test

Deux comptes ordinaires ont été créés et connectés par `POST /rest/user/login`. Les mots de passe temporaires ont été utilisés uniquement pendant la vérification et ne sont pas enregistrés dans ce rapport.

| Compte | E-mail | ID utilisateur | `bid` | Création | Connexion POST login | GET basket avec son jeton |
|---|---|---:|---:|---:|---:|---:|
| A | audit.a2@local.test | 34 | 14 | ✓ | ✓ 200 | ✓ 200 |
| B | audit.b2@local.test | 35 | 15 | ✓ | ✓ 200 | ✓ 200 |

## Inventaire des endpoints

La cible a répondu sur `localhost`; les routes ci-dessous ont été relevées dans la documentation exposée ou vérifiées par des requêtes HTTP locales non destructives. La documentation Swagger `/api-docs/` décrit aussi l'API B2B. L'inventaire reste à compléter avec le trafic de navigation. Les risques de la dernière colonne sont des hypothèses à vérifier dans les séances suivantes.

| Méthode | Chemin | Authentification | Rôle requis | Paramètres sensibles | Risques Top 10 plausibles |
|---|---|---|---|---|---|
| GET | `/rest/admin/application-version` | Aucune (200 sans jeton) | Aucun | — | API8 mauvaise configuration / exposition d'information |
| POST | `/rest/user/login` | Identifiants dans le corps | Aucun | e-mail, mot de passe | API2 authentification |
| POST | `/api/Users/` | Aucune observée | Aucun | e-mail, mot de passe, question/réponse de sécurité | API2 authentification; API3 propriétés d'objet |
| GET | `/rest/user/whoami` | Aucune (200 sans jeton) | Aucun | — | API2 authentification |
| GET | `/rest/basket/{bid}` | Bearer JWT (compte A) | Utilisateur connecté | `bid` dans le chemin | API1 autorisation objet |
| GET | `/rest/products/search?q=juice` | Aucune (200 sans jeton) | Aucun | chaîne de recherche `q` | API4 consommation de ressources; hors Top 10 pour injection à vérifier |
| GET | `/api/Products` | Aucune (200 sans jeton) | Aucun | pagination/filtre à confirmer | API4 consommation de ressources; API3 propriétés |
| GET | `/api/Users` | Bearer JWT (401 sans jeton) | Utilisateur connecté | données utilisateur; pagination à confirmer | API1 autorisation objet; API3 exposition de propriétés |
| GET | `/api/Users/{id}` | Bearer JWT (401 sans jeton) | Utilisateur connecté | identifiant utilisateur dans le chemin | API1 autorisation objet |
| GET | `/api/Challenges` | Aucune (200 sans jeton) | Aucun | état/progression à confirmer | API1 autorisation objet; API3 propriétés |
| GET | `/api/Feedbacks` | Aucune (200 sans jeton) | Aucun | données de feedback | API1 autorisation objet |
| GET | `/api/SecurityQuestions` | Aucune (200 sans jeton) | Aucun | — | API2 authentification (questions liées à la récupération) |
| GET | `/api/Cards` | Bearer JWT (compte A) | Utilisateur connecté | données de paiement | API1 autorisation objet; API3 exposition de propriétés |
| GET | `/api/Complaints` | Bearer JWT (401 sans jeton) | Utilisateur connecté | données de réclamation | API1 autorisation objet |
| GET | `/api/Quantitys` | Aucune (200 sans jeton) | Aucun | — | API8 mauvaise configuration |
| GET | `/api/Deliverys` | Aucune (200 sans jeton) | Aucun | — | API8 mauvaise configuration |
| GET | `/api/PrivacyRequests` | Bearer JWT (401 sans jeton) | Utilisateur connecté (à confirmer) | données personnelles | API1 autorisation objet; API9 gestion d'inventaire |
| GET | `/api-docs/` | Aucune (200 sans jeton) | Aucun | documentation OpenAPI B2B exposée | API9 gestion d'inventaire; API8 mauvaise configuration |
| POST | `/b2b/v2/orders` | Bearer JWT (exigé par la documentation; requête non exécutée) | Client B2B enregistré (à confirmer) | `cid`, `productId`, `quantity`, `customerReference`; `orderLinesData` accepte une chaîne JSON | API3 propriétés d'objet; API4 consommation de ressources; API9 gestion d'inventaire |

## Limites

Les chemins ci-dessus ont été interrogés uniquement sur `localhost`; les méthodes et rôles non exercés sont indiqués comme hypothèses. La page `/api-docs` présente le contrat B2B mais ne couvre pas l'ensemble de l'API. Compléter l'inventaire avec le trafic de navigation et les autres chemins visibles dans les documents exposés. Ne pas déduire qu'un endpoint est absent parce qu'il n'apparaît pas dans une documentation incomplète. Les réponses HTTP 500 obtenues sur certains chemins devinés ne sont pas comptées comme endpoints confirmés.
