import type { ReactNode } from "react";

// An address of the text: `http(s)://` up to a white space, or an e-mail. Nothing else becomes a link, so a `javascript:`
// or `data:` address stays text, and the text is never HTML (React escapes it).
const LINKABLE = /(https?:\/\/[^\s<>"]+)|([\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+)/gu;
// The punctuation of the sentence that follows an address is not a part of it.
const TRAILING = /[.,;:!?)\]}'”„»]+$/u;

export const LINK_CLASS = "font-medium text-link underline underline-offset-4 wrap-anywhere";

/** The text as nodes: the addresses and e-mails are links (`rel="noopener"`), the rest is text. */
export function linkify(text: string): ReactNode[] {
  const nodes: ReactNode[] = [];
  let last = 0;
  for (const match of text.matchAll(LINKABLE)) {
    const raw = match[0];
    const address = raw.replace(TRAILING, "");
    // A bare scheme without a host ("https://") is not an address.
    if (match[1] !== undefined && /^https?:\/\/$/i.test(address)) continue;
    if (match.index > last) nodes.push(text.slice(last, match.index));
    nodes.push(
      <a key={match.index} href={match[1] !== undefined ? address : `mailto:${address}`} rel="noopener" className={LINK_CLASS}>
        {address}
      </a>,
    );
    last = match.index + address.length;
  }
  if (last < text.length) nodes.push(text.slice(last));
  return nodes;
}

/** The paragraphs of a plain text: a blank line separates them (docs/features/content/spec.md, „Format tekstu bez HTML-a”). */
export function paragraphs(text: string): string[] {
  return text
    .split(/\r?\n[^\S\r\n]*\r?\n/)
    .map((paragraph) => paragraph.trim())
    .filter((paragraph) => paragraph !== "");
}

/** A plain text of the content as paragraphs with links; a single line break stays a line break. */
export function FormattedText({ text }: { text: string }) {
  return (
    <div className="flex flex-col gap-3">
      {paragraphs(text).map((paragraph, index) => (
        <p key={index} className="whitespace-pre-line">
          {linkify(paragraph)}
        </p>
      ))}
    </div>
  );
}
