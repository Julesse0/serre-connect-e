# Exploration d'API HTTP

Les quatre premières requêtes utilisent l'API publique [HTTPBin](https://httpbin.org). 
La cinquième utilise[Open-Meteo](https://open-meteo.com/), une API liée aux données météo 

## 1. GET avec paramètre de requête

```powershell
curl.exe -i "https://httpbin.org/get?serre=serre-01"
```

- **Statut : `200 OK`** : la requête est acceptée.
- **`Content-Type: application/json`** : le corps de la réponse est au format JSON.
- **`Content-Length`** : indique la taille du corps de la réponse en octets.

## 2. POST avec corps JSON

```powershell
curl.exe -i -X POST "https://httpbin.org/post" `
  -H "Content-Type: application/json" `
  -d '{"serre":"serre-01","humiditeSol":42}'
```

- **Statut : `200 OK`** : HTTPBin a reçu et traité la requête.
- **`Content-Type: application/json`** : la réponse est un document JSON.
- **`Content-Length`** : indique la taille du document JSON retourné.

## 3. Requête renvoyant une erreur 404

```powershell
curl.exe -i "https://httpbin.org/status/404"
```

- **Statut : `404 Not Found`** : la ressource demandée est inexistante.
- **`Content-Type`** : indique le format du corps éventuellement renvoyé pour l'erreur.
- **`Content-Length`** : indique la taille du corps de la réponse.


## 4. Requête avec un en-tête Accept différent

```powershell
curl.exe -i "https://httpbin.org/headers" `
  -H "Accept: text/plain"
```

- **Statut : `200 OK`** : HTTPBin répond correctement.
- **`Content-Type: application/json`** : HTTPBin renvoie tout de même du JSON.
- **`Content-Length`** : indique la taille de la réponse JSON.

## 5. API du domaine : météo

```powershell
curl.exe -i "https://api.open-meteo.com/v1/forecast?latitude=43.52&longitude=5.45&current=temperature_2m,relative_humidity_2m"
```

- **Statut : `200 OK`** si les coordonnées sont valides.
- **`Content-Type: application/json; charset=utf-8`** : les données météo sont au format JSON.
- **`Cache-Control`** : indique les règles de mise en cache de la réponse.
