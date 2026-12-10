# Conception de l'API – Serre connectée

Ce document décrit le modèle de ressources et la table des endpoints de l'API. Il précède le contrat [`openapi.yaml`](../openapi.yaml), qui en est la formalisation.

Conventions : préfixe de version `/v1`, JSON, dates ISO 8601 en UTC, erreurs au format `application/problem+json` (RFC 9457), listes paginées par `page` / `limit` (100 maximum).

## 1. Modèle de ressources

### Ressources retenues (6)

| Ressource | Rôle métier | Pluriel dans l'URI |
|---|---|---|
| Serre | Lieu de culture, point d'entrée de tout le reste | `greenhouses` |
| Capteur | Température de l'air, humidité de l'air ou du sol (20 par serre au maximum) | `sensors` |
| Actionneur | Vanne d'arrosage de la serre | `actuators` |
| Mesure | Valeur horodatée émise par un capteur (toutes les 30 s) | `measurements` |
| Consigne | Humidité de sol cible de la serre | `humidity-setpoint` (singleton) |
| Commande d'arrosage | Ordre d'arrosage envoyé à l'actionneur | `irrigation-commands` |

L'historique agrégé n'est pas une ressource stockée : c'est une **vue calculée** sur les mesures (`measurements/history`).

### Diagramme

```mermaid
classDiagram
    Serre "1" --> "*" Capteur : contient
    Serre "1" --> "*" Actionneur : contient
    Serre "1" --> "*" Consigne : définit
    Capteur "1" --> "*" Mesure : émet
    Serre "1" --> "*" Mesure : regroupe
    Actionneur "1" --> "*" CommandeArrosage : reçoit

    class Serre {
        id
        name
    }
    class Capteur {
        id
        type
        hardwareId
    }
    class Actionneur {
        id
        hardwareId
    }
    class Mesure {
        sensorId
        value
        measuredAt
    }
    class Consigne {
        value
        createdAt
    }
    class CommandeArrosage {
        id
        status
        durationSeconds
        requestedAt
    }
```

### Sous-ressource ou filtre ?

| Relation | Choix | Raison |
|---|---|---|
| Serre → Capteur | Sous-ressource `/greenhouses/{id}/sensors` | Appartenance forte : un capteur n'existe pas sans serre (suppression en cascade) et le quota de 20 est vérifié par serre. |
| Serre → Actionneur | Sous-ressource `/greenhouses/{id}/actuators` | Même raison : un actionneur est rattaché à une seule serre. |
| Serre → Mesure | Sous-ressource `/greenhouses/{id}/measurements` | Toutes les requêtes portent sur une serre (dernières mesures, historique, lot) et l'index est `(serre, date)`. |
| Capteur → Mesure | Filtre : `history?type=` | Personne ne consulte les mesures d'un capteur isolé. L'écran veut des agrégats par type de capteur, pas la série brute. |
| Serre → Consigne | Sous-ressource singleton `/greenhouses/{id}/humidity-setpoint` | Une seule consigne est active à la fois. Les anciennes sont conservées mais non exposées. |
| Actionneur → Commande | Sous-ressource de la **serre** `/greenhouses/{id}/irrigation-commands`, filtre `?status=` | L'utilisateur agit sur la serre, l'actionneur est implicite (un par serre). L'actionneur récupère ses ordres avec `?status=pending`. |

## 2. Table des endpoints

