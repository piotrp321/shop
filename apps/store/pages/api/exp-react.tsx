// TEMPORARY experiment: plain React SSR (renderToString) of the same components, in the same server process.
import type { NextApiRequest, NextApiResponse } from "next";
import { renderToString } from "react-dom/server";
import { AppRouterContext } from "next/dist/shared/lib/app-router-context.shared-runtime";
import { PathnameContext, SearchParamsContext } from "next/dist/shared/lib/hooks-client-context.shared-runtime";
import { expData, ExpListing, ExpShell } from "@/exp/fixture";
import { fontVariables } from "@/styles/fonts";

const router = { back() {}, forward() {}, refresh() {}, push() {}, replace() {}, prefetch() {} } as never;

export default function handler(_req: NextApiRequest, res: NextApiResponse) {
  const data = expData();
  const html = renderToString(
    <AppRouterContext.Provider value={router}>
      <PathnameContext.Provider value="/c/bieganie">
        <SearchParamsContext.Provider value={new URLSearchParams() as never}>
          <html lang="pl" className={fontVariables}>
            <head>
              <meta charSet="utf-8" />
              <title>Bieganie</title>
            </head>
            <body className="min-h-screen antialiased">
              <ExpShell categories={data.tree}>
                <ExpListing data={data} />
              </ExpShell>
            </body>
          </html>
        </SearchParamsContext.Provider>
      </PathnameContext.Provider>
    </AppRouterContext.Provider>,
  );
  res.setHeader("Content-Type", "text/html; charset=utf-8");
  res.status(200).send("<!DOCTYPE html>" + html);
}
