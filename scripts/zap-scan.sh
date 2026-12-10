#!/usr/bin/env bash
# Scan DAST de l'API avec ZAP (TP S10).
# Usage, depuis la racine du dépôt, API démarrée sur http://localhost:3000 :
#   export TOKEN="$(docker compose exec -T web php bin/console app:dev-jwt:print --raw)"
#   bash scripts/seed-zap.sh      # base vide : crée la serre 1, ses capteurs, etc.
#   bash scripts/zap-scan.sh
# Pour ne pas être freiné par la limite de débit (60 req/min), démarre l'API avec
# API_RATE_LIMIT=100000 dans app/.env.local (voir docs/securite.md).
# Code de sortie de ZAP : 0 rien, 1 au moins un FAIL, 2 au moins un WARN, 3 erreur.
set -uo pipefail

: "${TOKEN:?Exporte un jeton de test dans TOKEN (bin/console app:dev-jwt:print --raw).}"
ZAP_IMAGE="${ZAP_IMAGE:-ghcr.io/zaproxy/zaproxy:stable}"
REPORT="${REPORT:-zap-report.html}"

# Règles du module « replacer » de ZAP, appliquées à chaque requête envoyée.
R='-config replacer.full_list'
rule() { # index description type chaine-cherchee remplacement [regex]
  printf ' %s(%s).description=%s %s(%s).enabled=true %s(%s).matchtype=%s %s(%s).matchstr=%s %s(%s).regex=%s %s(%s).replacement=%s' \
    "$R" "$1" "$2" "$R" "$1" "$R" "$1" "$3" "$R" "$1" "$4" "$R" "$1" "${6:-false}" "$R" "$1" "$5"
}
# 0 : en-tête Authorization (commande fournie par le TP).
ZAP_AUTH="$(rule 0 auth REQ_HEADER Authorization "Bearer\\ $TOKEN")"
# 1 à 6 : l'import OpenAPI de ZAP laisse les paramètres de chemin déclarés au niveau
# du chemin (OpenAPI 3.1, $ref) sous la forme littérale {greenhouseId}. Sans ces règles,
# toutes les routes /greenhouses/{greenhouseId}/... répondent 404 et ne sont pas testées.
# REQ_HEADER_STR couvre la ligne de requête : on y remplace les gabarits par des
# identifiants du jeu de données (scripts/seed-zap.sh). Les règles sont appliquées
# dans l'ordre : les DELETE visent d'abord la serre 2 et le capteur 2, pour que la
# serre 1 et le capteur 1 restent disponibles pendant tout le scan actif.
ZAP_AUTH+="$(rule 1 deleteGreenhouse REQ_HEADER_STR '(?<p>^DELETE\\s\\S*/greenhouses/)%7BgreenhouseId%7D(?=\\s)' '${p}2' true)"
ZAP_AUTH+="$(rule 2 deleteSensor REQ_HEADER_STR '(?<p>^DELETE\\s\\S*/sensors/)%7BsensorId%7D' '${p}2' true)"
ZAP_AUTH+="$(rule 3 greenhouseId REQ_HEADER_STR '%7BgreenhouseId%7D' 1)"
ZAP_AUTH+="$(rule 4 sensorId REQ_HEADER_STR '%7BsensorId%7D' 1)"
ZAP_AUTH+="$(rule 5 commandId REQ_HEADER_STR '%7BcommandId%7D' 1)"
# 6 : seul DELETE utilise {actuatorId} ; on vise l'actionneur 2, l'actionneur 1 restant
# celui du jeton (device_id 1) pour les commandes d'arrosage.
ZAP_AUTH+="$(rule 6 actuatorId REQ_HEADER_STR '%7BactuatorId%7D' 2)"
# 7 : la mise à jour de la consigne exige If-Match (S6, sinon 428). « * » est accepté
# par l'API et sans effet sur les autres routes ; sans lui, PUT /humidity-setpoint
# ne dépasserait jamais le contrôle de précondition.
ZAP_AUTH+="$(rule 7 ifMatch REQ_HEADER If-Match '*')"
# 8 et 9 (S12) : la clé d'API 1 et le webhook 1 créés par scripts/seed-zap.sh.
ZAP_AUTH+="$(rule 8 keyId REQ_HEADER_STR '%7BkeyId%7D' 1)"
ZAP_AUTH+="$(rule 9 webhookId REQ_HEADER_STR '%7BwebhookId%7D' 1)"

docker run --rm --network host -v "$PWD":/zap/wrk:rw "$ZAP_IMAGE" zap-api-scan.py \
  -t /zap/wrk/openapi.yaml -f openapi -O http://localhost:3000 \
  -c zap-rules.conf \
  --hook=/zap/wrk/scripts/zap_hooks.py \
  -r "$REPORT" -J zap-report.json -z "$ZAP_AUTH"
status=$?
echo "Code de sortie ZAP : $status"
exit "$status"
