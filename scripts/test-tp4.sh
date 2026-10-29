#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${BASE_URL:-http://localhost:3000/v1}"
TOKEN="${TOKEN:-}"
if [[ -z "$TOKEN" ]]; then
  echo "Usage: TOKEN='<JWT>' ./scripts/test-tp4.sh" >&2
  exit 2
fi
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

request() {
  local expected="$1" method="$2" url="$3" body="${4:-}"
  local status
  if [[ -n "$body" ]]; then
    status="$(curl -sS -o "$TMP_DIR/body.json" -D "$TMP_DIR/headers.txt" -w '%{http_code}' -X "$method" "$BASE_URL$url" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d "$body")"
  else
    status="$(curl -sS -o "$TMP_DIR/body.json" -D "$TMP_DIR/headers.txt" -w '%{http_code}' -X "$method" "$BASE_URL$url" -H "Authorization: Bearer $TOKEN")"
  fi
  if [[ "$status" != "$expected" ]]; then
    echo "ECHEC $method $url : attendu $expected, reçu $status" >&2
    cat "$TMP_DIR/body.json" >&2
    exit 1
  fi
  echo "OK $method $url -> $status"
}

request 201 POST /greenhouses '{"name":"TP4 smoke test serre"}'
GREENHOUSE_ID="$(php -r '$d=json_decode(file_get_contents($argv[1]),true); echo $d["id"] ?? "";' "$TMP_DIR/body.json")"
if [[ -z "$GREENHOUSE_ID" ]]; then echo "Réponse de création sans id." >&2; exit 1; fi
if ! grep -qi '^Location: /v1/greenhouses/' "$TMP_DIR/headers.txt"; then echo "En-tête Location absent." >&2; exit 1; fi
echo "OK en-tête Location présent"
HW_ID="TP4-$(date +%s)-$$"
request 201 POST "/greenhouses/$GREENHOUSE_ID/sensors" "{\"type\":\"soil_humidity\",\"hardwareId\":\"$HW_ID\"}"
SENSOR_ID="$(php -r '$d=json_decode(file_get_contents($argv[1]),true); echo $d["id"] ?? "";' "$TMP_DIR/body.json")"
if [[ -z "$SENSOR_ID" ]]; then echo "Réponse de création du capteur sans id." >&2; exit 1; fi
request 200 GET "/greenhouses/$GREENHOUSE_ID/sensors/$SENSOR_ID"
request 200 PUT "/greenhouses/$GREENHOUSE_ID/sensors/$SENSOR_ID" "{\"type\":\"air_humidity\",\"hardwareId\":\"$HW_ID-updated\"}"
request 204 DELETE "/greenhouses/$GREENHOUSE_ID/sensors/$SENSOR_ID"
request 404 GET "/greenhouses/$GREENHOUSE_ID/sensors/$SENSOR_ID"
request 400 POST /greenhouses '{"name":"Serre test","champInconnu":true}'
if ! grep -qi 'application/problem+json' "$TMP_DIR/headers.txt"; then echo "Content-Type RFC 9457 absent pour l'erreur 400." >&2; exit 1; fi
php -r '$d=json_decode(file_get_contents($argv[1]),true); if (!isset($d["errors"]) || !is_array($d["errors"])) {fwrite(STDERR,"Champ errors absent dans la réponse 400.\n"); exit(1);} ' "$TMP_DIR/body.json"
echo "OK réponse 400 avec errors"
request 404 GET /greenhouses/999999999
if ! grep -qi 'application/problem+json' "$TMP_DIR/headers.txt"; then echo "Content-Type RFC 9457 absent pour le 404." >&2; exit 1; fi
request 201 POST /greenhouses '{"name":"TP4 smoke test serre suivante"}'
request 200 GET /greenhouses?page=1\&limit=1
php -r '$d=json_decode(file_get_contents($argv[1]),true); if (!isset($d["links"]["next"])) {fwrite(STDERR,"Lien links.next absent alors que la page suivante est attendue.\n"); exit(1);} ' "$TMP_DIR/body.json"
echo "OK lien de pagination suivant présent"
request 400 GET /greenhouses?limit=101
request 200 PUT "/greenhouses/$GREENHOUSE_ID" '{"name":"TP4 serre renommée"}'
request 204 DELETE "/greenhouses/$GREENHOUSE_ID"
if [[ -s "$TMP_DIR/body.json" ]]; then echo "La réponse 204 doit être vide." >&2; exit 1; fi
request 404 GET "/greenhouses/$GREENHOUSE_ID"

echo "Tests smoke terminés. Vérifie également les tests PHPUnit et le contrat OpenAPI."
