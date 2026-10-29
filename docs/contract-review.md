# Revue du contrat OpenAPI fourni

## Confirmé dans la source
- OpenAPI 3.1.0, base locale `http://localhost:8080/v1`.
- Authentification globale Bearer avec format JWT.
- Pagination `page` (>=1) et `limit` (1..100).
- Ingestion batch de 1 à 5 000 mesures, décrite comme atomique.
- Historique agrégé par heure ou jour : moyenne, min, max et nombre; pas de mesures brutes.
- Erreurs Problem Details RFC 9457 en `application/problem+json`.
- Consigne d'humidité de 0 à 100 %; arrosage de 1 à 3 600 secondes.

## Écart entre le contrat et le TP S4
Le TP S4 exige un CRUD complet sur deux ressources. Le contrat fourni ne déclare pas toutes les opérations CRUD pour les serres et capteurs : pas de PUT/DELETE sur les serres, pas de route individuelle de capteur, et pas de PUT/DELETE de capteur. Faire valider ce point par l'enseignant avant d'ajouter des opérations non prévues au contrat.

## Priorités du volet sécurité
1. Authentifier et vérifier la signature, l'expiration, l'émetteur et l'audience des JWT.
2. Définir les rôles (administrateur, maraîcher, capteur, actionneur) et les permissions par serre/équipement.
3. Vérifier qu'un capteur appartient à la serre de l'URL avant d'accepter une mesure.
4. Borner la taille HTTP réelle du corps, pas seulement le nombre d'éléments JSON.
5. Valider l'ensemble du batch avant insertion et utiliser une transaction pour garantir l'atomicité.
6. Protéger les commandes d'arrosage contre répétition abusive et transitions d'état illégales.
7. Limiter les périodes d'historique et faire les agrégations côté PostgreSQL.
8. Ne jamais exposer les secrets, traces d'exception ou détails SQL dans les réponses RFC 9457.

## Limite actuelle
Le code de l'archive est encore un scaffold initial. Le remplacement du fichier OpenAPI et cette revue documentaire ne signifient pas que toutes les routes du contrat sont implémentées ou que l'authentification JWT est active.
