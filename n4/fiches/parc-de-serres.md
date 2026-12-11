# Fiche de service — Parc de serres

| Rubrique | Valeur |
|---|---|
| **Nom** | Parc de serres |
| **Couche** | Métier, **source de vérité d'une donnée de référence** |
| **Capacité servie** | C1 — Organiser le parc de serres ([cartographie](../cartographie.md)) |
| **Statut** | Encapsulé dans l'API Symfony `/v1` (entité `Greenhouse`, `GreenhouseService`) ; premier service métier à sortir de Symfony (étape 3 de la [trajectoire](../architecture-logique.md#trajectoire--encapsuler-puis-remplacer)) |
| **Version du contrat** | `/v1`, dépréciée le 17/11/2027 (en-tête `Sunset`) ; successeur `/v2` décrit dans `openapi-v2.yaml` |

## Rôle

- **Ce que fait le service :**
  - attribuer l'identifiant d'une serre ;
  - porter son nom et son propriétaire ;
  - répondre à la question « cette serre existe-t-elle, et appartient-elle à cet utilisateur ? » pour tous les autres services.
- **Ce qu'il ne fait pas :** il ne porte ni les capteurs, ni les mesures, ni les consignes, ni les commandes. Ces données appartiennent à leurs services respectifs et ne font que référencer l'identifiant de la serre.

## Source de vérité

| Donnée de référence | Format | Règle |
|---|---|---|
| `id` | Entier attribué par le service (1 à 999 999 999, borne reprise dans `GreenhouseId` du WSDL) | Unique, jamais réutilisé |
| `name` | Chaîne de 1 à 120 caractères, espaces de début et de fin retirés | Obligatoire |
| `ownerId` | Identifiant de l'exploitant (`sub` du jeton), 190 caractères au plus, indexé | Un seul propriétaire par serre ; il n'est jamais lu dans le corps de la requête, toujours dans le jeton |

Aucun autre service ne stocke de propriétaire. Ils interrogent celui-ci, ou gardent un cache de 5 minutes au plus.

## Propriétaire

- **Métier :** responsable d'exploitation du réseau de serres. Il valide l'affectation des serres aux exploitants et le nettoyage des données de référence.
- **Technique :** développeur back-end référent de l'API Symfony.

## Consommateurs

| Consommateur | Usage |
|---|---|
| Portail exploitant (React) | Liste, création, renommage et suppression de ses serres |
| Observations, Équipements, Consigne d'humidité, Arrosage, Analyse des conditions | Vérification de l'existence et du propriétaire avant toute action |
| Outil de supervision (partenaire, futur) | Liste des serres d'un exploitant, en lecture seule |

## Contrat

Contrat REST [`openapi.yaml`](../../openapi.yaml). Toutes les erreurs sont en `application/problem+json`.

| Opération | Entrée | Sortie | Fautes |
|---|---|---|---|
| `GET /v1/greenhouses` | `page` ≥ 1, `limit` de 1 à 100 (50 par défaut) | Serres du propriétaire du jeton, paginées | 400 (pagination invalide), 401, 403 (rôle autre qu'exploitant), 429 |
| `POST /v1/greenhouses` | `{"name"}` | 201 + serre créée, propriétaire = `sub` du jeton | 400 (nom vide ou de plus de 120 caractères, champ inconnu), 401, 403, 429 |
| `GET /v1/greenhouses/{id}` | `id` | Serre | 401, 403, **404 si la serre n'existe pas ou appartient à un autre exploitant**, 429 |
| `PUT /v1/greenhouses/{id}` | `{"name"}` | Serre renommée | 400, 401, 403, 404, 429 |
| `DELETE /v1/greenhouses/{id}` | `id` | 204 | 401, 403, 404, 429 |

Pour les autres services, l'opération de contrôle est `GreenhouseService::get(id, ownerId)` : elle renvoie la serre, ou lève « introuvable ».

## Niveau de service

| Indicateur | Engagement |
|---|---|
| Disponibilité | **99,9 % par mois, 24 h/24**, soit 43 min d'indisponibilité au plus : c'est le service dont tous dépendent (voir l'[analyse de dépendances](../architecture-logique.md#analyse-de-dépendances)) |
| Temps de réponse | Contrôle d'existence et de propriétaire en p95 < 50 ms ; `GET /v1/greenhouses` en p95 < 200 ms |
| Débit supporté | 200 contrôles par seconde (appels des autres services) ; 60 requêtes par minute et par jeton pour les clients |
| Fraîcheur des caches consommateurs | 5 minutes au plus : un transfert de propriétaire est donc effectif en 5 minutes au plus |
| Sauvegarde | Sauvegarde quotidienne de PostgreSQL : perte de données acceptée de 24 h au plus, restauration en 4 h au plus |
| Support | Incident bloquant pris en charge en moins d'1 h ouvrée |

## Sécurité

- **Authentification :** jeton JWT RS256 avec `iss` et `aud` vérifiés ; rôle `ROLE_EXPLOITANT` exigé.
- **Contrôle d'accès par objet (BOLA) :** une serre d'un autre propriétaire répond 404 et non 403, pour ne pas révéler qu'elle existe. Ce comportement est couvert par `testReadingAnotherOwnersGreenhouseIsNotFound` et les tests voisins.
- **Refus tracés :** chaque refus (401, 403, 429) est écrit dans le Journal de sécurité (`api_security_refusal`), avec l'utilisateur sous forme hachée.

## Dépendances

| Dépendance | Usage | Si elle est indisponible |
|---|---|---|
| Identité et jetons | Vérifier le jeton et en extraire le `sub` | Toutes les requêtes répondent 401 |
| API Symfony et PostgreSQL | Stockage | Service arrêté, ainsi que tous les services qui en dépendent |

## Erreurs, rejeu et reprise

- **`POST` n'est pas idempotent :** le rejouer crée une seconde serre. La version `/v2` ajoutera un en-tête `Idempotency-Key`.
- **`DELETE` supprime en cascade** les capteurs, actionneurs, mesures, consignes, commandes, clés d'API et abonnements webhook de la serre. Une suppression par erreur n'est donc récupérable que depuis la sauvegarde. La cible est un archivage logique (`archivedAt`) : la serre archivée devient invisible, mais ses données restent récupérables pendant 30 jours.

## Versioning et cycle de vie

- **Dépréciation de `/v1` :** chaque réponse annonce `Deprecation: @1794873600`, `Sunset` au 17/11/2027 et un `Link` vers `/v2` ([ADR 0001](../../docs/adr/0001-versioning.md)).
- **Contrôle des ruptures :** toute rupture entre `/v1` et `/v2` est détectée par `oasdiff` dans la CI ([docs/oasdiff-v1-v2.md](../../docs/oasdiff-v1-v2.md)).

## Supervision

- **Indicateurs suivis :** disponibilité, p95 du contrôle d'existence et de propriétaire, nombre de 404 « autre propriétaire » par jeton (signe d'une tentative d'énumération), nombre de suppressions par jour.
- **Alertes :**
  - plus de 20 réponses 404 sur des serres d'autres propriétaires, pour un même jeton en 10 minutes ;
  - plus de 3 suppressions de serres par le même exploitant en 1 heure.