Rôles : **maraîcher** (propriétaire de la serre, via l'application web), **passerelle** (le boîtier qui relaie les capteurs d'une serre), **actionneur** (la vanne d'arrosage).
`*` = opération idempotente. Toutes les lignes ont aussi `401` (jeton absent ou invalide) ; `403` si la serre n'est pas celle du demandeur.

| Méthode | URI | Rôle autorisé | Corps de requête | Succès | Erreurs |
|---|---|---|---|---|---|
| GET* | `/greenhouses` | maraîcher | – | 200 | 400 |
| POST | `/greenhouses` | maraîcher | `name` | 201 + `Location` | 400, 422 |
| GET* | `/greenhouses/{id}` | maraîcher | – | 200 | 404 |
| GET* | `/greenhouses/{id}/sensors` | maraîcher | – | 200 | 400, 404 |
| POST | `/greenhouses/{id}/sensors` | maraîcher | `type`, `hardwareId` | 201 + `Location` | 400, 404, **409** (identifiant déjà pris ou 20 capteurs atteints), 422 |
| GET* | `/greenhouses/{id}/actuators` | maraîcher | – | 200 | 400, 404 |
| POST | `/greenhouses/{id}/actuators` | maraîcher | `hardwareId` | 201 + `Location` | 400, 404, **409** (identifiant déjà pris), 422 |
| **GET\*** | **`/greenhouses/{id}/measurements/latest`** | maraîcher | – | 200 | 404 |
| **GET\*** | **`/greenhouses/{id}/measurements/history`** | maraîcher | query : `granularity`, `from`, `to`, `type?`, `page`, `limit` | 200 | 400, 404, **422** (`from` ≥ `to`, `limit` > 100) |
| **POST** | **`/greenhouses/{id}/measurements`** (IoT) | passerelle | `measurements[]` (`sensorId`, `value`, `measuredAt`) | 201 | 400, 404, **413** (plus de 5 000 mesures), **422** (capteur inconnu ou d'une autre serre, valeur invalide) |
| GET* | `/greenhouses/{id}/humidity-setpoint` | maraîcher, actionneur | – | 200 | 404 |
| PUT* | `/greenhouses/{id}/humidity-setpoint` | maraîcher | `value` (0 à 100) | 200 | 400, 404, **422** (hors de 0–100) |
| POST | `/greenhouses/{id}/irrigation-commands` | maraîcher | `durationSeconds` (1 à 3600) | 201 + `Location` | 400, 404, **409** (pas d'actionneur), 422 |
| GET* | `/greenhouses/{id}/irrigation-commands` | maraîcher, actionneur | query : `status?`, `page`, `limit` | 200 | 400, 404 |
| GET* | `/greenhouses/{id}/irrigation-commands/{cid}` | maraîcher, actionneur | – | 200 | 404 |
| PATCH* | `/greenhouses/{id}/irrigation-commands/{cid}` (IoT) | actionneur | `status` (`running`, `done`, `failed`) | 200 | 400, 404, **409** (transition interdite), 422 |

Les trois lignes en gras sont celles qui portent le cœur du sujet :

- **Volet IoT** : l'ingestion par lots (`POST …/measurements`) pour les capteurs, et le couple `GET …/irrigation-commands?status=pending` + `PATCH …/irrigation-commands/{cid}` pour l'actionneur (il récupère ses ordres, puis rend compte).
- **Contrainte propre (ingestion en volume et agrégats)** : `POST …/measurements` est atomique et plafonné à 5 000 mesures ; `GET …/measurements/history` ne renvoie jamais de mesures brutes, uniquement des agrégats (moyenne, min, max, nombre) par heure ou par jour, paginés avec `limit` ≤ 100.

### Choix de conception

- **Pas de verbe dans les URI.** « Déclencher un arrosage » devient la création d'une ressource `irrigation-commands`. « Définir la consigne » devient un `PUT` sur la ressource `humidity-setpoint`.
- **Statuts précis.** `201` + `Location` pour toute création, `200` pour les lectures et les mises à jour qui renvoient la ressource, `413` pour un lot trop gros, `422` pour un corps bien formé mais invalide, `409` pour un conflit d'état.
- **Idempotence.** `PUT` et `PATCH` (même statut redemandé : sans effet) sont idempotents. `POST` ne l'est pas en général, **sauf l'ingestion des mesures** : depuis la S12, l'unicité `(capteur, measuredAt)` fait ignorer toute mesure déjà connue (compteur `duplicates`), si bien qu'une passerelle qui rejoue un lot après un timeout ne crée aucun doublon. C'est l'option « contrainte d'unicité » qui avait été identifiée en S4 ; aucun en-tête `Idempotency-Key` n'est nécessaire pour ce cas.
- **Pagination.** Toutes les listes sont paginées (`page`, `limit` ≤ 100, réponse `{items, page, limit, total}`), sauf `measurements/latest` qui est bornée par construction (20 capteurs par serre au maximum).
- **Niveau de Richardson : 2.** Ressources distinctes, verbes HTTP et codes de statut utilisés à bon escient. Le niveau 3 (hypermédia) n'est pas visé.

## 3. Revue croisée

À réaliser avec le groupe désigné par le formateur. Grille à appliquer à leur `docs/design.md`, remarques à ouvrir en issue sur leur dépôt :

- des verbes dans les URI ?
- des statuts de succès imprécis ?
- une user story sans endpoint ?
- une opération non idempotente qui devrait l'être (ou l'inverse) ?
- une liste sans pagination prévue ?
- niveau de Richardson de leur API, et ce qui l'empêche d'atteindre le niveau 2 ?

Remarques reçues sur notre design et suite donnée : *à compléter après l'échange.*

## 4. Autorisation : rôles et contrôle d'accès (S8)

Les trois rôles métier de la table des endpoints (§2) sont portés par le jeton JWT (revendication `roles`) :

| Rôle métier | Rôle dans le jeton | Qui | Actions permises |
|---|---|---|---|
| maraîcher | `ROLE_EXPLOITANT` | l'application web du propriétaire d'une serre | CRUD des serres, capteurs, actionneurs ; consigne ; déclencher et consulter l'arrosage |
| passerelle | `ROLE_PASSERELLE` | le boîtier IoT qui relaie les capteurs d'une serre | `POST` des mesures (ingestion), uniquement. Elle s'authentifie par un jeton JWT ou, depuis la S12, par la **clé d'API de son device** (`X-Api-Key`), qui la borne à une seule serre |
| actionneur | `ROLE_ACTIONNEUR` + `device_id` | une vanne d'arrosage enregistrée | lire ses commandes (`GET`, dont `status=pending`), rendre compte une seule fois d'une transition d'état (`PATCH`) |

Un jeton peut porter plusieurs rôles (un même maraîcher peut aussi exploiter la passerelle de test, par exemple), mais chaque opération n'en exige qu'un sous-ensemble précis — voir la colonne « Rôle autorisé » du §2 et `ApiController` (le docblock de tête de la classe reprend cette matrice).

### Deux contrôles indépendants

- **Niveau fonction (BFLA, API5)** : avant toute autre chose, chaque route vérifie que l'identité porte l'un des rôles exigés. Une identité authentifiée mais du mauvais rôle (ex. la passerelle qui tente de lister les serres) reçoit **403**, que la ressource visée existe ou non.
- **Niveau objet (BOLA, API1)** : chaque serre appartient à un maraîcher (`ownerId`, la revendication `sub` de son jeton). Toute route qui reçoit un `{greenhouseId}` — directement ou via une sous-ressource — vérifie cette appartenance et répond **404** sur la serre d'un autre, pour ne pas révéler qu'elle existe. Les listes (`GET /greenhouses`) sont filtrées par propriétaire : un maraîcher ne voit jamais les serres d'un autre, quel que soit le filtre envoyé.

Les jetons d'actionneur portent le `sub` du maraîcher et un `device_id` signé correspondant à une ligne `Actuator` active. Le serveur vérifie cette identité pour la consigne et les commandes; les commandes visibles/modifiables sont limitées à cet actionneur. Une transition de statut déjà appliquée est refusée (`409`), ce qui empêche le rejeu de la même mise à jour. L'exploitant peut révoquer un actionneur; pour le renouveler, il enregistre un nouvel actionneur puis le fournisseur d'identité émet un jeton avec son nouvel identifiant. Les passerelles gardent les opérations d'ingestion limitées à leur rôle et au propriétaire de la serre ; une passerelle authentifiée par clé d'API l'est en plus à la serre de sa clé (voir l'[ADR 0003](./adr/0003-cles-api-et-webhooks.md)).

### Vérification du jeton

JWT signé RS256, vérifié avec `web-token/jwt-library` (`App\Security\JwtVerifier`) : signature contre une JWKS, puis `exp`, `iss` et `aud`. L'algorithme est imposé côté serveur (jamais lu dans le jeton, `none` n'est jamais accepté). Toute exception de vérification devient un `401` ; un rôle absent devient un `403` ; un objet d'un autre devient un `404`. Les trois cas sont couverts par `app/tests/Security/AuthenticationAuthorizationTest.php`.

## Pour aller plus loin : hypermédia

Dans la représentation d'une commande d'arrosage `pending`, on renverrait par exemple :

```json
{
  "id": 42,
  "status": "pending",
  "_links": {
    "self": { "href": "/v1/greenhouses/1/irrigation-commands/42" },
    "greenhouse": { "href": "/v1/greenhouses/1" },
    "history": { "href": "/v1/greenhouses/1/irrigation-commands?status=done" }
  }
}
```

Les liens disponibles dépendent de l'état : une commande `done` ne propose plus de lien de mise à jour de statut.
