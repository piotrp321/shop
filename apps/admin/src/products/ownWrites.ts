import { ref } from "vue";

/** What the staff member changed in a product and the version the API answered with. */
export interface OwnWrite {
  id: string;
  version: number;
  /** When the write was answered (ms since the epoch); the list waits for the index from then. */
  at: number;
}

const writes = ref<OwnWrite[]>([]);

/**
 * The products this panel wrote (create, save, publish, withdraw) and has not yet seen in the list
 * (docs/features/admin-queries/spec.md, D12). The list reads the search index, which takes the write a moment after the
 * database has it; the form records the version of its own write here and the list view waits for the index to have it,
 * then refreshes. Only the newest version of a product is kept: the document with it holds the earlier writes as well.
 * The state is the panel's, in memory: one shared list, not part of any form or list, because the form and the list are
 * different views.
 */
export const ownWrites = {
  list: writes,

  record(id: string, version: number, at: number = Date.now()): void {
    writes.value = [...writes.value.filter((write) => write.id !== id), { id, version, at }];
  },

  /** Forgets the write of the product, unless a newer one has been recorded since (`version`: the one that was confirmed). */
  forget(id: string, version?: number): void {
    writes.value = writes.value.filter((write) => write.id !== id || (version !== undefined && write.version > version));
  },

  clear(): void {
    writes.value = [];
  },
};
