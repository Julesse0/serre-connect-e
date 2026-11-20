# Preuves — audit S8 (BOLA/BFLA sur Juice Shop)

Scripts `curl` rejouables, indépendants les uns des autres. Chacun crée ses propres comptes de test
(aucun identifiant n'est codé en dur), reproduit la vulnérabilité, et affiche le résultat.

Préalable commun, dans un autre terminal :

```bash
docker run --rm -p 127.0.0.1:3001:3000 bkimminich/juice-shop:latest
```

Puis, depuis ce dossier :

```bash
BASE_URL=http://127.0.0.1:3001 ./bola-panier.sh
BASE_URL=http://127.0.0.1:3001 ./bfla-liste-utilisateurs.sh
```

`bola-panier.sh` correspond à la fiche **BOLA-01** et `bfla-liste-utilisateurs.sh` à la fiche **BFLA-01**
de [`../docs/rapport-audit.md`](../docs/rapport-audit.md).
