import { FileTextIcon, InfoIcon, LifeBuoyIcon, PackageIcon, RotateCcwIcon, ShieldCheckIcon, TruckIcon } from "lucide-react";
import { InfoPageView, infoPageMetadata } from "@/legal/InfoPageView";
import { LinkCards } from "@/legal/LegalPage";

const LINKS = [
  { href: "/konto/zamowienia", title: "Moje zamówienia", text: "Stan zamówień złożonych na koncie.", icon: PackageIcon },
  { href: "/dostawa-i-platnosci", title: "Dostawa i płatności", text: "Jak działają dostawa i płatności demo.", icon: TruckIcon },
  { href: "/zwroty-i-reklamacje", title: "Zwroty i reklamacje", text: "Jak zgłosić zwrot albo reklamację zamówienia.", icon: RotateCcwIcon },
  { href: "/o-demo", title: "O demo", text: "Czym jest ten sklep i kto go prowadzi.", icon: InfoIcon },
  { href: "/regulamin", title: "Regulamin", text: "Zasady korzystania z serwisu demo.", icon: FileTextIcon },
  { href: "/polityka-prywatnosci", title: "Polityka prywatności", text: "Co dzieje się z wpisanymi danymi.", icon: ShieldCheckIcon },
];

export const generateMetadata = () => infoPageMetadata("kontakt");

/** The contact page: the text is the content of the API (docs/features/content/spec.md), the links to the other pages are the code's. */
export default function ContactPage() {
  return <InfoPageView slug="kontakt" icon={LifeBuoyIcon} label="Obsługa klienta" aside={<LinkCards label="Strony obsługi klienta" links={LINKS} />} />;
}
