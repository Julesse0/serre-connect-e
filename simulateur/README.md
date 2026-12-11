# Simulateur de devices

Simule N serres connectées (Node 22 ou supérieur, aucune dépendance). Chaque device correspond à une serre avec trois capteurs (température de l'air, humidité de l'air, humidité du sol) et sa propre clé d'API. Il envoie un relevé tous les `--intervalle` secondes, avec une file locale et un mode « coupure réseau ».

```bash
# jeton exploitant, utilisé uniquement pour créer serres, capteurs et clés au démarrage
export SERRE_JWT="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"

node simulateur/index.js --devices 20 --intervalle 5 --coupure 30
```

L'API limite chaque utilisateur à 60 requêtes par minute, et l'approvisionnement de 20 devices en demande une centaine (une serre, trois capteurs et une clé par device). Pour une démo fluide, mettre `API_RATE_LIMIT=1000` dans `app/.env.local` puis redémarrer l'API. Sinon le simulateur respecte l'en-tête `Retry-After` des réponses `429` et attend. C'est plus lent mais correct.

## Options

| Option | Défaut | Rôle |
|---|---|---|
| `--devices N` | 5 | nombre de devices |
| `--intervalle S` | 5 | secondes entre deux relevés |
| `--coupure S` | 0 | durée de la coupure réseau simulée (0 = aucune) |
| `--debut-coupure S` | 10 | délai entre le démarrage et le début de la coupure |
| `--duree S` | début + coupure + 6 intervalles | durée totale ; 0 = jusqu'à Ctrl+C |
| `--api URL` | `http://localhost:3000` | racine de l'API |
| `--token JWT` | env `SERRE_JWT` | jeton exploitant (approvisionnement uniquement) |
| `--lot-max N` | 500 | taille maximale d'un lot |
| `--file-locale DIR` | `simulateur/.file-locale` | dossier de la file locale (ignoré par git) |
| `--rejouer` | désactivé | renvoie chaque lot accepté une seconde fois, pour montrer l'idempotence |

## Comportement

- **Authentification.** Les mesures partent avec `X-Api-Key` seul, jamais avec le jeton. Une réponse `401` ou `403` (clé révoquée) arrête le device, qui garde ses mesures en file.
- **Horodatage.** Chaque mesure porte l'heure du device (RFC 3339 UTC). Le serveur ajoute la sienne dans `receivedAt`.
- **File locale.** Chaque relevé est ajouté à une file JSON par device (écriture atomique). Une mesure n'en sort que lorsque l'API l'a acquittée.
- **Coupure.** Entre `--debut-coupure` et `--debut-coupure + --coupure`, aucun appel réseau n'est fait et les mesures s'accumulent. Au retour du réseau, la file est vidée par lots d'au plus `--lot-max` mesures, dans l'ordre.
- **Échecs temporaires.** Une erreur réseau, un `5xx`, un `408` ou un `429` conservent le lot. Le renvoi attend `Retry-After`, ou un backoff exponentiel avec jitter (1 s, 2 s, 4 s… 60 s au plus). Renvoyer un lot dont la réponse s'est perdue est sans risque, car le serveur ignore les doublons (capteur + horodatage).
- **Rejet définitif.** Un `400`, `404`, `413` ou `422` est journalisé et le lot est retiré, pour ne pas bloquer la file.
- **Fin.** À la fin de la durée ou sur Ctrl+C, un dernier vidage est tenté, puis un résumé s'affiche : mesures générées, acceptées, doublons, taille maximale de la file, échecs.

## Tests

```bash
cd simulateur && npm test
```

Les tests utilisent un serveur HTTP factice local, une horloge injectée et aucun vrai délai.
