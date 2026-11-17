# ADR 0001 — Versionnement de l'API

- **Statut :** accepté
- **Date :** 2026-11-17

## Contexte

L'API est consommée par l'application web des maraîchers ainsi que par des capteurs et actionneurs installés dans les serres. L'application web peut être redéployée de façon centralisée, mais les équipements IoT et les applications déjà installées ne sont pas nécessairement mis à jour à chaque livraison ; leur cycle de maintenance peut durer plusieurs semaines ou plusieurs mois. Une modification de la représentation numérique de la consigne d'humidité casserait les clients qui attendent actuellement `value` sous forme de nombre.

La v1 est actuellement servie sous `/v1`. La v2 transforme `value` en objet `{amount, unit}` afin que l'unité de la consigne soit explicite. Le document v2 décrit le contrat et sa base `/v2` ; son déploiement effectif est une étape séparée.

## Options considérées

### Préfixe d'URI

- **Avantages :** la version est visible dans les journaux, les URL, la documentation et les clés de cache ; les clients peuvent migrer progressivement sans ambiguïté.
- **Inconvénients :** les routes sont dupliquées et le serveur doit maintenir deux versions pendant la période de transition.

### En-tête HTTP de version

- **Avantages :** conserve une URI unique et évite de dupliquer les chemins.
- **Inconvénients :** la version est moins visible au diagnostic, exige une négociation cohérente de chaque client, et les caches doivent varier sur cet en-tête (`Vary`) pour ne pas mélanger les représentations.

### Media type versionné

- **Avantages :** exprime la représentation demandée dans `Accept` et peut coexister avec d'autres formats.
- **Inconvénients :** plus complexe pour les clients IoT simples, plus difficile à tester manuellement, et le cache doit tenir compte de `Accept`.

## Décision

Nous retenons le **préfixe d'URI** : les chemins actuels de la v1 restent inchangés et la v2 est publiée sous une base `/v2`. Le champ de consigne `value`, auparavant scalaire, devient un objet `{amount, unit}` dont l'unité est `percent`. Les opérations v1 sont marquées `deprecated: true`.

La v1 annonce `Deprecation: @1794873600` (17 novembre 2026 à 00:00 UTC), `Sunset: Wed, 17 Nov 2027 00:00:00 GMT` et un `Link` relatif avec `rel="successor-version"`. Les réponses indiquent ainsi le chemin équivalent sous `/v2` sans imposer un domaine de production qui n'est pas encore défini.

Exemple pour la consigne de la serre 12 : `Link: </v2/greenhouses/12/humidity-setpoint>; rel="successor-version"`.

## Conséquences

- **Cache :** les URI v1 et v2 ont des clés de cache distinctes. Sur la consigne v1, l'ETag fort est attaché à chaque version persistée ; `If-None-Match` permet `304` et `If-Match` protège les mises à jour contre les écritures concurrentes. Les représentations en erreur `412` et `428` ne doivent pas être mises en cache comme une réponse de succès.
- **Documentation :** `openapi.yaml` reste le contrat de la v1 dépréciée ; `openapi-v2.yaml` décrit le changement cassant. `docs/oasdiff-v1-v2.md` conserve la comparaison initiale commentée.
- **Tests et CI :** les tests vérifient les trois en-têtes de dépréciation, le `304`, le scénario concurrent `412` et la persistance de la modification gagnante. Spectral vérifie les deux contrats ; oasdiff vérifie les changements futurs de v2 par rapport au contrat présent sur la branche principale, sans interdire la rupture initiale de v1 vers v2.
- **Arrêt de la v1 :** les consommateurs doivent migrer avant le 17 novembre 2027. Avant l'arrêt, l'équipe devra vérifier les métriques d'usage, communiquer une échéance de retrait et supprimer les routes v1 dans une livraison séparée.
- **Déploiement :** l'ajout du contrat v2 ne prétend pas servir des routes `/v2` dans l'application actuelle ; leur mise en production devra être coordonnée avec les clients et faire l'objet d'une validation distincte.
