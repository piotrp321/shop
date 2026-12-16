import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, problemType, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { OTHER_VERSION_MESSAGE, type ReadResult } from "@/composables/formRequests";
import { useFormSafety } from "@/composables/useFormSafety";

export type BackofficeOrder = components["schemas"]["BackofficeOrder"];
export type PickupPoint = components["schemas"]["PickupPointResponse"];

/** „Brak” only for an order without a pickup point: an order to a point needs the details for the invoice (spec E4). */
export type BillingChoice = "none" | "person" | "company";

/** What the staff member edits: text as typed. */
export interface OrderDetailsFormData {
  email: string;
  fullName: string;
  phone: string;
  street: string;
  postalCode: string;
  city: string;
  /** Another point chosen from the search, null: the point of the order stays. */
  pickupPoint: PickupPoint | null;
  billingType: BillingChoice;
  billingName: string;
  billingNip: string;
  billingStreet: string;
  billingPostalCode: string;
  billingCity: string;
}

export interface OrderDetailsFormOptions {
  orderId: () => string;
  /** Called after a save succeeded, so that the view can go back to the order. */
  onSaved: () => void;
  /** Called with „Wcześniejszy zapis został wykonany.” when a save the staff member left behind turns out to be a success. */
  onLateSaved?: (message: string) => void;
}

export type ActionResult = "success" | "failure" | null;

interface Billing {
  type: "person" | "company";
  name: string;
  nip: string | null;
  street: string;
  postalCode: string;
  city: string;
}

interface Body {
  email: string;
  fullName: string;
  phone: string;
  street: string | null;
  postalCode: string | null;
  city: string | null;
  pickupPointId: string | null;
  billingDetails: Billing | null;
}

/** What two states of the form are compared by: the point by its code, so the point of the order and a chosen one meet. */
interface Compared extends Omit<Body, "pickupPointId"> {
  pickupPoint: string | null;
}

export const SAVED_MESSAGE = "Zapisano dane zamówienia.";
export const MODIFIED_MESSAGE = "Zamówienie zostało w międzyczasie zmienione. Twoje zmiany zostają w formularzu.";

const FIELD_ROOTS = new Set(["email", "fullName", "phone", "street", "postalCode", "city", "pickupPointId", "billingDetails"]);

function emptyForm(): OrderDetailsFormData {
  return {
    email: "",
    fullName: "",
    phone: "",
    street: "",
    postalCode: "",
    city: "",
    pickupPoint: null,
    billingType: "none",
    billingName: "",
    billingNip: "",
    billingStreet: "",
    billingPostalCode: "",
    billingCity: "",
  };
}

function fromView(order: BackofficeOrder): OrderDetailsFormData {
  const billing = order.billingDetails;
  return {
    email: order.email,
    fullName: order.fullName,
    phone: order.phone,
    street: order.shippingAddress?.street ?? "",
    postalCode: order.shippingAddress?.postalCode ?? "",
    city: order.shippingAddress?.city ?? "",
    pickupPoint: null,
    billingType: billing?.type ?? "none",
    billingName: billing?.name ?? "",
    billingNip: billing?.nip ?? "",
    billingStreet: billing?.street ?? "",
    billingPostalCode: billing?.postalCode ?? "",
    billingCity: billing?.city ?? "",
  };
}

/** The request for `typed` on `order`: the address only for an order without a point, the point only for one with it. */
function buildBody(typed: OrderDetailsFormData, order: BackofficeOrder): Body {
  const toPoint = order.pickupPoint !== null;
  return {
    email: typed.email,
    fullName: typed.fullName,
    phone: typed.phone,
    street: toPoint ? null : typed.street,
    postalCode: toPoint ? null : typed.postalCode,
    city: toPoint ? null : typed.city,
    pickupPointId: toPoint ? (typed.pickupPoint?.id ?? null) : null,
    billingDetails:
      typed.billingType === "none"
        ? null
        : {
            type: typed.billingType,
            name: typed.billingName,
            nip: typed.billingType === "company" ? typed.billingNip : null,
            street: typed.billingStreet,
            postalCode: typed.billingPostalCode,
            city: typed.billingCity,
          },
  };
}

