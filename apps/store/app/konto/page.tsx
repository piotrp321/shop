import { redirect } from "next/navigation";

/** „Moje konto” of the account breadcrumbs has no page of its own: the account starts with the orders. */
export default function Account() {
  redirect("/konto/zamowienia");
}
