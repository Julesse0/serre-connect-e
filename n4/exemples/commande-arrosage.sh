#!/bin/sh
set -eu

curl -sS -o n4/exemples/arrosage-reponse.xml -w 'HTTP %{http_code}\n' \
  -X POST 'http://localhost:8000/ws/arrosage' \
  -H 'Content-Type: text/xml; charset=utf-8' \
  --data-binary @n4/exemples/arrosage-requete.xml
curl -sS -o n4/exemples/arrosage-reponse-invalide.xml -w 'HTTP %{http_code}\n' \
  -X POST 'http://localhost:8000/ws/arrosage' \
  -H 'Content-Type: text/xml; charset=utf-8' \
  --data-binary @n4/exemples/arrosage-requete-invalide.xml
