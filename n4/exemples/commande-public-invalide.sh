#!/bin/sh
set -eu

curl -sS -X POST 'https://www.dataaccess.com/webservicesserver/NumberConversion.wso' \
  -H 'Content-Type: text/xml; charset=utf-8' \
  --data-binary @n4/exemples/public-requete-invalide.xml
