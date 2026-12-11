import react from "@vitejs/plugin-react";
import { defineConfig } from "vitest/config";

export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      "@": new URL("./src", import.meta.url).pathname,
      "next/font/local": new URL("./tests/stubs/next-font-local.ts", import.meta.url).pathname,
    },
  },
  test: {
    environment: "node",
    include: ["src/**/*.test.{ts,tsx}", "app/**/*.test.{ts,tsx}", "tests/**/*.test.{ts,tsx}"],
    // ESLint with the real project config on several fragments is slower than a unit test.
    testTimeout: 30_000,
    // The tests that call register() of instrumentation.ts start no metrics server on the port compose sets: test files
    // run in parallel and would race for it (process-metrics.test.ts starts its own on a free port).
    env: { STORE_METRICS_PORT: "" },
    // The browser build of @sentry/nextjs (src/observability/browser.test.ts) imports `next/router` without an
    // extension, which Node cannot resolve in a package without exports; Vite resolves it when it processes the build.
    server: { deps: { inline: [/@sentry\/nextjs\/build\/esm\/(index\.client\.js|client\/)/] } },
  },
});
