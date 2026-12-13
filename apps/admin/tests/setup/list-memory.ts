import { beforeEach } from "vitest";
import { resetListMemory } from "@/composables/listMemory";

// The memory of the lists lives in the module, for the whole tab: every test starts without a list it could return to.
beforeEach(() => {
  resetListMemory();
});
