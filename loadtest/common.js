// Shared helpers for the load scenarios. Addresses come from the environment:
//   BASE  the workspace and API through nginx (production: https://editorial.example.kz)
//   SITE  the journal site (production: https://journal.example.kz)
import http from "k6/http";

export const BASE = __ENV.BASE || "http://localhost:8080";
export const SITE = __ENV.SITE || "http://localhost:3000";
export const PASSWORD = __ENV.PASSWORD || "demo-password-2026";

/** Requests come from many readers' addresses, so per-address rate limits behave as in real life. */
export function readerHeaders(extra = {}) {
  const n = Math.floor(Math.random() * 60000);
  return { "X-Real-IP": `10.77.${Math.floor(n / 250)}.${(n % 250) + 1}`, ...extra };
}

/** One address per virtual user: an editor at their desk. */
export function deskHeaders(extra = {}) {
  const vu = typeof __VU === "number" ? __VU : 0;
  return { "X-Real-IP": `10.88.${Math.floor(vu / 250) % 250}.${(vu % 250) + 1}`, ...extra };
}

export function pick(list) {
  return list[Math.floor(Math.random() * list.length)];
}

/**
 * Sign in once, in setup(), and share the session between the virtual users, like one editor's browser
 * tabs. Signing in costs about a tenth of a second of CPU on purpose (Argon2), and editors do it rarely;
 * a sign-in per virtual user would measure a login storm instead of the editorial office.
 */
export function openSession(email) {
  const response = http.post(`${BASE}/api/v1/auth/login`, JSON.stringify({ email, password: PASSWORD }), {
    headers: deskHeaders({ "Content-Type": "application/json" }),
    tags: { kind: "login" },
  });
  if (response.status !== 200)
    throw new Error(`sign-in failed for ${email}: ${response.status} ${response.body}`);
  if (response.json("two_factor_required"))
    throw new Error(`${email} uses two-factor sign-in; use a test account`);
  return { cookie: response.cookies.jps_session[0].value, csrf: response.json("csrf_token") };
}

/** Request parameters for a signed-in editor. */
export function asEditor(session, tags = {}) {
  return {
    headers: deskHeaders({
      Cookie: `jps_session=${session.cookie}`,
      "Content-Type": "application/json",
      "X-CSRF-Token": session.csrf,
    }),
    tags,
  };
}
