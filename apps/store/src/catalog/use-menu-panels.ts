"use client";

import { useRef, useState } from "react";
import { loadMenu } from "@/api/client";
import type { MenuCategory } from "./menu";

/** The levels 2 and 3 of the menu by department id, read from `GET /api/menu` when a menu opens first. */
export type MenuPanels = { status: "idle" | "loading" | "failed" } | { status: "ready"; byDepartment: Map<string, MenuCategory[]> };

const NO_CATEGORIES: MenuCategory[] = [];

/**
 * The levels 2 and 3 of the departments, for the departments panel and the menu drawer (each its own, as only one of them
 * is shown at a width): the page carries only the departments, and the first opening reads the rest once. One read at a time; a failed one is read again only by the
 * retry of the error.
 */
export function useMenuPanels() {
  const [panels, setPanels] = useState<MenuPanels>({ status: "idle" });
  const loading = useRef(false);

  const load = () => {
    if (loading.current) return;
    loading.current = true;
    setPanels({ status: "loading" });
    void loadMenu().then((tree) => {
      loading.current = false;
      setPanels(tree === null ? { status: "failed" } : { status: "ready", byDepartment: new Map(tree.map((department) => [department.id, department.children])) });
    });
  };

  return {
    panels,
    /** Reads the levels on the first opening. */
    loadOnce: () => {
      if (panels.status === "idle") load();
    },
    retry: load,
    subtreeOf: (departmentId: string) => (panels.status === "ready" ? (panels.byDepartment.get(departmentId) ?? NO_CATEGORIES) : NO_CATEGORIES),
  };
}
