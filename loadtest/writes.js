// Writes: editors recording decisions (the letter to the author is queued for sending) and discussion messages.
// Target (§1.4): p95 < 300 ms; e-mails go out in the background and do not count.
import { check } from "k6";
import exec from "k6/execution";
import http from "k6/http";
import { asEditor, BASE, openSession } from "./common.js";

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

export function setup() {
  const session = openSession(__ENV.EDITOR || "chief@example.org");
  const { headers } = asEditor(session);
  // New manuscripts still waiting for a decision; each is declined once (seed.py adds more).
  const ids = [];
  let cursor = "";
  for (let page = 0; page < 20; page++) {
    const url = `${BASE}/api/v1/submissions/editorial?limit=200&stage=submission&status=queued&q=LOAD`;
    const fresh = http.get(cursor ? `${url}&cursor=${cursor}` : url, { headers });
    ids.push(...fresh.json("items").map((s) => s.id));
    cursor = fresh.json("next_cursor");
    if (!cursor) break;
  }
  const duration = __ENV.DURATION || "1m";
  const seconds = duration.endsWith("m") ? Number(duration.slice(0, -1)) * 60 : Number.parseInt(duration, 10);
  const needed = Number(__ENV.RATE || 5) * seconds;
  if (ids.length < needed) throw new Error(`Only ${ids.length} new manuscripts; run seed.py to add more`);
  // Discussions to write in, on other manuscripts: a few messages each, as in real work.
  const me = http.get(`${BASE}/api/v1/me`, { headers }).json("user.id");
  const discussions = [];
  for (const submission of ids.splice(0, 50)) {
    const created = http.post(
      `${BASE}/api/v1/submissions/${submission}/discussions`,
      JSON.stringify({ subject: "Load test", message: "Start.", participant_ids: [me] }),
      { headers },
    );
    if (created.status !== 201) throw new Error(`discussion: ${created.status} ${created.body}`);
    discussions.push({ submission, id: created.json("id") });
  }
  return { session, ids, discussions };
}

export function decide(data) {
  // Each iteration declines a different new manuscript (desk decision with its letter).
  const id = data.ids[exec.scenario.iterationInTest % data.ids.length];
  const response = http.post(
    `${BASE}/api/v1/submissions/${id}/decisions`,
    // No letter given: the template letter goes to the author through the job queue.
    JSON.stringify({ decision: "decline" }),
    asEditor(data.session, { kind: "write" }),
  );
  check(response, { "decision recorded": (r) => r.status === 201 || r.status === 409 });
}

export function discuss(data) {
  const discussion = data.discussions[exec.scenario.iterationInTest % data.discussions.length];
  const response = http.post(
    `${BASE}/api/v1/submissions/${discussion.submission}/discussions/${discussion.id}/messages`,
    JSON.stringify({ body: `Message ${exec.scenario.iterationInTest}` }),
    asEditor(data.session, { kind: "write" }),
  );
  check(response, { "message posted": (r) => r.status === 201 });
}
