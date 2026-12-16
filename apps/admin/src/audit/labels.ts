/**
 * The Polish names of the types of resources and of the actions of the audit trail (docs/features/audit-log/spec.md),
 * collected from the `*Audit` classes of the API modules. A value the panel does not know (a module that comes later) is
 * shown as the API sent it.
 */

/** The types of resources a change is recorded for, in the order of the filter. */
export const RESOURCE_TYPES: Record<string, string> = {
  product: "Produkt",
  category: "Kategoria",
  filterable_parameter: "Parametr filtrowania",
  review: "Opinia",
  order: "Zamówienie",
  return_request: "Zgłoszenie zwrotu",
  invoice: "Faktura",
  payment_refund: "Zwrot płatności",
  promotion: "Promocja",
  discount_code: "Kod rabatowy",
  variant_price: "Cena wariantu",
  warehouse: "Magazyn",
  variant_stock: "Stan wariantu",
  stock_transfer: "Przesunięcie magazynowe",
  delivery_method: "Metoda dostawy",
  shop_settings: "Ustawienia sklepu",
  banner: "Baner",
  home_section: "Sekcja strony głównej",
  featured_categories: "Wyróżnione kategorie",
  info_page: "Strona informacyjna",
  role: "Rola",
  staff: "Pracownik",
  login_settings: "Ustawienia logowania",
  export: "Eksport",
  import: "Import",
};

/** The actions: the three of every resource and the operations of the domain. */
export const ACTIONS: Record<string, string> = {
  created: "Utworzono",
  updated: "Zmieniono",
  deleted: "Usunięto",
  published: "Opublikowano",
  unpublished: "Wycofano z publikacji",
  moved: "Przeniesiono",
  approved: "Zatwierdzono",
  rejected: "Odrzucono",
  accepted: "Przyjęto",
  note_added: "Dodano notatkę",
  status_changed: "Zmieniono status",
  refund_completed: "Wykonano zwrot",
  return_restocked: "Przyjęto zwrot na stan",
  buyer_corrected: "Poprawiono dane nabywcy",
  ksef_retried: "Ponowiono wysyłkę do KSeF",
  sent_again: "Wysłano ponownie",
  received: "Przyjęto na stan",
  corrected: "Skorygowano stan",
  downloaded: "Pobrano",
  cancelled: "Anulowano",
  uploaded: "Wgrano plik",
  completed: "Zakończono",
  role_created: "Utworzono rolę",
  role_changed: "Zmieniono rolę",
  role_deleted: "Usunięto rolę",
  member_added: "Dodano do roli",
  member_removed: "Usunięto z roli",
  access_changed: "Zmieniono dostęp",
  totp_reset: "Zresetowano TOTP",
  totp_exemption_granted: "Przyznano zwolnienie z TOTP",
  totp_exemption_revoked: "Odebrano zwolnienie z TOTP",
};

/** The name of a type of resource; a type the panel does not know is shown as it came. */
export const resourceTypeLabel = (type: string): string => (Object.hasOwn(RESOURCE_TYPES, type) ? RESOURCE_TYPES[type]! : type);

/** The name of an action; an action the panel does not know is shown as it came. */
export const actionLabel = (action: string): string => (Object.hasOwn(ACTIONS, action) ? ACTIONS[action]! : action);
