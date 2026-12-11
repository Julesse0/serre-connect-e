# Fiche de service — Observations

| Rubrique | Valeur |
|---|---|
| **Nom** | Observations |
| **Couche** | Métier |
| **Capacité servie** | C3 — Recueillir les observations des cultures ; alimente C4 via le service de tâche Analyse des conditions ([cartographie](../cartographie.md)) |
| **Statut** | Encapsulé dans l'API Symfony `/v1` (`MeasurementRepository`, `ApiOperationsService::ingestMeasurements`) ; sortie de Symfony à l'étape 5 de la [trajectoire](../architecture-logique.md#trajectoire--encapsuler-puis-remplacer) |
| **Version du contrat** | `/v1`, dépréciée le 17/11/2027 ; successeur `/v2` |

## Rôle

- **Ce que fait le service :**
  - recevoir les lots de mesures des passerelles ;
  - vérifier que chaque capteur appartient à la serre ;
  - écarter les doublons et conserver les mesures validées.
- **Ce qu'il ne fait pas :** il ne calcule ni les dernières valeurs ni les agrégats. C'est le rôle d'Analyse des conditions, qui le lit sans dupliquer les mesures.

## Source de vérité

Le service est la référence pour les **mesures validées** : `sensor_id`, `value` (nombre fini), `measured_at` (horodatage du capteur) et `received_at` (horodatage serveur, à la seconde). Le couple (`sensor_id`, `measured_at`) est unique (contrainte `uniq_measurement_sensor_time`).

## Propriétaire

- **Métier :** responsable agronomique du réseau. Il définit les types de capteurs utiles et la durée de conservation des mesures.
- **Technique :** développeur back-end référent de l'API Symfony, en binôme avec le référent IoT pour le firmware des passerelles.

## Consommateurs

| Consommateur | Usage |
|---|---|
| Passerelles IoT, simulateur `simulateur/` | Écriture des lots de mesures |
| Analyse des conditions | Lecture : dernière valeur par capteur, agrégats horaires et journaliers |
| Notification | Reçoit `humidity.below_setpoint` quand une humidité passe sous la consigne |
| Outil agronomique (partenaire, futur) | Lecture via Analyse des conditions uniquement |

## Contrat

Contrat REST [`openapi.yaml`](../../openapi.yaml), erreurs en `application/problem+json`.

| Opération | Entrée | Sortie | Fautes |
|---|---|---|---|
| `POST /v1/greenhouses/{id}/measurements` | `X-Api-Key` (clé de la serre) ou JWT `ROLE_PASSERELLE` ; corps `{"measurements": [{sensorId, value, measuredAt}]}`, 1 à 5 000 éléments | 201 `{accepted, duplicates, receivedAt}` | 400 (lot vide, date ou valeur invalide, champ inconnu), 401 (clé absente ou révoquée), 403 (rôle autre que passerelle), 404 (serre d'une autre clé ou d'un autre propriétaire, **ou capteur qui n'appartient pas à la serre**), **413 (plus de 5 000 mesures)**, 429 |

## Niveau de service

Le dimensionnement part de la borne du projet : 20 capteurs × 1 mesure toutes les 30 s = **40 mesures par minute et par serre**, soit 57 600 par jour.

| Indicateur | Engagement |
|---|---|
| Disponibilité | 99,5 % par mois, 24 h/24, soit 3 h 39 d'indisponibilité au plus ; les passerelles couvrent les coupures par leur file locale |
| Temps de réponse | Lot de 100 mesures en p95 < 300 ms ; lot de 5 000 mesures en p95 < 2 s |
| Débit supporté | 1 lot par minute et par serre en régime normal ; rattrapage après coupure à 5 000 mesures par lot, à raison d'1 lot par seconde au plus par serre |
| Fraîcheur | Une mesure est visible dans « dernières valeurs » au plus 60 s après sa réception |
| Perte de données | **0 mesure perdue** lorsque la passerelle rejoue sa file après une coupure (dédoublonnage côté serveur) ; une coupure de passerelle de plus de 24 h n'est pas couverte |
| Conservation | Mesures brutes pendant 13 mois, puis seuls les agrégats journaliers sont gardés |
| Support | Incident bloquant pris en charge en moins de 4 h ouvrées (le retard d'ingestion est rattrapable) |

## Sécurité

- **Clés d'API par device :**
  - hachées et révocables ;
  - liées à une seule serre : une clé utilisée sur une autre serre reçoit 404 ;
  - 50 clés actives au plus par serre.
- **Validation des entrées :**
  - lot de 5 000 mesures au plus ;
  - valeurs finies uniquement (`NaN` et `Inf` refusés) ;
  - champs hors contrat refusés ;
  - capteurs vérifiés contre la serre en une seule requête SQL.
- **Limite connue :** `measuredAt` n'est pas encore borné dans le temps. Une mesure datée dans le futur est acceptée (menace M7 du [threat model](../../docs/threat-model.md)). Correctif prévu en `/v2` : refuser au-delà de maintenant + 5 minutes et en deçà de maintenant − 24 h.

## Dépendances

| Dépendance | Usage | Si elle est indisponible |
|---|---|---|
| Identité et jetons | Vérifier la clé d'API ou le jeton | 401 : les passerelles gardent leurs lots et rejouent plus tard |
| Parc de serres | La serre existe et correspond à la clé | Ingestion arrêtée ; les données arrivent en retard sans être perdues |
| Équipements | Les capteurs appartiennent à la serre | Ingestion arrêtée, même effet |
| Consigne d'humidité | Comparer l'humidité reçue à la cible, pour l'alerte | Mesures enregistrées quand même ; l'alerte n'est pas émise |
| Notification | Livraison de `humidity.below_setpoint` | Événement mis en file, 6 tentatives, une alerte au plus par 15 minutes et par abonnement |

## Erreurs, rejeu et reprise

- **Rejeu sûr :** renvoyer un lot déjà reçu n'insère rien de plus (`ON CONFLICT DO NOTHING`). La réponse distingue `accepted` et `duplicates`.
- **Lot entier refusé :** une seule mesure invalide fait refuser tout le lot (400 ou 404, avec l'index fautif dans le message). La passerelle corrige ou écarte cette mesure, puis renvoie le lot.
- **429 :** la passerelle respecte `Retry-After` et garde son lot en file locale.

## Versioning et cycle de vie

- **Prévu en `/v2` :** bornes de `measuredAt`, et réponse 207 détaillant les mesures refusées une par une au lieu de rejeter tout le lot.
- **Contrôle des ruptures :** `oasdiff` dans la CI signale toute rupture de contrat.

## Supervision

- **Indicateurs suivis :** mesures acceptées par minute et par serre, taux de `duplicates` (une hausse signale des rejeux en boucle), p95 d'ingestion, nombre de 413 et de 404 « capteur inconnu », et pour chaque serre la date de la dernière mesure reçue.
- **Alertes :**
  - aucune mesure reçue depuis 10 minutes pour une serre qui avait au moins un capteur actif la veille ;
  - taux de `duplicates` supérieur à 50 % sur 1 heure.