/**
 * The request as the API stores it, for the comparison with the order it serves after a save of unknown result: the API
 * trims the texts, keeps the phone as +48 and 9 digits and the NIP as 10 digits (the rules stay the API's: a value it
 * refuses compares as typed and never matches).
 */
function compared(typed: OrderDetailsFormData, order: BackofficeOrder): Compared {
  const body = buildBody(typed, order);
  const digits = (text: string): string => text.replace(/[\s-]/g, "");
  const phone = digits(typed.phone.trim());
  const trimmed = (text: string | null): string | null => (text === null ? null : text.trim());
  return {
    email: body.email.trim(),
    fullName: body.fullName.trim(),
    phone: /^(\+48)?\d{9}$/.test(phone) ? `+48${phone.slice(-9)}` : typed.phone,
    street: trimmed(body.street),
    postalCode: trimmed(body.postalCode),
    city: trimmed(body.city),
    pickupPoint: order.pickupPoint === null ? null : (typed.pickupPoint?.code ?? order.pickupPoint.code),
    billingDetails:
      body.billingDetails === null
        ? null
        : {
            ...body.billingDetails,
            name: body.billingDetails.name.trim(),
            nip: body.billingDetails.nip === null ? null : digits(body.billingDetails.nip),
            street: body.billingDetails.street.trim(),
            postalCode: body.billingDetails.postalCode.trim(),
            city: body.billingDetails.city.trim(),
          },
  };
}

/**
 * The form of the details of an order (docs/features/order-edit/spec.md, „Panel”): the contact, the shipping address of
 * a courier order or the pickup point of an order to a point, and the details for the invoice. It loads the order, saves
 * with the version it shows and puts the answers of the API at the fields they name; every rule of the values is the
 * API's. A 409 of another version keeps the draft and offers the order as the API has it (`safety.offerRestore`); a 409
 * of an order whose details can no longer change (shipped, cancelled, without its personal data) shows the message of the
 * API. The draft is only changed by the staff member; a save is run by `safety` (`useFormSafety`), which locks the fields
 * until its answer and treats no answer in 10 s, an error before the answer and a 5xx as an unknown result.
 */
