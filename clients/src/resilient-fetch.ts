export interface RetryOptions {
  timeoutMs?: number;
  maxRetries?: number;
  baseDelayMs?: number;
  maxDelayMs?: number;
  fetchImplementation?: typeof fetch;
  sleep?: (milliseconds: number) => Promise<void>;
  random?: () => number;
  log?: (message: string) => void;
}

const RETRYABLE_STATUSES = new Set([429, 502, 503, 504]);
const SAFE_METHODS = new Set(["GET", "HEAD", "OPTIONS", "PUT", "DELETE"]);

function retryAfterMilliseconds(response: Response, now: number): number | undefined {
  const value = response.headers.get("Retry-After");
  if (value === null) {
    return undefined;
  }

  const seconds = Number(value);
  if (Number.isFinite(seconds) && seconds >= 0) {
    return seconds * 1000;
  }

  const date = Date.parse(value);
  return Number.isNaN(date) ? undefined : Math.max(0, date - now);
}

function retryableNetworkError(error: unknown): boolean {
  return error instanceof TypeError
    || (error instanceof Error && (error.name === "AbortError" || error.name === "TimeoutError"));
}

function requestMethod(input: RequestInfo | URL, init?: RequestInit): string {
  if (init?.method) {
    return init.method.toUpperCase();
  }
  return input instanceof Request ? input.method.toUpperCase() : "GET";
}

function hasIdempotencyKey(input: RequestInfo | URL, init?: RequestInit): boolean {
  const headers = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined));
  return headers.has("Idempotency-Key");
}

export function createResilientFetch(options: RetryOptions = {}): typeof fetch {
  const {
    timeoutMs = 3000,
    maxRetries = 3,
    baseDelayMs = 200,
    maxDelayMs = 3000,
    fetchImplementation = fetch,
    sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds)),
    random = Math.random,
    log = (message) => console.info(message),
  } = options;

  return async (input, init) => {
    const method = requestMethod(input, init);
    const mayRetry = SAFE_METHODS.has(method) || hasIdempotencyKey(input, init);
    const parentSignal = init?.signal ?? (input instanceof Request ? input.signal : undefined);

    for (let retry = 0; ; retry += 1) {
      const controller = new AbortController();
      const forwardAbort = () => controller.abort(parentSignal?.reason);
      if (parentSignal?.aborted) {
        forwardAbort();
      } else {
        parentSignal?.addEventListener("abort", forwardAbort, { once: true });
      }

      const timeout = setTimeout(
        () => controller.abort(new DOMException(`Request timed out after ${timeoutMs} ms`, "TimeoutError")),
        timeoutMs,
      );

      let response: Response;
      try {
        const requestInput = input instanceof Request ? input.clone() : input;
        response = await fetchImplementation(requestInput, { ...init, signal: controller.signal });
      } catch (error) {
        clearTimeout(timeout);
        parentSignal?.removeEventListener("abort", forwardAbort);
        if (parentSignal?.aborted || !mayRetry || retry >= maxRetries || !retryableNetworkError(error)) {
          throw error;
        }

        const delay = Math.floor(random() * Math.min(maxDelayMs, baseDelayMs * 2 ** retry));
        log(`[retry] ${method} network error; retry ${retry + 1}/${maxRetries} in ${delay} ms`);
        await sleep(delay);
        continue;
      }

      clearTimeout(timeout);
      parentSignal?.removeEventListener("abort", forwardAbort);

      if (!RETRYABLE_STATUSES.has(response.status) || !mayRetry || retry >= maxRetries) {
        if (RETRYABLE_STATUSES.has(response.status) && !mayRetry) {
          log(`[retry] ${method} not retried: the contract has no Idempotency-Key for this operation`);
        }
        return response;
      }

      const retryAfter = retryAfterMilliseconds(response, Date.now());
      const backoff = Math.floor(random() * Math.min(maxDelayMs, baseDelayMs * 2 ** retry));
      const delay = retryAfter ?? backoff;
      log(`[retry] ${method} received HTTP ${response.status}; retry ${retry + 1}/${maxRetries} in ${delay} ms`);
      await response.body?.cancel();
      await sleep(delay);
    }
  };
}
