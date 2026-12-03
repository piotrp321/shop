// TEMPORARY experiment: the Pages Router gets the same global CSS and fonts as app/layout.tsx.
import type { AppProps } from "next/app";
import { fontVariables } from "@/styles/fonts";
import "../app/globals.css";

export default function ExpApp({ Component, pageProps }: AppProps) {
  return (
    <div className={`${fontVariables} min-h-screen antialiased`}>
      <Component {...pageProps} />
    </div>
  );
}
