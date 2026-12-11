#!/usr/bin/env bash
# Jeu de données minimal pour le scan ZAP : la serre 1 a deux capteurs (1 et 2),
# deux actionneurs (1 et 2, le second sert aux DELETE), des mesures, une consigne, une commande d'arrosage (1), une clé d'API de device (1) et un webhook (1).
# Sans lui, les routes /greenhouses/1/... répondent 404 et ZAP ne les teste pas vraiment.
# Le jeton par défaut de app:dev-jwt:print (sub dev-exploitant-1, rôles exploitant,
# passerelle et actionneur, device_id 1) devient propriétaire des serres créées, et
# l'actionneur 1 est celui de son device_id.
# Usage : TOKEN=... ./scripts/seed-zap.sh   (base vide, API sur http://localhost:3000)
set -euo pipefail
: "${TOKEN:?Exporte un jeton de test dans TOKEN.}"
B="${API_URL:-http://localhost:3000}/v1"
call() { curl -sS -f -o /dev/null -X "$1" "$B$2" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d "$3"; }
call POST /greenhouses '{"name":"Serre Nord"}'
call POST /greenhouses '{"name":"Serre Sud"}'
call POST /greenhouses/1/sensors '{"type":"air_humidity","hardwareId":"HUM-01"}'
call POST /greenhouses/1/sensors '{"type":"air_temperature","hardwareId":"TMP-01"}'
call POST /greenhouses/1/actuators '{"hardwareId":"VALVE-01"}'
call POST /greenhouses/1/actuators '{"hardwareId":"VALVE-02"}'
call POST /greenhouses/1/measurements '{"measurements":[{"sensorId":1,"value":55.2,"measuredAt":"2026-10-25T10:00:00Z"},{"sensorId":2,"value":21.5,"measuredAt":"2026-10-25T10:00:30Z"}]}'
call PUT /greenhouses/1/humidity-setpoint '{"value":60}'
call POST /greenhouses/1/irrigation-commands '{"durationSeconds":120}'
# S12 : une clé d'API de device (1) et un webhook (1), cibles des routes /device-keys/{keyId} et
# /webhooks/{webhookId}. L'URL est une adresse IP publique littérale : aucune résolution DNS n'est requise.
call POST /greenhouses/1/device-keys '{"label":"Passerelle ZAP"}'
call POST /greenhouses/1/webhooks '{"url":"https://93.184.216.34/hook"}'
echo "Jeu de données ZAP créé."
