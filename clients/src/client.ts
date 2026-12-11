import createClient from "openapi-fetch";
import type { paths } from "./api.js";
import { createResilientFetch } from "./resilient-fetch.js";

const baseUrl = process.env.AIRQUALITY_BASE_URL ?? "http://127.0.0.1:4010";
const apiKey = process.env.AIRQUALITY_API_KEY;

export const client = createClient<paths>({
  baseUrl,
  fetch: createResilientFetch({ timeoutMs: 3000, maxRetries: 3 }),
  headers: apiKey ? { "X-API-Key": apiKey } : {},
});

export { baseUrl };
