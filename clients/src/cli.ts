import { baseUrl, client } from "./client.js";

interface Problem {
  title?: string;
  detail?: string;
  status?: number;
  erreurs?: Array<{ champ: string; message: string }>;
}

function printProblem(status: number, error: unknown): void {
  const problem = typeof error === "object" && error !== null ? error as Problem : {};
  console.error(`Erreur HTTP ${status} — ${problem.title ?? "Erreur inconnue"}`);
  if (problem.detail) {
    console.error(problem.detail);
  }
  for (const fieldError of problem.erreurs ?? []) {
    console.error(`- ${fieldError.champ}: ${fieldError.message}`);
  }
}

function reportFailure(status: number, error: unknown): void {
  printProblem(status, error);
  process.exitCode = 1;
}

async function stations(cursor?: string): Promise<void> {
  const result = await client.GET("/stations", {
    params: { query: { limite: 20, ...(cursor ? { curseur: cursor } : {}) } },
  });
  if (!result.response.ok) {
    reportFailure(result.response.status, result.error);
    return;
  }
  if (!result.data) {
    throw new Error("La réponse stations est vide malgré un statut de succès.");
  }

  console.log("Stations :");
  for (const station of result.data.donnees) {
    console.log(`- ${station.nom} (${station.id}) — ${station.statut}`);
  }
  console.log(`Page terminée. Suivant : ${result.data.suivant ?? "aucun"}`);
}

async function seuils(cursor?: string): Promise<void> {
  const result = await client.GET("/seuils", {
    params: { query: { limite: 20, ...(cursor ? { curseur: cursor } : {}) } },
  });
  if (!result.response.ok) {
    reportFailure(result.response.status, result.error);
    return;
  }
  if (!result.data) {
    throw new Error("La réponse seuils est vide malgré un statut de succès.");
  }

  console.log("Seuils réglementaires :");
  for (const threshold of result.data.donnees) {
    console.log(`- ${threshold.niveau} ${threshold.polluant}: ${threshold.valeurLimite} ${threshold.unite} (${threshold.id})`);
  }
  console.log(`Page terminée. Suivant : ${result.data.suivant ?? "aucun"}`);
}

async function createAlert(stationId: string, thresholdId: string, callbackUrl: string, mockError = false): Promise<void> {
  const result = await client.POST("/alertes", {
    headers: mockError ? { Prefer: "code=422" } : {},
    body: { stationId, seuilId: thresholdId, urlRappel: callbackUrl },
  });
  if (!result.response.ok) {
    reportFailure(result.response.status, result.error);
    return;
  }
  if (!result.data) {
    throw new Error("La réponse de création est vide malgré un statut de succès.");
  }

  console.log(`Alerte créée : ${result.data.id} (${result.data.statut})`);
  console.log(`URL de rappel : ${result.data.urlRappel}`);
  console.log("Le contrat partenaire ne déclare pas Idempotency-Key : cette création n'est pas rejouée automatiquement.");
}

function usage(): void {
  console.log(`Client AirQuality typé — base URL : ${baseUrl}

Commandes :
  npm run stations -- [curseur]                  Lister les stations (page de 20)
  npm run seuils -- [curseur]                    Lister les seuils réglementaires
  npm run creer-alerte -- <stationId> <seuilId> <urlHttps>
  npm run erreur-metier -- <stationId> <seuilId>  Déclencher le refus métier 422 (URL HTTP)
  npm run demo:retry                              Simuler deux 503 puis un succès

Variables :
  AIRQUALITY_BASE_URL  URL de Prism, ou URL de base de l'API partenaire
  AIRQUALITY_API_KEY   Clé développeur (X-API-Key)`);
}

async function main(): Promise<void> {
  const [command, ...args] = process.argv.slice(2);
  switch (command) {
    case "stations":
      await stations(args[0]);
      return;
    case "seuils":
      await seuils(args[0]);
      return;
    case "creer-alerte":
      if (args.length < 3) {
        usage();
        process.exitCode = 2;
        return;
      }
      await createAlert(args[0], args[1], args[2]);
      return;
    case "erreur-metier":
      if (args.length < 2) {
        usage();
        process.exitCode = 2;
        return;
      }
      await createAlert(args[0], args[1], "http://callback.example.test/alerte", true);
      return;
    default:
      usage();
      if (command) {
        process.exitCode = 2;
      }
  }
}

main().catch((error: unknown) => {
  console.error(error instanceof Error ? error.message : String(error));
  process.exitCode = 1;
});
