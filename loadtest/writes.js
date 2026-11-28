// Writes: editors recording decisions (with the letter queued for sending) and discussion messages.
// Target (§1.4): p95 < 300 ms; e-mails go out in the background and do not count.
import { check } from "k6";
import exec from "k6/execution";
import http from "k6/http";
import { BASE, readerHeaders, signIn } from "./common.js";

export const options = {
  scenarios: {
    decisions: {
      executor: "constant-arrival-rate",
      exec: "decide",
      rate: Number(__ENV.RATE || 5),
      timeUnit: "1s",
      duration: __ENV.DURATION || "1m",
      preAllocatedVUs: 10,
      maxVUs: 40,
    },
    messages: {
      executor: "constant-arrival-rate",
      exec: "discuss",
      rate: Number(__ENV.RATE || 5),
      timeUnit: "1s",
      duration: __ENV.DURATION || "1m",
      preAllocatedVUs: 10,
      maxVUs: 40,
    },
  },
  thresholds: {
    "http_req_duration{kind:write}": ["p(95)<300"],
    http_req_failed: ["rate<0.01"],
  },
};

let csrf = null;

function session() {
  if (!csrf) csrf = signIn(__ENV.EDITOR || "chief@example.org");
  return { headers: readerHeaders({ "Content-Type": "application/json", "X-CSRF-Token": csrf }), tags: { kind: "write" } };
}

export function setup() {
  const token = signIn(__ENV.EDITOR || "chief@example.org");
  const headers = readerHeaders({ "Content-Type": "application/json", "X-CSRF-Token": token });
  const fresh = http.get(`${BASE}/api/v1/submissions/editorial?limit=200&stage=submission&q=LOAD`, { headers });
  const ids = fresh.json("items").map((s) => s.id);
  // One discussion to write in.
  const me = http.get(`${BASE}/api/v1/me`, { headers }).json("user.id");
  const discussion = http.post(
    `${BASE}/api/v1/submissions/${ids[0]}/discussions`,
    JSON.stringify({ subject: "Load test", message: "Start.", participant_ids: [me] }),
    { headers },
  );
  if (discussion.status !== 201) throw new Error(`discussion: ${discussion.status} ${discussion.body}`);
  return { ids: ids.slice(1), submission: ids[0], discussion: discussion.json("id") };
}

export function decide(data) {
  // Each iteration declines a different new manuscript (desk decision with its letter).
  const id = data.ids[exec.scenario.iterationInTest % data.ids.length];
  const response = http.post(
    `${BASE}/api/v1/submissions/${id}/decisions`,
    JSON.stringify({ decision: "decline", letter: { send: false } }),
    session(),
  );
  check(response, { "decision recorded": (r) => r.status === 201 || r.status === 409 });
}

export function discuss(data) {
  const response = http.post(
    `${BASE}/api/v1/submissions/${data.submission}/discussions/${data.discussion}/messages`,
    JSON.stringify({ body: `Message ${exec.scenario.iterationInTest}` }),
    session(),
  );
  check(response, { "message posted": (r) => r.status === 201 });
}
