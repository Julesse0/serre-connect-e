# Comparaison oasdiff — v1 vers v2

Commande exécutée :

```bash
docker run --rm -v "$PWD:/specs:ro" -w /specs tufin/oasdiff \
  breaking openapi.yaml openapi-v2.yaml --format markdown --fail-on ERR
```

Le code de sortie `1` est attendu : cette comparaison mesure la rupture volontaire entre les deux versions. La CI compare ensuite la v2 au contrat v2 de la branche de base, et non à la v1.

## Sortie oasdiff

```markdown
# API Changelog 1.0.0 vs. 2.0.0

## API Changes

### GET /greenhouses/{greenhouseId}/humidity-setpoint
- :warning: the `value` response property's max was unset from `100.00` for the response status `200`
- :warning: the `value` response property's min was unset from `0.00` for the response status `200`
- :warning: the `value` response's property `type` changed from `number` to `object` for status `200`

### PUT /greenhouses/{greenhouseId}/humidity-setpoint
- :warning: added the new required request property `value/amount`
- :warning: added the new required request property `value/unit`
- :warning: the `value` request property `type` changed from `number` to `object`
- :warning: the `value` response property's max was unset from `100.00` for the response status `200`
- :warning: the `value` response property's min was unset from `0.00` for the response status `200`
- :warning: the `value` response's property `type` changed from `number` to `object` for status `200`
```

## Commentaire des ruptures

### GET `/greenhouses/{greenhouseId}/humidity-setpoint`

- **`max` n'est plus défini à `100` dans `value` :** un client v1 validant localement la réponse comme un nombre borné doit maintenant lire `value.amount`. Cette borne est portée par `HumidityTarget.amount` dans le nouveau format ; l'écart de chemin est donc attendu.
- **`min` n'est plus défini à `0` dans `value` :** même rupture de représentation côté lecture ; l'intervalle reste `[0, 100]`, mais s'applique désormais à `value.amount`.
- **Le type de `value` passe de `number` à `object` :** les clients v1 qui désérialisent `value` comme un nombre ne peuvent pas lire la réponse v2. Le nouvel objet `{amount, unit}` rend l'unité explicite et évite d'interpréter implicitement une valeur d'humidité.

### PUT `/greenhouses/{greenhouseId}/humidity-setpoint`

- **Ajout de `value/amount` obligatoire :** un client v1 envoyant seulement `{"value":65}` ne satisfait pas le nouveau schéma et doit migrer vers `{"value":{"amount":65,"unit":"percent"}}`. Le champ est obligatoire pour empêcher une consigne sans valeur.
- **Ajout de `value/unit` obligatoire :** l'ancien client ne fournit pas d'unité et ne peut donc plus produire une requête valide. `percent` est explicite et contraint par le contrat pour cette consigne d'humidité.
- **Le type de `value` passe de `number` à `object` dans la requête :** le corps v1 n'est plus valide en v2 ; ce changement cassant est celui qui motive la nouvelle version majeure.
- **`max` n'est plus défini à `100` à la racine de `value` dans la réponse :** la limite est déplacée vers `value.amount`. Les clients doivent mettre à jour leur validation au nouveau chemin.
- **`min` n'est plus défini à `0` à la racine de `value` dans la réponse :** la borne basse reste appliquée à `value.amount`; le changement de chemin implique une adaptation des clients v1.
- **Le type de `value` passe de `number` à `object` dans la réponse :** les clients v1 doivent modifier leur désérialisation et consommer l'objet typé. La rupture est acceptée pour aligner la réponse sur la nouvelle forme de consigne.
