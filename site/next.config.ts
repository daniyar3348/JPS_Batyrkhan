import type { NextConfig } from "next";

const config: NextConfig = {
  // A self-contained server in .next/standalone, for a small Docker image.
  output: "standalone",
  // The monorepo root, so the standalone build includes the shared packages.
  outputFileTracingRoot: new URL("..", import.meta.url).pathname,
  transpilePackages: ["@jps/api-client"],
  poweredByHeader: false,
  reactStrictMode: true,
  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
          { key: "X-Frame-Options", value: "SAMEORIGIN" },
          { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
          {
            // Next.js puts its own inline scripts in pages, so scripts from this site and inline ones are
            // allowed; nothing is loaded from other sites, and the site cannot be framed or post forms elsewhere.
            key: "Content-Security-Policy",
            value: [
              "default-src 'self'",
              "script-src 'self' 'unsafe-inline'",
              "style-src 'self' 'unsafe-inline'",
              "img-src 'self' data:",
              "connect-src 'self'",
              "font-src 'self'",
              "object-src 'none'",
              "base-uri 'self'",
              "form-action 'self'",
              "frame-ancestors 'self'",
            ].join("; "),
          },
        ],
      },
    ];
  },
};

export default config;
