# Architecture logique — réseau de serres connectées

*Suite de la [cartographie](cartographie.md) (S13) et du prototype SOAP [`service.wsdl`](service.wsdl) (S14). Les six services de la cartographie figurent tous ci-dessous ; trois services utilitaires s'y ajoutent, car ils existent déjà dans l'API Symfony (jetons et clés d'API, webhooks, journal de sécurité).*

## Diagramme

```mermaid
flowchart TB
    subgraph C["Consommateurs : canaux et partenaires qui appellent"]
        direction LR
        PORTAIL["Portail exploitant<br/>React (canal web)"]
        PASS["Passerelles IoT<br/>(capteurs)"]
        ACT["Actionneurs d'arrosage"]
        SUPERV["Outil de supervision<br/>(partenaire, futur)"]
        AGRO["Outil agronomique<br/>(partenaire, futur)"]
    end

    GW["API gateway<br/>auth, quotas, routage REST et SOAP"]

    subgraph P["Couche processus / tâche"]
        ANALYSE["Analyse des conditions<br/>(tâche)"]
    end

    subgraph M["Couche métier"]
        OBS["Observations<br/>mesures validées"]
        ARRO["Arrosage<br/>SOAP DemanderArrosage"]
        CONS["Consigne d'humidité<br/>cible et version"]
        EQUIP["Équipements<br/>capteurs, actionneurs, révocation"]
        PARC["Parc de serres<br/>source de vérité : serre et propriétaire"]
    end

    subgraph U["Couche utilitaire"]
        IDENT["Identité et jetons<br/>JWT RS256, clés d'API devices"]
        AUDIT["Journal de sécurité"]
        NOTIF["Notification<br/>webhooks signés"]
    end

    subgraph L["Applications existantes encapsulées"]
        SYM[("API Symfony /v1")]
        PG[("PostgreSQL 16")]
    end

    ABO["Abonnés webhook<br/>(partenaires notifiés)"]

    PORTAIL -->|"HTTPS + JWT"| GW
    SUPERV -->|"HTTPS + JWT"| GW
    AGRO -->|"HTTPS + JWT"| GW
    PASS -->|"HTTPS + X-Api-Key"| GW
    ACT -->|"HTTPS + JWT actionneur"| GW

    GW -->|"vérifie jeton / clé"| IDENT
    GW -->|"trace les refus"| AUDIT
    GW --> ANALYSE
    GW -->|"route vers le service métier"| M

    ANALYSE --> OBS
    OBS --> EQUIP
    ARRO --> EQUIP
    OBS --> PARC
    ARRO --> PARC
    CONS --> PARC
    EQUIP --> PARC
    ANALYSE --> PARC
    OBS -->|"humidity.below_setpoint"| NOTIF
    ARRO -->|"irrigation.command.*"| NOTIF
    NOTIF -->|"POST signé HMAC"| ABO

    P -.->|encapsule| SYM
    M -.->|encapsule| SYM
    U -.->|encapsule| SYM
    SYM -.-> PG
```

**Choix d'une API gateway plutôt qu'un ESB :** il n'y a qu'une application existante (l'API Symfony) et des échanges point à point en HTTP. Une gateway suffit à centraliser l'authentification, les quotas (aujourd'hui 60 requêtes par minute et par jeton dans Symfony) et la publication du endpoint SOAP. Un ESB ajouterait de la transformation et de l'orchestration dont aucun flux n'a besoin.

Lecture des couches :

| Couche | Services | Rôle |
|---|---|---|
| Processus / tâche | Analyse des conditions | Calcule les dernières valeurs et les agrégats horaires ou journaliers à partir d'Observations, sans stocker de vérité propre. Aucun service de processus n'est nécessaire : le seul enchaînement multi-services (l'arrosage) reste court et synchrone. |
| Métier | Parc de serres, Équipements, Observations, Consigne d'humidité, Arrosage | Chacun est source de vérité d'une seule donnée (voir la cartographie, §3). |
| Utilitaire | Identité et jetons, Notification, Journal de sécurité | Fonctions transverses sans règle métier : vérifier un jeton, livrer un événement, tracer un refus. |
| Existant encapsulé | API Symfony `/v1` et PostgreSQL | Tous les services s'appuient aujourd'hui sur ses routes et sa base (flèches pointillées). |

## Flux principal 1 — Remontée des mesures d'une serre

Ce flux tourne en continu : jusqu'à 20 capteurs par serre, une mesure toutes les 30 secondes, soit au plus 40 mesures par minute et par serre.

1. **La passerelle IoT appelle la gateway** avec `POST /v1/greenhouses/{serreId}/measurements`, l'en-tête `X-Api-Key` et un lot de 1 à 5 000 mesures (`sensorId`, `value`, `measuredAt`).
2. **La gateway demande à Identité et jetons** de vérifier la clé d'API : clé hachée, non révoquée, rattachée à cette serre. Si la clé est refusée, la gateway répond 401 et l'événement est tracé dans le Journal de sécurité.
3. **La gateway transmet le lot à Observations.**
4. **Observations interroge Parc de serres** pour confirmer que la serre existe, puis **Équipements** pour vérifier que chaque `sensorId` appartient bien à cette serre.
5. **Observations enregistre les mesures validées** dans l'API Symfony. Un même capteur et un même horodatage ne sont pris qu'une fois (`ON CONFLICT DO NOTHING`), ce qui rend le rejeu sans risque après une coupure réseau.
6. **Observations répond 201** avec `accepted` (mesures enregistrées), `duplicates` (mesures déjà connues, ignorées) et `receivedAt` (horodatage serveur).
7. **Si une humidité passe sous la consigne**, Observations publie l'événement `humidity.below_setpoint`. Notification le livre aux abonnés webhook : POST signé HMAC, 6 tentatives au plus, premier délai de 10 s, une alerte au plus par 15 minutes.
8. **Le portail consulte ensuite Analyse des conditions** (`GET .../measurements/latest` ou `.../history?granularity=hour`). Analyse lit Observations et ne renvoie jamais les mesures brutes en volume.

## Flux principal 2 — Arrosage manuel demandé par l'exploitant

1. **Le portail appelle la gateway** en SOAP sur `/ws/arrosage`, avec `soapAction="urn:serre-connectee:arrosage/DemanderArrosage"`, un jeton JWT et le corps `DemanderArrosage` : `serreId`, `dureeSecondes` (1 à 3 600) et un `requestId` UUID généré par le client.
2. **La gateway demande à Identité et jetons** de vérifier le jeton (signature RS256, émetteur, audience, rôle `ROLE_EXPLOITANT`).
3. **La gateway transmet la demande à Arrosage**, qui commence par valider l'entrée. Si elle est invalide, il renvoie une faute `soap:Client` avec le code `DureeInvalide`, `SerreInvalide` ou `RequestIdInvalide`.
4. **Arrosage interroge Parc de serres** : la serre existe-t-elle et appartient-elle au `sub` du jeton ? Une serre hors périmètre est traitée comme introuvable, pour ne pas révéler son existence.
5. **Arrosage interroge Équipements** pour obtenir l'actionneur actif et non révoqué de la serre.
6. **Arrosage gère le rejeu avec `requestId`.** Si ce `requestId` est déjà connu avec les mêmes paramètres, Arrosage renvoie la commande existante. Avec des paramètres différents, il renvoie la faute `ConflitDemande`.
7. **Sinon, Arrosage crée la commande** et répond `DemanderArrosageResponse` : `commandeId`, `actionneurId`, `etat=pending`, `creeLe`. Il publie aussi `irrigation.command.created` vers Notification.
8. **L'actionneur interroge la gateway** pour lire ses commandes `pending`, ouvre la vanne puis signale `running`, puis `done` ou `failed`. Arrosage vérifie la transition, l'enregistre et publie `irrigation.command.status_changed`.
9. **Le portail suit l'état.** `pending` signifie seulement que la demande est enregistrée : l'eau ne coule qu'après `running`.

## Analyse de dépendances

Le service le plus central est **Parc de serres** : Observations, Équipements, Consigne, Arrosage et Analyse l'interrogent tous pour vérifier qu'une serre existe et à qui elle appartient.

S'il tombe, voici ce qui s'arrête et ce qui continue :

| Fonction | Effet |
|---|---|
| Ingestion des mesures (flux 1) | **Arrêtée** : Observations ne peut plus valider le rattachement. Les passerelles gardent leurs lots en file locale et les rejouent au retour du service. Le rejeu est sans doublon, mais les données arrivent en retard. |
| Demande d'arrosage (flux 2) | **Arrêtée** : le contrôle du propriétaire est impossible, donc la demande est refusée. Aucun arrosage n'est lancé sans propriétaire vérifié. |
| Exécution des commandes déjà créées | **Continue** si l'actionneur n'a besoin que d'Arrosage et d'Équipements, puisqu'il est identifié par son jeton. À garantir explicitement dans le contrat d'Arrosage. |
| Consultation (dernières mesures, historique, consigne) | **Arrêtée**, faute de pouvoir vérifier le propriétaire. |
| Webhooks déjà en file | **Continuent** : Notification livre les événements déjà publiés. |

**Conclusion :** Parc de serres est un point unique de défaillance pour la sécurité (vérification du propriétaire) plus que pour le volume. C'est pourquoi sa fiche exige 99,9 % de disponibilité, contre 99,5 % pour les autres. Ses consommateurs peuvent garder en cache le couple serre → propriétaire pendant 5 minutes au plus, ce qui borne aussi le délai de prise en compte d'un changement de propriétaire.

Aujourd'hui, tout tourne dans la même API Symfony : une panne de cette application ou de PostgreSQL arrête tous les services à la fois. Le découpage logique ne réduit ce risque que lorsqu'un service est réellement séparé (trajectoire ci-dessous).

## Trajectoire : encapsuler, puis remplacer

| Étape | Action | Condition pour passer à la suivante |
|---|---|---|
| 1. Encapsuler | La gateway publie les contrats actuels (`openapi.yaml` pour `/v1`, `service.wsdl` pour Arrosage) devant l'API Symfony, sans la modifier. L'authentification et les quotas passent dans la gateway. | Tous les consommateurs passent par la gateway, et plus aucun n'appelle Symfony directement. |
| 2. Identité et jetons | Remplacer la clé de développement (`DevJwks`) et la génération par console par un vrai serveur d'autorisation. Les clés d'API des devices restent dans Symfony. | Les jetons sont émis hors de l'API, avec rotation des clés. |
| 3. Parc de serres | Premier service métier sorti de Symfony, car c'est la donnée de référence dont tous dépendent. Il reçoit sa propre table de propriétaires nettoyée. Symfony le consulte au lieu de lire sa table `greenhouse`. | Disponibilité de 99,9 % tenue pendant un mois, et aucune serre sans propriétaire. |
| 4. Arrosage | Brancher le service SOAP de S14 sur la vraie base. Il remplace l'actuel prototype en mémoire et les routes REST `irrigation-commands`. | Idempotence et transitions d'état couvertes par les tests ; actionneurs migrés. |
| 5. Observations et Analyse | Les sortir en dernier, car c'est le plus gros volume (jusqu'à 57 600 mesures par serre et par jour) et ce flux fonctionne déjà bien. | Fin de la version `/v1`, prévue au 17 novembre 2027 (Sunset). |
| 6. Retrait | L'API Symfony ne garde que les fonctions non migrées. Équipements et Consigne restent encapsulés tant qu'aucun besoin ne justifie de les sortir. | — |
