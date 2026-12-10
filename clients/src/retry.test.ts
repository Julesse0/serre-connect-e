import assert from "node:assert/strict";
import test from "node:test";
import { createResilientFetch } from "./resilient-fetch.js";

test("retries 503 twice, then returns the successful response", async () => {
  let calls = 0;
  const delays: number[] = [];
  const logs: string[] = [];
  const fetch = createResilientFetch({
    fetchImplementation: async () => {
      calls += 1;
      return calls < 3
        ? new Response("", { status: 503 })
        : new Response("ok", { status: 200 });
    },
    sleep: async (delay) => { delays.push(delay); },
    random: () => 0.5,
    log: (message) => logs.push(message),
  });

  const response = await fetch("http://example.test");

  assert.equal(response.status, 200);
  assert.equal(calls, 3);
  assert.deepEqual(delays, [100, 200]);
  assert.equal(logs.length, 2);
});

test("honors Retry-After on 429", async () => {
  const delays: number[] = [];
  let calls = 0;
  const fetch = createResilientFetch({
    fetchImplementation: async () => {
      calls += 1;
      return calls === 1
        ? new Response("", { status: 429, headers: { "Retry-After": "2" } })
        : new Response("ok", { status: 200 });
    },
    sleep: async (delay) => { delays.push(delay); },
  });

  assert.equal((await fetch("http://example.test")).status, 200);
  assert.deepEqual(delays, [2000]);
});

test("does not retry permanent client errors", async () => {
  let calls = 0;
  const fetch = createResilientFetch({
    fetchImplementation: async () => {
      calls += 1;
      return new Response("", { status: 409 });
    },
    sleep: async () => { throw new Error("unexpected retry"); },
  });

  assert.equal((await fetch("http://example.test")).status, 409);
  assert.equal(calls, 1);
});

test("does not retry non-idempotent creation without a documented key", async () => {
  let calls = 0;
  const logs: string[] = [];
  const fetch = createResilientFetch({
    fetchImplementation: async () => {
      calls += 1;
      return new Response("", { status: 503 });
    },
    log: (message) => logs.push(message),
  });

  assert.equal((await fetch("http://example.test", { method: "POST" })).status, 503);
  assert.equal(calls, 1);
  assert.match(logs[0], /no Idempotency-Key/);
});

test("reuses an idempotency key when the caller provides one", async () => {
  let calls = 0;
  const keys: string[] = [];
  const fetch = createResilientFetch({
    fetchImplementation: async (_input, init) => {
      calls += 1;
      keys.push(new Headers(init?.headers).get("Idempotency-Key") ?? "");
      return calls === 1
        ? new Response("", { status: 503 })
        : new Response("ok", { status: 200 });
    },
    sleep: async () => {},
  });

  assert.equal((await fetch("http://example.test", {
    method: "POST",
    headers: { "Idempotency-Key": "operation-uuid" },
  })).status, 200);
  assert.equal(calls, 2);
  assert.deepEqual(keys, ["operation-uuid", "operation-uuid"]);
});

test("retries network errors on safe methods", async () => {
  let calls = 0;
  const fetch = createResilientFetch({
    fetchImplementation: async () => {
      calls += 1;
      if (calls === 1) {
        throw new TypeError("network unavailable");
      }
      return new Response("ok", { status: 200 });
    },
    sleep: async () => {},
  });

  assert.equal((await fetch("http://example.test")).status, 200);
  assert.equal(calls, 2);
});
