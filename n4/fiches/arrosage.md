# Fiche de service — Arrosage

| Rubrique | Valeur |
|---|---|
| **Nom** | Arrosage (`ArrosageService`) |
| **Couche** | Métier |
| **Capacité servie** | C6 — Piloter un arrosage manuel ([cartographie](../cartographie.md)) |
| **Statut** | Prototype exposé en S14 (`n4/server.py`, stockage en mémoire) ; cible : branché sur la base de l'API Symfony (étape 4 de la [trajectoire](../architecture-logique.md#trajectoire--encapsuler-puis-remplacer)) |
| **Version du contrat** | 1.0, namespace `urn:serre-connectee:arrosage` |

## Rôle

- **Ce que fait le service :**
  - enregistrer une demande d'arrosage d'une durée donnée pour une serre ;
  - désigner l'actionneur qui l'exécutera ;
  - suivre l'état de la commande jusqu'au retour terrain.
- **Ce qu'il ne fait pas :**
  - ouvrir la vanne, ce qui est le rôle de l'actionneur ;
  - décider d'arroser automatiquement selon la consigne d'humidité, qui reste hors périmètre ;
  - stocker l'identité des serres (rôle de Parc de serres) ou des actionneurs (rôle d'Équipements).

## Source de vérité

Le service est la référence pour les **commandes d'arrosage** : identifiant, serre, durée, actionneur destinataire, `requestId` client, état et dates. Aucune autre application ne crée ni ne modifie une commande.

## Propriétaire

- **Métier :** responsable d'exploitation du réseau de serres. Il décide des règles d'arrosage, par exemple la durée maximale de 3 600 s.
- **Technique :** développeur back-end référent de l'API Symfony. Il maintient le contrat, le code et l'astreinte.

## Consommateurs

| Consommateur | Usage |
|---|---|
| Portail exploitant (React) | Demande d'arrosage et suivi |
| Actionneurs d'arrosage | Lecture des commandes `pending`, retour `running`, `done` ou `failed` |
| Outil de supervision (partenaire, futur) | Suivi de l'état des commandes, en lecture seule |

## Contrat

- **WSDL :** [`n4/service.wsdl`](../service.wsdl), WSDL 1.1, style document/literal, SOAP 1.1 sur HTTP.
- **Adresse :** `http://localhost:8000/ws/arrosage` (port `ArrosagePort`, binding `ArrosageDocumentLiteralBinding`). Le WSDL est servi sur `?wsdl`.

