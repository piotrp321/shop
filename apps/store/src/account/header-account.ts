"use client";

import { createContext, useContext } from "react";
import type { AccountSessionResult } from "@/api/client";

/**
 * The account of the session as the header read it (`null` while loading): `HeaderSession` reads it with the summary of the
 * cart (`GET /api/cart/summary`), so that a page asks the store one route for both, and gives it to `AccountMenu`.
 */
const HeaderAccountContext = createContext<AccountSessionResult | null>(null);

export const HeaderAccount = HeaderAccountContext;

export const useHeaderAccount = () => useContext(HeaderAccountContext);
