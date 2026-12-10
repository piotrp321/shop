import { Fragment } from "react";
import type { components } from "@/api/schema";

type ProductParameter = components["schemas"]["ProductParameter"];

/**
 * The parts of a description: separated by an empty line (a line of white space counts as empty), without empty parts.
 * Each part is its lines: inside a part a single line end is a line break.
 */
function paragraphsOf(description: string): string[][] {
  return description
    .split(/\n\s*\n/)
    .map((part) => part.split("\n"))
    .filter((lines) => lines.some((line) => line.trim() !== ""));
}

/**
 * The „Opis” tab: the long description of the API as plain text, a paragraph for each part separated by an empty
 * line and a line break for a single line end. Markup is shown as typed (React escapes the text), never interpreted.
 * Nothing for a product without a description.
 */
export function ProductDescription({ description }: { description: string }) {
  const paragraphs = paragraphsOf(description);
  if (paragraphs.length === 0) {
    return null;
  }
  return (
    <div data-testid="product-description" className="flex max-w-prose flex-col gap-4 text-base leading-[1.7] text-soft-foreground break-words">
        {paragraphs.map((lines, index) => (
          <p key={index}>
            {lines.map((line, lineIndex) => (
              <Fragment key={lineIndex}>
                {lineIndex > 0 && <br />}
                {line}
              </Fragment>
            ))}
          </p>
        ))}
    </div>
  );
}

/**
 * The „Parametry” tab: a description list (name, value) in the order of the API. Nothing for a product without
 * parameters.
 */
export function ProductParameters({ parameters }: { parameters: ProductParameter[] }) {
  if (parameters.length === 0) {
    return null;
  }
  return (
    <dl data-testid="product-parameters" className="max-w-3xl border-y border-border text-ui leading-6">
        {parameters.map((parameter, index) => (
          <div key={index} className="flex justify-between gap-6 border-b border-border py-4 break-words last:border-b-0">
            {/* The name keeps its longest word whole (up to half the row), the value wraps: as the template. */}
            <dt className="max-w-1/2 text-soft-foreground">{parameter.name}</dt>
            <dd className="min-w-0 text-right font-semibold">{parameter.value}</dd>
          </div>
        ))}
    </dl>
  );
}
