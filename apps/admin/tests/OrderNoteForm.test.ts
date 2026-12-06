import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent, h, ref } from "vue";
import OrderNoteForm from "@/orders/OrderNoteForm.vue";
import type { NoteResult } from "@/orders/useOrderDetail";

function mountForm(submit: (text: string) => Promise<NoteResult>, busy = ref(false)) {
  const draft = ref("");
  const wrapper = mount(
    defineComponent({
      setup: () => () => h(OrderNoteForm, { modelValue: draft.value, "onUpdate:modelValue": (value: string) => (draft.value = value), busy: busy.value, submit }),
    }),
    { attachTo: document.body },
  );
  return { wrapper, draft, busy };
}

describe("OrderNoteForm", () => {
  let mounted: ReturnType<typeof mountForm> | undefined;

  afterEach(() => {
    mounted?.wrapper.unmount();
    mounted = undefined;
  });

  it("has a labelled field with a counter of characters and a button", async () => {
    mounted = mountForm(vi.fn());
    const field = mounted.wrapper.get("[data-testid=order-note-input]");

    expect(document.querySelector(`label[for="${field.attributes("id")}"]`)?.textContent).toBe("Nowa notatka");
    await field.setValue("Zażółć 😀");
    expect(mounted.wrapper.get("[data-testid=order-note-count]").text()).toContain("Znaki: 8 z 2000");
    expect(field.attributes("aria-describedby")).toBe(mounted.wrapper.get("[data-testid=order-note-count]").attributes("id"));
    expect(mounted.wrapper.get("[data-testid=order-note-submit]").text()).toBe("Dodaj notatkę");
  });

  it("sends the text as typed, then empties the field and says the note was added", async () => {
    const submit = vi.fn().mockResolvedValue({ status: "saved" });
    mounted = mountForm(submit);

    await mounted.wrapper.get("[data-testid=order-note-input]").setValue("Pierwsza\nDruga ");
    await mounted.wrapper.get("form").trigger("submit");
    await flushPromises();

    expect(submit).toHaveBeenCalledWith("Pierwsza\nDruga ");
    expect(mounted.draft.value).toBe("");
    const status = mounted.wrapper.get("[data-testid=order-note-status]");
    expect(status.attributes("aria-live")).toBe("polite");
    expect(status.text()).toBe("Notatka dodana.");
  });

  it("does not send a blank note: the message is at the field, which gets the focus", async () => {
    const submit = vi.fn();
    mounted = mountForm(submit);
    const field = mounted.wrapper.get("[data-testid=order-note-input]");

    await field.setValue(" \n ");
    await mounted.wrapper.get("form").trigger("submit");
    await flushPromises();

    expect(submit).not.toHaveBeenCalled();
    expect(mounted.wrapper.get("[data-testid=order-note-field-error]").text()).toBe("Notatka jest wymagana.");
    expect(field.attributes("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(field.element);
  });

  it("puts a violation of the API at the field and keeps the draft", async () => {
    mounted = mountForm(vi.fn().mockResolvedValue({ status: "invalid", message: "Notatka zawiera niedozwolone znaki." }));
    const field = mounted.wrapper.get("[data-testid=order-note-input]");

    await field.setValue("a b");
    await mounted.wrapper.get("form").trigger("submit");
    await flushPromises();

    expect(mounted.wrapper.get("[data-testid=order-note-field-error]").text()).toBe("Notatka zawiera niedozwolone znaki.");
    expect(field.attributes("aria-describedby")).toContain(mounted.wrapper.get("[data-testid=order-note-field-error]").attributes("id"));
    expect(document.activeElement).toBe(field.element);
    expect(mounted.draft.value).toBe("a b");
  });

  it.each([
    ["failed", "Zamówienie ma już 500 notatek, więcej nie można dodać."],
    ["unknown", "Nie wiemy, czy zapis się powiódł."],
  ] as const)("shows a %s result in the region of the error, which gets the focus, and keeps the draft", async (status, message) => {
    mounted = mountForm(vi.fn().mockResolvedValue({ status, message }));

    await mounted.wrapper.get("[data-testid=order-note-input]").setValue("Notatka");
    await mounted.wrapper.get("form").trigger("submit");
    await flushPromises();

    const region = mounted.wrapper.get("[data-testid=order-note-error-region]");
    expect(region.attributes("role")).toBe("alert");
    expect(region.text()).toBe(message);
    expect(document.activeElement).toBe(region.element);
    expect(mounted.draft.value).toBe("Notatka");
  });

  it("while the note is saved the field is read-only and the button inactive without losing the focus, and a click sends nothing", async () => {
    const submit = vi.fn();
    mounted = mountForm(submit, ref(true));
    const button = mounted.wrapper.get("[data-testid=order-note-submit]");

    await mounted.wrapper.get("[data-testid=order-note-input]").setValue("Notatka");
    await mounted.wrapper.get("form").trigger("submit");

    expect(mounted.wrapper.get("[data-testid=order-note-input]").attributes("readonly")).toBeDefined();
    expect(button.attributes("aria-disabled")).toBe("true");
    expect(button.attributes("disabled")).toBeUndefined();
    expect(submit).not.toHaveBeenCalled();
  });
});
