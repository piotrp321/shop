import { TruckIcon } from "lucide-react";
import { InfoPageView, infoPageMetadata } from "@/legal/InfoPageView";

export const generateMetadata = () => infoPageMetadata("dostawa-i-platnosci");

/** The text of the page is the content of the API (docs/features/content/spec.md); the icon and the label are the code's. */
export default function Page() {
  return <InfoPageView slug="dostawa-i-platnosci" icon={TruckIcon} label="Obsługa klienta" />;
}
