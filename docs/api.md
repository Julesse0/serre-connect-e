# Contrat d'API (OpenAPI)

Le contrat de l'API est dans [`openapi.yaml`](../openapi.yaml) (OpenAPI 3.1). Il traduit [`design.md`](design.md).

## Lint

```bash
npx @stoplight/spectral-cli@6.15.0 lint openapi.yaml --fail-severity=hint
```

Les règles sont dans [`.spectral.yaml`](../.spectral.yaml) : `spectral:oas` plus `operation-operationId`, kebab-case sur les chemins et réponses d'erreur en `application/problem+json` (RFC 9457).

## Documentation

Générée avec Redoc dans [`docs/index.html`](index.html) :

```bash
npx @redocly/cli@1.34.5 build-docs openapi.yaml -o docs/index.html
```

Elle peut aussi être publiée sur GitHub Pages par le workflow [`openapi.yml`](../.github/workflows/openapi.yml) après validation sur `main`. Le job de publication est opt-in : définissez la variable de dépôt `ENABLE_GITHUB_PAGES` à `true` dans Settings → Secrets and variables → Actions → Variables. GitHub Pages doit être activé et le plan doit autoriser la publication pour la visibilité du dépôt; sinon le job reste ignoré et le lint OpenAPI continue de s'exécuter.

## Mock

```bash
npx @stoplight/prism-cli@5.14.2 mock openapi.yaml   # http://127.0.0.1:4010
```

Prism sert les chemins sans le préfixe `/v1`. La collection Bruno (dossier `bruno/mock`, environnement `mock` avec `baseUrl = http://127.0.0.1:4010`) appelle trois opérations, dont une avec un corps invalide : Prism répond `422` en `application/problem+json`, avec le détail dans l'en-tête `sl-violations` (voir [`mock.png`](mock.png)).