| Opération | Entrée | Sortie | Fautes |
|---|---|---|---|
| `DemanderArrosage`, `soapAction="urn:serre-connectee:arrosage/DemanderArrosage"` | `serreId` : entier de 1 à 999 999 999 ; `dureeSecondes` : entier de 1 à 3 600 ; `requestId` : UUID | `commandeId` (chaîne), `actionneurId` (chaîne), `etat` = `pending` (seule valeur de l'énumération `IrrigationStatus` en 1.0), `creeLe` (`xs:dateTime`) | `soap:Client` + `DemanderArrosageFault` (voir ci-dessous) |

Toutes les fautes sont des enveloppes SOAP 1.1 renvoyées avec HTTP 500. Elles portent `faultcode=soap:Client` et, dans `detail`, l'élément `DemanderArrosageFault` composé de `code` et `message`.

| Code de faute (v1.0, implémenté) | Cause |
|---|---|
| `EntreeInvalide` | Enveloppe non SOAP 1.1, DTD ou entité XML, champ inattendu, taille ou `Content-Length` invalide |
| `OperationInconnue` | Élément du corps autre que `DemanderArrosage` |
| `SerreInvalide` | `serreId` non entier positif |
| `DureeInvalide` | `dureeSecondes` non entier ou hors de 1 à 3 600 |
| `RequestIdInvalide` | `requestId` qui n'est pas un UUID |
| `ConflitDemande` | `requestId` déjà utilisé avec un `serreId` ou une `dureeSecondes` différents |

**Prévu en 1.1, avec la même structure de faute et donc sans rupture de contrat :**
- `AccesRefuse` : jeton absent ou rôle insuffisant ;
- `SerreIntrouvable` : serre inexistante ou d'un autre propriétaire ;
- `ActionneurIndisponible` : aucun actionneur actif et non révoqué ;
- `ServiceIndisponible` : dépendance hors service, renvoyée en `soap:Server`.

Les opérations `ConsulterArrosage` et `SignalerExecution` de la cartographie s'ajouteront en 1.1, avec l'ajout de `running`, `done` et `failed` à l'énumération `IrrigationStatus`.

## Niveau de service

| Indicateur | Engagement |
|---|---|
| Disponibilité | 99,5 % par mois, de 5 h à 23 h (heure de Paris), soit 2 h 48 d'indisponibilité au plus sur cette plage |
| Temps de réponse `DemanderArrosage` | p95 < 500 ms, p99 < 1 s, dépendances comprises |
| Délai entre `pending` et `running` | ≤ 60 s quand l'actionneur est en ligne (il interroge le service toutes les 30 s) |
| Débit supporté | 10 demandes par seconde au total ; 60 requêtes par minute et par jeton (quota de la gateway) |
| Fenêtre d'idempotence | Un `requestId` est mémorisé pendant 24 h |
| Support | Incident bloquant pris en charge en moins de 2 h ouvrées |

## Sécurité

- **Prototype 1.0 : aucune authentification.** Le serveur écoute en local et sans données réelles.
- **Cible :**
  - jeton JWT RS256 vérifié par la gateway (service Identité et jetons) ;
  - rôle `ROLE_EXPLOITANT` pour `DemanderArrosage`, `ROLE_ACTIONNEUR` pour `SignalerExecution` ;
  - contrôle du propriétaire auprès de Parc de serres à chaque appel, une serre d'un autre propriétaire répondant `SerreIntrouvable`.
- **Entrées :**
  - XML sans DTD ni entités (protection contre les attaques XXE et « billion laughs ») ;
  - taille de requête bornée ;
  - champs hors contrat refusés.

## Dépendances

| Dépendance | Usage | Si elle est indisponible |
|---|---|---|
| Parc de serres | Existence de la serre et propriétaire | Demande refusée (`ServiceIndisponible`) : aucun arrosage n'est lancé sans propriétaire vérifié |
| Équipements | Actionneur actif de la serre | Demande refusée (`ActionneurIndisponible`) |
| Notification | Publication de `irrigation.command.created` et `irrigation.command.status_changed` | La commande est créée quand même ; l'événement attend en boîte d'envoi (6 tentatives) |
| API Symfony et PostgreSQL | Stockage des commandes (cible) | Service arrêté |

## Erreurs, rejeu et reprise

- **Idempotence par `requestId` :**
  - même `requestId` et mêmes paramètres : la commande existante est renvoyée, sans nouvel arrosage ;
  - paramètres différents : faute `ConflitDemande`.
- **Réponse perdue ou délai dépassé côté client :** le client rejoue avec le **même** `requestId`. Il ne doit jamais en générer un nouveau, sous peine d'arroser deux fois.
- **`pending` n'est pas une confirmation d'arrosage.** Seuls `running`, `done` et `failed`, signalés par l'actionneur, reflètent le terrain.

## Versioning et cycle de vie

- **Évolutions compatibles (1.x) :** nouvelles opérations, nouveaux codes de faute dans `DemanderArrosageFault`, nouvelles valeurs d'énumération en sortie.
- **Rupture (2.0) :** nouveau namespace `urn:serre-connectee:arrosage:v2`, avec 6 mois de coexistence avec la 1.x.
- **Revue du contrat :** tout changement du WSDL passe en revue par le propriétaire technique et un représentant des consommateurs (portail, actionneurs) avant fusion.

## Supervision

- **Indicateurs suivis :** taux de fautes par code, p95 de `DemanderArrosage`, nombre de commandes `pending` depuis plus de 5 minutes, nombre de `failed` par serre et par jour.
- **Alertes :**
  - plus de 5 commandes bloquées en `pending` depuis plus de 5 minutes, sur une même serre ;
  - taux de fautes `soap:Server` supérieur à 1 % sur 15 minutes.
