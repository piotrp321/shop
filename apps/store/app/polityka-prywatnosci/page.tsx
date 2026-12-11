import { ShieldCheckIcon } from "lucide-react";
import { InfoPageView, infoPageMetadata } from "@/legal/InfoPageView";

export const generateMetadata = () => infoPageMetadata("polityka-prywatnosci");

/** The text of the page is the content of the API (docs/features/content/spec.md); the icon and the label are the code's. */
export default function Page() {
  return <InfoPageView slug="polityka-prywatnosci" icon={ShieldCheckIcon} label="Informacje" />;
}
