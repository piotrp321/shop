import type { CategoryTreeNode } from "@/composables/useCategoryTree";

/** The names of the categories of the tree by id. */
export function categoryNames(nodes: CategoryTreeNode[]): Map<string, string> {
  const found = new Map<string, string>();
  const walk = (level: CategoryTreeNode[]) => {
    for (const node of level) {
      found.set(node.key, node.label);
      walk(node.children);
    }
  };
  walk(nodes);
  return found;
}
