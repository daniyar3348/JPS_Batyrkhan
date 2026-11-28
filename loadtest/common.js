// Shared helpers for the load scenarios. Addresses come from the environment:
//   BASE  the workspace and API through nginx (production: https://editorial.example.kz)
//   SITE  the journal site (production: https://journal.example.kz)
import http from "k6/http";

export const BASE = __ENV.BASE || "http://localhost:8080";
export const SITE = __ENV.SITE || "http://localhost:3000";
export const PASSWORD = __ENV.PASSWORD || "demo-password-2026";

/** Each virtual user looks like a different reader, so per-address rate limits behave as in real life. */
export function readerHeaders(extra = {}) {
  const vu = typeof __VU === "number" ? __VU : 0;
  return { "X-Real-IP": `10.77.${Math.floor(vu / 250) % 250}.${(vu % 250) + 1}`, ...extra };
}

export function pick(list) {
  return list[Math.floor(Math.random() * list.length)];
}

/** Sign in once per virtual user; the session cookie stays in the VU's cookie jar. */
export function signIn(email) {
  const response = http.post(`${BASE}/api/v1/auth/login`, JSON.stringify({ email, password: PASSWORD }), {
    headers: readerHeaders({ "Content-Type": "application/json" }),
    tags: { kind: "login" },
  });
  if (response.status !== 200) throw new Error(`sign-in failed for ${email}: ${response.status} ${response.body}`);
  return response.json("csrf_token");
}
