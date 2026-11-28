// The editorial office at work: the queue, manuscripts and their workflow pages.
// Target (§1.4): reads through the workspace API, p95 < 150 ms.
import { check, sleep } from "k6";
import http from "k6/http";
import { BASE, pick, readerHeaders, signIn } from "./common.js";

export const options = {
  scenarios: {
    editors: {
      executor: "constant-vus",
      vus: Number(__ENV.VUS || 20),
      duration: __ENV.DURATION || "1m",
    },
  },
  thresholds: {
    "http_req_duration{kind:read}": ["p(95)<150"],
    http_req_failed: ["rate<0.01"],
  },
};

let signedIn = false;
let ids = [];

export default function () {
  if (!signedIn) {
    signIn(__ENV.EDITOR || "chief@example.org");
    signedIn = true;
    const queue = http.get(`${BASE}/api/v1/submissions/editorial?limit=200`, { headers: readerHeaders() });
    ids = queue.json("items").map((s) => s.id);
  }
  const params = { headers: readerHeaders(), tags: { kind: "read" } };
  const stage = pick(["", "&stage=review", "&stage=submission", "&q=soil"]);
  const queue = http.get(`${BASE}/api/v1/submissions/editorial?limit=50${stage}`, params);
  check(queue, { "queue 200": (r) => r.status === 200 });
  const id = pick(ids);
  check(http.get(`${BASE}/api/v1/submissions/${id}`, params), { "manuscript 200": (r) => r.status === 200 });
  check(http.get(`${BASE}/api/v1/submissions/${id}/workflow`, params), { "workflow 200": (r) => r.status === 200 });
  sleep(Math.random()); // an editor reads before clicking on
}
