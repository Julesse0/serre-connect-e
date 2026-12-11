# Cartographie des services — réseau de serres connectées

*Sources de référence du projet : présentation et périmètre (`README.md`), conception de l'API (`docs/design.md`) et contrat existant (`openapi.yaml`). Déclaration IA : `IA.md`.*

## 1. Hypothèses retenues

- **Organisation.** Le système gère un réseau de maraîchers avec plusieurs serres. Chaque serre n'a qu'un seul propriétaire enregistré, et un maraîcher ne peut voir ou piloter que les siennes.
- **Volumes.** On ne connaît pas le nombre total de serres du réseau. Pour calibrer les échanges, on s'appuie sur la borne du projet : jusqu'à 20 capteurs par serre, à raison d'une mesure toutes les 30 secondes, soit au maximum 57 600 mesures par serre et par jour.
- **Équipements.** Les capteurs relèvent la température de l'air ainsi que l'humidité de l'air ou du sol. Une passerelle fait remonter ces mesures, et un actionneur déclaré exécute les commandes d'arrosage. Des coupures réseau ou des pannes matérielles peuvent survenir.
- **Exploitation.** L'arrosage considéré ici est déclenché manuellement par le maraîcher. La consigne d'humidité reste stockée et consultable, mais elle ne lance pas d'arrosage automatique dans ce périmètre.
- **Applications.** L'existant repose sur l'API Symfony et sa base de données. L'interface web React est prévue dans le projet, sans que son déploiement soit déjà acquis. Côté terrain, les passerelles et actionneurs jouent le rôle de producteurs ou consommateurs IoT. Il n'y a pas d'autre logiciel métier installé.
- **Contraintes de travail.** Les échanges peuvent être coupés en cours de route : qu'une commande soit acceptée ne veut pas dire que l'eau a bien coulé. L'accès doit rester restreint au propriétaire et aux rôles autorisés, et les identifiants des exploitants doivent être protégés.
- **Périmètre.** Ce découpage propose une organisation logique autour de l'API existante, pas des applications séparées déjà en production. Les consommateurs évoqués plus loin sont des pistes d'usage, pas des intégrations déjà en place *(cf. présentation et périmètre et conception de l'API)*.

## 2. Capacités métier

Les capacités ci-dessous décrivent ce que fait l'activité, indépendamment des écrans ou des routes de l'API. Les irritants listés correspondent aux points de vigilance ou limites à éviter sur le projet, pas à des pannes déjà constatées en production.

### C1 — Organiser le parc de serres

- Identifier chaque serre et rattacher son exploitant.
- Retrouver les serres d'un exploitant donné.
- Mettre à jour les informations d'une serre.

**Portage actuel :** API Symfony et base de données *(voir conception de l'API)*. **Irritant :** si le rattachement au propriétaire est mal cadré, une serre peut être confondue avec une autre ou consultée par le mauvais exploitant.

### C2 — Gérer les équipements des serres

- Associer capteurs et actionneurs à une serre.
- Identifier le type et l'identifiant matériel de chaque équipement.
- Retirer un capteur ou révoquer un actionneur qui ne doit plus intervenir.

**Portage actuel :** API Symfony et base de données, avec les passerelles, capteurs et actionneurs sur le terrain. **Irritants :** chaque mesure doit pointer vers le bon capteur et la bonne serre ; un actionneur révoqué ne doit plus pouvoir lancer d'arrosage.

### C3 — Recueillir les observations des cultures

- Réceptionner les mesures envoyées par une passerelle.
- Contrôler le rattachement à la serre et l'horodatage.
- Enregistrer les mesures validées pour les exploiter ensuite.

**Portage actuel :** envoi par la passerelle IoT ou le simulateur, puis ingestion et stockage via l'API Symfony et la base *(voir contrat existant)*. **Irritants :** le volume impose des envois groupés et une coupure réseau nécessite de rejouer les mesures. L'API dédoublonne les mesures reçues pour un même capteur et un même horodatage.

### C4 — Suivre les conditions de culture

- Lire les dernières mesures remontées par capteur.
- Suivre l'évolution de la température et de l'humidité sur une plage donnée.
- Comparer des moyennes ou agrégats par heure ou par jour.

**Portage actuel :** API Symfony (calcul des dernières valeurs et des historiques à partir de la base) et interface web React envisagée pour l'affichage. **Irritant :** faire transiter toutes les mesures brutes alourdirait et ralentirait la consultation.

### C5 — Fixer l'objectif d'humidité

- Définir une cible d'humidité du sol pour une serre.
- Consulter la consigne active.
- Ajuster cette consigne quand les besoins de la culture évoluent.

**Portage actuel :** API Symfony et base de données, consultables par l'exploitant ou un actionneur autorisé. **Irritant :** deux mises à jour quasi simultanées peuvent écraser la bonne consigne si l'on ne contrôle pas la version.

### C6 — Piloter un arrosage manuel

- Lancer une demande d'arrosage sur une serre pour une durée précise.
- Envoyer l'ordre à l'actionneur prévu.
- Suivre l'avancement de la commande ou repérer un échec.

**Portage actuel :** API Symfony et base de données pour la commande et son suivi ; actionneur pour l'exécution et le retour d'état *(voir conception de l'API)*. **Irritants :** une commande enregistrée ne garantit pas l'exécution réelle, et une coupure ou un rejeu peut laisser un doute sur l'état final.

## 3. Services candidats

Quand on parle de **source de vérité**, on désigne le service qui porte la responsabilité logique de la donnée, pas une nouvelle base à créer. Les services métier gèrent des règles et des données durables ; le service de tâche produit des calculs à partir des données d'un autre service.

| Service candidat et type | Capacité servie | Source de vérité de… | Consommateurs actuels ou envisagés | Application encapsulée | Pourquoi ce périmètre ? |
|---|---|---|---|---|---|
| **Parc de serres** — métier | C1 | Identité, nom et propriétaire des serres | Exploitant (via futur portail) ; services Équipements, Observations et Arrosage | API Symfony (gestion des serres) *(cf. conception de l'API)* | Assure une identification cohérente des serres pour tous les usages, y compris un futur outil de gestion du parc. |
| **Équipements** — métier | C2 | Rattachement, type, identifiant matériel des capteurs et révocation des actionneurs | Exploitant ; services Observations et Arrosage | API Symfony (gestion capteurs/actionneurs) | Centralise la vérification des équipements sans dupliquer les règles de rattachement ou de révocation. |
| **Observations** — métier | C3 (alimente C4) | Mesures validées, valeurs et horodatages par capteur | Passerelle (envoi) ; service Analyse des conditions et futur outil agronomique (lecture) | API Symfony (ingestion et stockage mesures) *(cf. contrat existant)* | Garde une référence unique des mesures, indépendante de la façon dont elles seront affichées ou traitées. |
| **Analyse des conditions** — tâche | C4 | Aucune donnée propre : agrégats et séries calculés depuis Observations | Futur portail ; outil agronomique ou suivi d'exploitation | API Symfony (consultation récente et agrégation historique) | Sert la lecture et le calcul d'historiques sans créer une seconde source de vérité sur les mesures brutes. |
| **Consigne d'humidité** — métier | C5 | Consigne d'humidité du sol et version courante par serre | Exploitant ; actionneur autorisé ; futur outil d'aide à la décision | API Symfony (gestion des consignes) | Sépare la cible agronomique de l'ordre d'arrosage et limite les écrasements concurrents. |
| **Arrosage** — métier | C6 | Commandes d'arrosage, actionneur cible et états rapportés | Exploitant ; actionneur autorisé ; futur outil de supervision | API Symfony (commandes/suivi) et échanges actionneur | Permet de demander et suivre une commande depuis plusieurs clients sans confondre demande et exécution terrain. |

### Vérification des frontières

Les services proposés restent utiles au-delà d'un seul écran : un outil agronomique peut interroger l'historique sans dépendre de l'interface web, et un outil de supervision peut suivre l'état des arrosages. Côté opérations, on vise des actions métier (`RecevoirMesures`, `ConsulterEvolution`, `FixerConsigne`, `DemanderArrosage`) plutôt que des opérations calquées sur les tables.

Chaque donnée clé a un seul responsable logique : le parc pour les serres, les équipements pour le matériel et sa révocation, les observations pour les mesures, la consigne pour l'objectif d'humidité, et l'arrosage pour les commandes. Les calculs ou copies ne créent pas une vérité parallèle, et un service interroge les autres plutôt que d'écrire directement dans leurs données. Comme tout est encore regroupé dans l'API Symfony et sa base *(voir conception de l'API)*, ce découpage se fera progressivement.

## 4. Services écartés et granularité

### Services envisagés puis écartés

| Proposition écartée | Motif |
|---|---|
| **Dernière température** | Trop étroit et lié à un seul capteur : cela obligerait à multiplier des services quasi identiques (humidité air, humidité sol…). Autant passer par l'analyse des conditions. |
| **Tableau de bord maraîcher** | Calqué sur un écran : il assemblerait plusieurs domaines sans être une source de vérité propre. Le portail consommera directement les services utiles. |
| **Gestion complète des serres et de l'arrosage** | Trop large : l'inventaire, les mesures, les consignes et les commandes n'ont ni les mêmes règles ni les mêmes clients, et tout mélanger fragiliserait les évolutions. |
| **Base commune des données de serre** | Logique de partage de données plutôt que de service : plusieurs consommateurs pourraient modifier les mêmes informations sans responsable clair ni contrôle des règles. |

### Justification de la granularité

1. Chaque frontière recouvre une responsabilité claire pour le fonctionnement d'un réseau de serres.
2. Le parc gère l'identité et le rattachement des serres, sans porter mesures ni arrosages.
3. Les équipements portent la description matérielle, l'affectation et la révocation des actionneurs.
4. Les observations centralisent les mesures reçues quel que soit le type de capteur.
5. L'analyse exploite ces mesures sans créer une référence concurrente.
6. La consigne d'humidité représente un objectif, distinct d'une commande d'arrosage.
7. L'arrosage suit le cycle de vie de la commande, de la demande jusqu'au retour d'état.
8. Les interfaces ou outils tiers peuvent composer ces appels sans dépendre d'un écran.
9. Ce découpage n'oblige pas à passer tout de suite aux microservices ni à éclater la base.
10. Les limites pourront être ajustées au fil des retours d'usage et des contraintes terrain.

## 5. Service choisi pour le prototype SOAP en S14

On retient **Arrosage** car il combine une vraie action métier, un suivi d'état utile et plusieurs consommateurs potentiels (portail exploitant, supervision, actionneur). Ce prototype SOAP viendra s'appuyer sur les règles existantes de l'API *(voir conception de l'API et contrat existant)* : il reste à construire et son contrat détaillé sera affiné en S14.

| Opération | Entrées | Sorties en cas de succès | Fautes possibles |
|---|---|---|---|
| `DemanderArrosage` | Identifiant de serre, durée en secondes (1 à 3 600), identifiant de demande unique côté client | Identifiant de commande, actionneur destinataire, état `pending`, date de création | `AccesRefuse`, `SerreIntrouvable`, `DureeInvalide`, `ActionneurIndisponible` (pas d'actionneur actif/autorisé), `ConflitDemande` (même identifiant de demande avec d'autres paramètres), `ServiceIndisponible` |
| `ConsulterArrosage` | Identifiant de serre, identifiant de commande | Identifiant de commande, durée, état (`pending`, `running`, `done`, `failed`), date de création | `AccesRefuse`, `CommandeIntrouvable` (y compris si la commande n'appartient pas à la serre autorisée), `ServiceIndisponible` |
| `SignalerExecution` | Identifiant de serre, identifiant de commande, nouvel état (`running`, `done`, `failed`) ; identité de l'actionneur authentifié | Identifiant de commande, état enregistré | `AccesRefuse`, `CommandeIntrouvable`, `EtatInvalide`, `TransitionInterdite` (changement d'état non autorisé ou déjà joué), `ServiceIndisponible` |

**Points à cadrer et coder pour le prototype S14 :**

- Vérifier l'authentification et l'autorisation sur la serre à chaque appel, et n'autoriser `SignalerExecution` qu'à l'actionneur actif ciblé par la commande, sans divulguer l'existence d'une serre hors périmètre.
- Garder en tête que `pending` signifie que la demande est enregistrée, pas que l'eau coule déjà ; `done` et `failed` reflètent le retour de l'actionneur.
- Rendre `DemanderArrosage` idempotent : si la réponse a été perdue et que le client rejoue avec le même identifiant et les mêmes paramètres, renvoyer la commande déjà créée au lieu d'en lancer une autre ; rejeter si les paramètres diffèrent. Ce comportement est **à ajouter au prototype**, car la création actuelle ne le gère pas.
- En cas d'indisponibilité ou de réponse perdue, ne pas supposer que l'arrosage a été exécuté : le client doit reprendre avec le même identifiant de demande. Le détail des fautes métier et techniques sera formalisé dans le WSDL en S14 *(en cohérence avec `IA.md` pour le suivi de l'usage de l'IA)*.