export function useOrderDetailsForm(options: OrderDetailsFormOptions) {
  const form = ref<OrderDetailsFormData>(emptyForm());
  const view = ref<BackofficeOrder | null>(null);
  const baseline = ref(JSON.stringify(emptyForm()));
  const loaded = ref(false);
  const loadError = ref<string | null>(null);
  const message = ref<string | null>(null);
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  /** The last save was refused because the details of the order can no longer change: the way back to the order is offered. */
  const closed = ref(false);

  let latest = 0;

  const safety = useFormSafety<BackofficeOrder, Compared>({
    id: () => view.value?.orderId ?? options.orderId(),
    read: fetchOrder,
    version: () => view.value?.version ?? null,
    draftRequest: () => (view.value === null ? null : compared(form.value, view.value)),
    draftState: () => form.value,
    servedRequest: (served) => compared(fromView(served), served),
    adopt: (served) => {
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy dane zamówienia zostały zapisane.", ownNote: "Możliwe, że zapisał je Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => JSON.stringify(form.value) !== baseline.value);
  const canSave = computed(() => !busy.value && !safety.reading.value && loaded.value && view.value !== null && dirty.value);
  /** Whether the order goes to a pickup point: then it has a point instead of an address and always the details for the invoice. */
  const toPoint = computed(() => view.value?.pickupPoint != null);

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function addFieldError(path: string, title: string): void {
    fieldErrors.value = { ...fieldErrors.value, [path]: [...(fieldErrors.value[path] ?? []), title] };
  }

  function clearFeedback(): void {
    closed.value = false;
    message.value = null;
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(order: BackofficeOrder): void {
    form.value = fromView(order);
    view.value = order;
    baseline.value = JSON.stringify(form.value);
  }

  async function fetchOrder(id: string): Promise<ReadResult<BackofficeOrder>> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders/{orderId}", { params: { path: { orderId: id } } });
      return result.data ? { data: result.data } : { status: result.response.status };
    } catch {
      return null;
    }
  }

  async function load(id: string): Promise<void> {
    const request = ++latest;
    loadError.value = null;
    const result = await fetchOrder(id);
    if (request !== latest) {
      return;
    }
    if (result !== null && "data" in result) {
      apply(result.data);
      loaded.value = true;
    } else if (result === null) {
      loadError.value = "Nie udało się pobrać zamówienia. Sprawdź połączenie z API.";
    } else if (result.status === 404) {
      loadError.value = "To zamówienie nie istnieje.";
    } else if (result.status === 403) {
      loadError.value = "Nie masz dostępu do zamówień.";
    } else {
      loadError.value = `Nie udało się pobrać zamówienia (HTTP ${result.status}).`;
    }
  }

  function open(id: string): void {
    safety.reset();
    clearFeedback();
    loaded.value = false;
    view.value = null;
    void load(id);
  }

  onMounted(() => open(options.orderId()));
  onBeforeUnmount(() => {
    latest++;
    safety.dispose();
  });
  watch(
    () => options.orderId(),
    (id) => open(id),
  );

  /** Throws away the unsaved changes (true when a message about the server took the focus). */
  function discard(): boolean {
    const current = view.value;
    if (current === null || busy.value || locked.value) {
      return false;
    }
    form.value = fromView(current);
    clearFeedback();
    return safety.draftDiscarded();
  }

  function validationFailure(body: unknown, status: number): void {
    const { fields, message: other } = splitViolations(body, (path) => FIELD_ROOTS.has(path.split(".")[0] ?? path), `API odrzuciło dane (HTTP ${status}).`);
    for (const { propertyPath, title } of fields) {
      addFieldError(propertyPath, title);
    }
    if (other !== null) {
      error.value = other;
    }
  }

  /** Returns whether the staff member may ask for the order as the API has it (`safety.offerRestore`). */
  function failure(status: number, body: unknown): boolean {
    switch (status) {
      case 409:
        if (problemType(body) === "about:blank") {
          error.value = MODIFIED_MESSAGE;
          return true;
        }
        closed.value = problemType(body) === "order-details-not-changeable";
        error.value = problemDetail(body) ?? "Nie udało się zapisać danych zamówienia (HTTP 409).";
        return false;
      case 422:
        validationFailure(body, status);
        return false;
      case 403:
        error.value = "Nie masz uprawnień do edycji danych zamówienia.";
        return false;
      case 404:
        error.value = "To zamówienie już nie istnieje.";
        return false;
      default:
        error.value = `Nie udało się zapisać danych zamówienia (HTTP ${status}).`;
        return false;
    }
  }

  async function save(): Promise<ActionResult> {
    const current = view.value;
    if (!canSave.value || current === null) {
      return null;
    }
    clearFeedback();
    const body = buildBody(form.value, current);
    const result = await safety.write(
      () =>
        getApiClient().PUT("/api/v1/admin/orders/{orderId}/details", {
          params: { path: { orderId: current.orderId } },
          body: { ...body, version: current.version },
        }),
      {
        onSuccess: (saved) => {
          apply(saved);
          message.value = SAVED_MESSAGE;
          options.onSaved();
        },
        onRefused: (status, refusedBody) => {
          if (failure(status, refusedBody)) {
            safety.offerRestore(OTHER_VERSION_MESSAGE);
          }
        },
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, view, loaded, loadError, busy, locked, safety, dirty, canSave, toPoint, closed, message, error, errorsAt, save, discard };
}
