import type { ReactNode } from "react";
import { AccountLayout } from "@/account/AccountLayout";

export default function Account({ children }: { children: ReactNode }) {
  return <AccountLayout>{children}</AccountLayout>;
}
