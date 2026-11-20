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

## Preuves de concept (S8)

Cadre légal : cible lancée en local (`docker run --rm -p 127.0.0.1:3001:3000 bkimminich/juice-shop:latest`, même digest qu'au §Cible), aucun test ni scan externe. Méthode : deux comptes jetables créés par le script lui-même (A et B), jamais les comptes listés au tableau « Comptes de test ». Scripts rejouables dans [`../preuves/`](../preuves/README.md). Échelle de criticité identique à `docs/threat-model.md` (impact × probabilité, 1 à 3 chacun).

### Fiche BOLA-01 — panier d'un autre client lisible et modifiable

| Champ | Valeur |
|---|---|
| Endpoint | `GET /rest/basket/:id` et `DELETE /api/BasketItems/:id` |
| Catégorie | **API1 Broken Object Level Authorization** |
| Impact | 3 — contenu du panier (articles, quantités) d'un compte arbitraire, lisible et supprimable |
| Facilité | 3 — un seul en-tête `Authorization` avec son propre jeton valide, aucun autre prérequis ; l'identifiant de panier est un entier séquentiel prévisible |
| Criticité | **9** |

**Étapes de reproduction** (voir [`preuves/bola-panier.sh`](../preuves/bola-panier.sh), rejoué plusieurs fois, 100 % reproductible) :
1. Créer et connecter deux comptes A et B (`POST /api/Users/` puis `POST /rest/user/login`) ; lire l'identifiant de panier (`bid`) de chacun dans son propre jeton.
2. A ajoute un article à son panier (`POST /api/BasketItems/`, `BasketId` = `bid` de A).
3. **Avec le jeton de B**, lire le panier de A : `GET /rest/basket/<bid de A>`.
4. **Avec le jeton de B**, supprimer l'article de A : `DELETE /api/BasketItems/<id de l'article>`.

**Preuve (requête + réponse)**, extraite d'une exécution réelle du script :

```
GET /rest/basket/14  (Authorization: Bearer <jeton de B, bid=15>)
→ HTTP/1.1 200 OK
{"status":"success","data":{"id":14,"UserId":34, …,
  "Products":[{"id":1,"name":"Apple Juice (1000ml)", …,
    "BasketItem":{"BasketId":14,"id":11,"quantity":2, …}}]}}

DELETE /api/BasketItems/11  (Authorization: Bearer <jeton de B>)
→ HTTP/1.1 200 OK
{"status":"success","data":{}}

# Relecture par A : son panier est désormais vide.
GET /rest/basket/14  (Authorization: Bearer <jeton de A>)
→ {"status":"success","data":{"id":14, … ,"Products":[]}}
```

Un essai additionnel d'**ajout** d'article dans le panier de A avec le jeton de B a réussi une fois (`400` « out of stock », donc passé le contrôle d'appartenance) puis a échoué de façon répétée (`401 Invalid BasketId`) sur des essais suivants : ce vecteur en écriture par ajout n'est pas fiable à 100 % et n'est donc **pas** retenu comme preuve, contrairement à la lecture et à la suppression, reproduites systématiquement.

**Correctif recommandé** : sur *chaque* opération de panier (`GET`, `POST`, `DELETE` de `/rest/basket/*` et `/api/BasketItems/*`), vérifier côté serveur que le panier appartient à l'utilisateur authentifié (`basket.UserId === req.user.data.id`, ou comparer le `bid` du jeton à celui demandé) et répondre `403`/`404` sinon — jamais faire confiance à un identifiant fourni par le client. C'est exactement le modèle déjà appliqué dans notre propre API (`GreenhouseService::get()`, voir `docs/design.md` §4).

### Fiche BFLA-01 — liste de tous les comptes accessible sans rôle

| Champ | Valeur |
|---|---|
| Endpoint | `GET /api/Users/` |
| Catégorie | **API5 Broken Function Level Authorization** (et API3, exposition de propriétés : rôle, e-mail, image de profil de tous les comptes) |
| Impact | 3 — expose l'intégralité des comptes (36 lors du test), dont plusieurs `role: admin`, `accounting` et `deluxe`, avec leurs adresses e-mail |
| Facilité | 3 — un simple `GET` sans paramètre, avec le jeton d'un compte client ordinaire tout juste créé |
| Criticité | **9** |

**Étapes de reproduction** (voir [`preuves/bfla-liste-utilisateurs.sh`](../preuves/bfla-liste-utilisateurs.sh)) :
1. Créer un compte client ordinaire et se connecter (rôle attendu : `customer`).
2. Avec son jeton, appeler `GET /api/Users/`.

**Preuve (requête + réponse)**, extraite d'une exécution réelle du script :

```
GET /api/Users/  (Authorization: Bearer <jeton d'un compte "customer" tout juste créé>)
→ HTTP/1.1 200 OK
{"status":"success","data":[
  {"id":1,"role":"admin","email":"admin@juice-sh.op", …},
  {"id":5,"role":"deluxe","email":"ciso@juice-sh.op", …},
  {"id":15,"role":"accounting","email":"accountant@juice-sh.op", …},
  … 36 comptes au total …
]}
```

**Correctif recommandé** : exiger un rôle `admin` (ou un scope dédié) avant de renvoyer la liste complète des comptes ; à défaut, appliquer le principe de minimisation (API3) en ne renvoyant jamais `role` ni `email` à un compte sans privilège. Plus largement, toute route `/api/*` auto-générée doit être explicitement passée en revue et fermée par défaut (*deny by default*), pas seulement protégée par « authentifié = autorisé ».
