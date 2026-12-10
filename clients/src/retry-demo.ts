import { createServer } from "node:http";
import createClient from "openapi-fetch";
import type { paths } from "./api.js";
import { createResilientFetch } from "./resilient-fetch.js";

const server = createServer((request, response) => {
  const state = server as typeof server & { failures?: number };
  state.failures ??= 0;

  if (request.method === "GET" && request.url?.startsWith("/stations") && state.failures < 2) {
    state.failures += 1;
    response.writeHead(503, {
      "Content-Type": "application/problem+json",
    });
    response.end(JSON.stringify({
      type: "https://api.airquality.example/problemes/indisponible",
      title: "Panne simulée",
      status: 503,
    }));
    return;
  }

  response.writeHead(200, { "Content-Type": "application/json" });
  response.end(JSON.stringify({ donnees: [], suivant: null }));
});

server.listen(0, "127.0.0.1", async () => {
  const address = server.address();
  if (!address || typeof address === "string") {
    throw new Error("Impossible de démarrer le serveur de panne simulée.");
  }

  const client = createClient<paths>({
    baseUrl: `http://127.0.0.1:${address.port}`,
    fetch: createResilientFetch({
      timeoutMs: 3000,
      maxRetries: 3,
      baseDelayMs: 100,
      random: () => 0.5,
    }),
  });

  try {
    const result = await client.GET("/stations", { params: { query: { limite: 20 } } });
    if (!result.response.ok) {
      throw new Error(`Le serveur de démonstration a répondu ${result.response.status}.`);
    }
    console.log("Succès final : réponse typée reçue après deux réponses 503.");
  } finally {
    server.close();
  }
});
