import { InfoIcon } from "lucide-react";
import { InfoPageView, infoPageMetadata } from "@/legal/InfoPageView";

export const generateMetadata = () => infoPageMetadata("o-demo");

/** The text of the page is the content of the API (docs/features/content/spec.md); the icon and the label are the code's. */
export default function Page() {
  return <InfoPageView slug="o-demo" icon={InfoIcon} label="O nas" />;
}
