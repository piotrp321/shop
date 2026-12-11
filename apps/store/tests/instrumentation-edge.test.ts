import { existsSync, readFileSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { describe, expect, it } from "vitest";

/**
 * Next.js compiles `instrumentation.ts` for the Edge runtime too, and the dev server (Turbopack) does not drop the
 * modules it imports statically even when only the Node.js branch uses them: a Node built-in in that graph is a
 * compile error of the Edge instrumentation on every request. Node-only modules are loaded with `import()` inside
 * `process.env.NEXT_RUNTIME === "nodejs"`; everything imported statically, also transitively, imports no Node built-in.
 */

const ROOT = join(import.meta.dirname, "..");

// Static imports and re-exports, not `import type` and not `import()`.
const STATIC_IMPORT = /^\s*(?:import|export)\s+(?!type\b)(?:[^;]*?\s+from\s+)?["']([^"']+)["']/gm;

function resolveLocal(specifier: string, from: string): string | null {
  const base = specifier.startsWith("@/") ? join(ROOT, "src", specifier.slice(2)) : specifier.startsWith(".") ? join(dirname(from), specifier) : null;
  if (base === null) return null;
  const file = ["", ".ts", ".tsx", "/index.ts"].map((suffix) => base + suffix).find((path) => existsSync(path) && path.match(/\.tsx?$/));
  if (file === undefined) throw new Error(`cannot resolve ${specifier} from ${relative(ROOT, from)}`);
  return file;
}

/** The Node built-ins imported statically from the file and the local modules it imports statically. */
function nodeBuiltins(entry: string): string[] {
  const seen = new Set<string>();
  const found: string[] = [];
  const visit = (file: string) => {
    if (seen.has(file)) return;
    seen.add(file);
    for (const [, specifier] of readFileSync(file, "utf8").matchAll(STATIC_IMPORT)) {
      if (specifier.startsWith("node:")) found.push(`${relative(ROOT, file)}: ${specifier}`);
      const local = resolveLocal(specifier, file);
      if (local !== null) visit(local);
    }
  };
  visit(entry);
  return found;
}

describe("the static imports of instrumentation.ts", () => {
  it("import no Node built-in, so the Edge instrumentation compiles", () => {
    expect(nodeBuiltins(join(ROOT, "instrumentation.ts"))).toEqual([]);
  });

  it("would catch a Node built-in in the graph", () => {
    expect(nodeBuiltins(join(ROOT, "src/observability/process-metrics.ts"))).toContain("src/observability/process-metrics.ts: node:v8");
  });
});
