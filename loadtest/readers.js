// Readers: the public API (through nginx and its microcache) and the journal site's pages.
// Targets (§1.4): article page TTFB < 100 ms (from a CDN in production; here from the origin),
// public API reads p95 < 150 ms.
import { check } from "k6";
import http from "k6/http";
import { BASE, pick, readerHeaders, SITE } from "./common.js";

const RATE = Number(__ENV.RATE || 100);

export const options = {
  scenarios: {
    api: {
      executor: "constant-arrival-rate",
      exec: "api",
      rate: RATE,
      timeUnit: "1s",
      duration: __ENV.DURATION || "1m",
      preAllocatedVUs: 50,
      maxVUs: 300,
    },
    site: {
      executor: "constant-arrival-rate",
      exec: "site",
      rate: Math.max(1, Math.round(RATE / 2)),
      timeUnit: "1s",
      duration: __ENV.DURATION || "1m",
      preAllocatedVUs: 50,
      maxVUs: 300,
    },
  },
  thresholds: {
    "http_req_duration{kind:api}": ["p(95)<150"],
    "http_req_waiting{kind:site}": ["p(95)<100"],
    http_req_failed: ["rate<0.01"],
  },
};

export function setup() {
  const slugs = [];
  let cursor = "";
  for (let page = 0; page < 10; page++) {
    const response = http.get(`${BASE}/public/v1/articles?limit=100${cursor ? `&cursor=${cursor}` : ""}`);
    slugs.push(...response.json("items").map((a) => a.slug));
    cursor = response.json("next_cursor");
    if (!cursor) break;
  }
  if (!slugs.length) throw new Error("No published articles: run seed.py first");
  const issues = http
    .get(`${BASE}/public/v1/issues?limit=100`)
    .json()
    .map((i) => i.id);
  return { slugs, issues };
}

export function api(data) {
  const roll = Math.random();
  let url;
  if (roll < 0.6) url = `${BASE}/public/v1/articles/${pick(data.slugs)}`;
  else if (roll < 0.7) url = `${BASE}/public/v1/issues/current`;
  else if (roll < 0.75) url = `${BASE}/public/v1/issues/${pick(data.issues)}`;
  else if (roll < 0.9)
    url = `${BASE}/public/v1/search?q=${encodeURIComponent(pick(["soil carbon", "irrigation", "drought", "pasture model"]))}`;
  else url = `${BASE}/public/v1/articles?limit=20`;
  const response = http.get(url, { headers: readerHeaders(), tags: { kind: "api" } });
  check(response, { "api 200": (r) => r.status === 200 });
}

export function site(data) {
  const url =
    Math.random() < 0.7 ? `${SITE}/articles/${pick(data.slugs)}` : pick([`${SITE}/`, `${SITE}/issues`]);
  const response = http.get(url, { headers: readerHeaders(), tags: { kind: "site" } });
  check(response, { "site 200": (r) => r.status === 200 });
}
