import Link from "next/link";
import { STORE_NAME } from "@/site";
import { LogoMark } from "./LogoMark";

/**
 * The brand of the header and the footer, as in the template: the sign in a blue tile with a 10 px radius and the
 * wordmark (21/700 below `lg`, 24/700 from it) beside it. A link to the home page, named by the word.
 */
export function Brand() {
  return (
    <Link href="/" prefetch={false} className="inline-flex shrink-0 items-center gap-2.5 text-[1.3125rem] leading-none font-bold tracking-tight text-foreground lg:text-2xl">
      <span aria-hidden="true" className="grid size-9 place-items-center rounded-md bg-primary lg:size-10">
        <LogoMark inverted className="h-5 w-auto lg:h-5.5" />
      </span>
      {STORE_NAME}
    </Link>
  );
}
