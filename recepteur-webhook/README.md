# Récepteur de test des webhooks signés

Petit serveur Node (aucune dépendance, Node 22 ou supérieur) qui joue le rôle de l'abonné : il vérifie la signature des webhooks émis par l'API et refuse les corps altérés et les rejeux.

```bash
WEBHOOK_SECRET=whsec_... PORT=4000 node recepteur-webhook/index.js
```

`WEBHOOK_SECRET` est le secret renvoyé une seule fois à la création de l'abonnement. Sans lui, le récepteur refuse de démarrer.

## Protocole vérifié

L'API envoie en `POST /webhook` :

```
Webhook-Signature: t=<secondes Unix>,v1=<hex>
Webhook-Id: <identifiant d'événement>
Content-Type: application/json
```

`v1 = HMAC_SHA256(secret, "<t>.<corps brut>")` en hexadécimal. Le corps signé est celui reçu, octet pour octet ; il n'est jamais re-sérialisé.

| Contrôle (dans cet ordre) | Statut |
|---|---|
| En-tête absent ou mal formé | `400` |
| `t` à plus de 300 s de l'horloge locale (passé ou futur) | `400` |
| Signature invalide : corps altéré, mauvais secret, `v1` non hexadécimal ou de longueur incorrecte (comparaison en temps constant, sans exception) | `401` |
| Même signature déjà reçue (rejeu exact) | `409` |
| Même `Webhook-Id`, nouvelle signature (nouvelle tentative de l'émetteur, re-signée) | `200 {"duplicate":true}`, sans retraitement |
| Sinon | `200 {"received":true}` |

Les erreurs sont en `application/problem+json`. La mémoire anti-rejeu est bornée (10 000 entrées, expiration à 360 s).

## Simuler une panne du récepteur

Pour observer les retries et le journal des livraisons de l'API :

```bash
FORCE_STATUS=503 FAIL_FIRST=2 WEBHOOK_SECRET=whsec_... node recepteur-webhook/index.js
```

Les deux premières requêtes reçoivent `503`, les suivantes sont traitées normalement. Sans `FAIL_FIRST`, toutes les requêtes échouent.

## Tests

```bash
cd recepteur-webhook && npm test
```

Un vecteur fixe sert à vérifier l'interopérabilité avec l'émetteur PHP : secret `whsec_test_vector`, `t=1765200000`, corps `{"hello":"world"}` → `504c781a9036724988b09df90c9e4ace1a3617221752d44c68020372afefeeef`.
