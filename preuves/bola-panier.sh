#!/usr/bin/env bash
# Fiche BOLA-01 (docs/rapport-audit.md) : lecture et suppression du panier d'un autre utilisateur.
# Crée deux comptes jetables A et B, ajoute un produit au panier de A, puis prouve que le compte B
# (avec son propre jeton, jamais celui de A) peut lire et supprimer le contenu du panier de A.
set -euo pipefail

BASE_URL="${BASE_URL:-http://127.0.0.1:3001}"
STAMP="$(date +%s)"

create_and_login() {
  local who="$1" email="audit-${1}-${STAMP}@local.test" password="Audit-${1}-${STAMP}Aa1!"
  curl -sS -X POST "$BASE_URL/api/Users/" -H 'Content-Type: application/json' \
    -d "{\"email\":\"$email\",\"password\":\"$password\",\"passwordRepeat\":\"$password\",\"securityQuestion\":{\"id\":1},\"securityAnswer\":\"n/a\"}" >/dev/null
  curl -sS -X POST "$BASE_URL/rest/user/login" -H 'Content-Type: application/json' \
    -d "{\"email\":\"$email\",\"password\":\"$password\"}" \
    | python3 -c 'import json,sys; print(json.load(sys.stdin)["authentication"]["token"])'
}

# Le panier (bid) de l'utilisateur est une revendication du JWT lui-même ; on la lit là plutôt que
# dans l'enveloppe de connexion, qui ne l'inclut pas de façon fiable d'un essai à l'autre.
basket_id_of() {
  local token="$1" payload
  payload="$(echo "$token" | cut -d. -f2)"
  payload="${payload}$(printf '%0.s=' $(seq 1 $(( (4 - ${#payload} % 4) % 4 ))))"
  echo "$payload" | python3 -c 'import sys, base64, json; print(json.loads(base64.urlsafe_b64decode(sys.stdin.read()))["bid"])'
}

echo "== Création et connexion de A =="
TOKEN_A="$(create_and_login a)"
BID_A="$(basket_id_of "$TOKEN_A")"
echo "A : bid=$BID_A"

echo "== Création et connexion de B =="
TOKEN_B="$(create_and_login b)"
echo "B : bid=$(basket_id_of "$TOKEN_B")"

echo
echo "== A ajoute un produit à son panier (bid=$BID_A) =="
ITEM="$(curl -sS -X POST "$BASE_URL/api/BasketItems/" -H "Authorization: Bearer $TOKEN_A" -H 'Content-Type: application/json' \
  -d "{\"ProductId\":1,\"BasketId\":\"$BID_A\",\"quantity\":2}")"
echo "$ITEM"
ITEM_ID="$(echo "$ITEM" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["id"])')"

echo
echo "== PREUVE 1/2 — B lit le panier de A avec SON PROPRE jeton (devrait être 403/404) =="
curl -sS -w '\nHTTP %{http_code}\n' -H "Authorization: Bearer $TOKEN_B" "$BASE_URL/rest/basket/$BID_A"

echo
echo "== PREUVE 2/2 — B supprime l'article de A avec SON PROPRE jeton (devrait être 403/404) =="
curl -sS -w '\nHTTP %{http_code}\n' -X DELETE "$BASE_URL/api/BasketItems/$ITEM_ID" -H "Authorization: Bearer $TOKEN_B"

echo
echo "== Vérification — le panier de A, relu par A, est-il maintenant vide ? =="
curl -sS -H "Authorization: Bearer $TOKEN_A" "$BASE_URL/rest/basket/$BID_A"
echo
