# Contrat d'API (OpenAPI)

Le contrat de l'API est dans [`openapi.yaml`](../openapi.yaml) (OpenAPI 3.1).

## Lint

```bash
npx @stoplight/spectral-cli@6.15.0 lint openapi.yaml --fail-severity=hint
```

Les règles sont dans [`.spectral.yaml`](../.spectral.yaml) : `spectral:oas` plus kebab-case sur les chemins et réponses d'erreur en `application/problem+json` (RFC 9457).

## Documentation

Générée avec Redoc et publiée sur GitHub Pages par le workflow [`openapi.yml`](../.github/workflows/openapi.yml) à chaque push sur `main` (le lint doit passer).

Pour la générer en local :

```bash
npx @redocly/cli@1.34.5 build-docs openapi.yaml --output site/index.html
```
