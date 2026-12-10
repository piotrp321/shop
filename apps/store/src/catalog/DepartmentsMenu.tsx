"use client";

import { ArrowRightIcon, ChevronDownIcon, ChevronRightIcon, MenuIcon } from "lucide-react";
import Link from "next/link";
import { type FocusEvent, useEffect, useId, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { categoryHref } from "./catalog-href";
import { announcePanel, onOtherPanel } from "./header-panels";
import type { MenuCategory, MenuDepartment } from "./menu";
import { MenuStatus, menuStatusText } from "./MenuStatus";
import { useMenuPanels } from "./use-menu-panels";

/** The levels 2 and 3 of a department beside the list: a column per category of level 2 with its level 3 links. */
function Flyout({ department, subtree, panels, onNavigate }: { department: MenuDepartment; subtree: MenuCategory[]; panels: ReturnType<typeof useMenuPanels>; onNavigate: () => void }) {
  return (
    <div data-menu-panel className="absolute top-0 right-0 left-75 min-h-full rounded-xl bg-card p-8 shadow-pop">
      <div className="mb-5 flex flex-wrap items-baseline justify-between gap-x-6 gap-y-2">
        <p className="text-2xl font-semibold tracking-tight wrap-anywhere">{department.name}</p>
        <Link href={categoryHref(department.path)} prefetch={false} onClick={onNavigate} className="inline-flex items-center gap-1.5 py-1 text-ui font-semibold text-link hover:underline">
          Wszystko z działu
          <ArrowRightIcon aria-hidden className="size-4" />
        </Link>
      </div>
      <MenuStatus panels={panels.panels} onRetry={panels.retry} />
      {subtree.length > 0 && (
        <ul className="grid grid-cols-3 gap-x-10 gap-y-6 xl:grid-cols-4">
          {subtree.map((category) => (
            <li key={category.id} className="min-w-0">
              <Link href={categoryHref(category.path)} prefetch={false} onClick={onNavigate} className="inline-block py-1 text-ui font-semibold wrap-anywhere hover:text-primary">
                {category.name}
              </Link>
              {category.children.length > 0 && (
                <ul className="mt-1">
                  {category.children.map((child) => (
                    <li key={child.id}>
                      <Link href={categoryHref(child.path)} prefetch={false} onClick={onNavigate} className="inline-block py-1 text-sm text-soft-foreground wrap-anywhere hover:text-primary">
                        {child.name}
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

/**
 * „Wszystkie działy” of the navigation row (from `lg`), as in the template: a blue button 280 px wide that opens the
 * panel of the departments under the row. The panel is the list of the departments (rows of 42 px) in a card, and beside
 * it the levels 2 and 3 of the department under the pointer or the focus, with „Wszystko z działu”. The levels of the
 * department follow its link in the document, so Tab goes from a department into its categories and on to the next
 * department, which then shows its own. Escape (wherever the focus is), a click outside, the focus leaving the menu,
 * a link and another panel of the header close it; Escape gives the focus back to the button. The levels 2 and 3 are read
 * from `GET /api/menu` when the panel opens first, so the tree is not in the HTML of every page.
 */
export function DepartmentsMenu({ departments }: { departments: MenuDepartment[] }) {
  const panelId = useId();
  const root = useRef<HTMLDivElement>(null);
  const button = useRef<HTMLButtonElement>(null);
  const [open, setOpen] = useState(false);
  const [activeId, setActiveId] = useState(departments[0]?.id ?? "");
  const panels = useMenuPanels();

  const close = () => setOpen(false);

  useEffect(() => {
    if (!open) return;
    announcePanel("departments");
    const unsubscribe = onOtherPanel("departments", close);
    const closeOutside = (event: MouseEvent) => {
      if (!root.current?.contains(event.target as Node)) close();
    };
    // Escape closes the panel wherever the focus is; the focus goes back to the button only from the menu or from
    // nowhere, so a field elsewhere keeps it. An Escape something else already handled is left alone.
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== "Escape" || event.defaultPrevented) return;
      const active = document.activeElement;
      const inMenu = active === null || active === document.body || !!root.current?.contains(active);
      close();
      if (inMenu) button.current?.focus();
    };
    document.addEventListener("mousedown", closeOutside);
    document.addEventListener("keydown", closeOnEscape);
    return () => {
      unsubscribe();
      document.removeEventListener("mousedown", closeOutside);
      document.removeEventListener("keydown", closeOnEscape);
    };
  }, [open]);

  // Only a move of the focus to an element outside the menu closes it; a null target is left to the click outside.
  const onBlur = (event: FocusEvent) => {
    const next = event.relatedTarget;
    if (next instanceof Node && !root.current?.contains(next)) close();
  };

  return (
    <div ref={root} onBlur={onBlur} className="shrink-0">
      <p aria-live="polite" className="sr-only">
        {open ? menuStatusText(panels.panels) : ""}
      </p>
      <Button
        ref={button}
        type="button"
        aria-expanded={open}
        aria-controls={panelId}
        onClick={() => {
          panels.loadOnce();
          setOpen(!open);
        }}
        className="w-70 justify-start gap-3 rounded-md px-5"
      >
        <MenuIcon aria-hidden />
        Wszystkie działy
        <ChevronDownIcon aria-hidden className="ml-auto size-4 transition-transform group-aria-expanded/button:rotate-180" />
      </Button>
      <div id={panelId} hidden={!open} className="absolute inset-x-gutter top-full z-40 mt-2">
        <ul className="w-70 rounded-xl bg-card p-2.5 shadow-pop">
          {departments.map((department) => {
            const active = department.id === activeId;
            return (
              <li key={department.id}>
                <Link
                  href={categoryHref(department.path)}
                  prefetch={false}
                  onClick={close}
                  onFocus={() => setActiveId(department.id)}
                  onPointerEnter={() => setActiveId(department.id)}
                  data-active={active || undefined}
                  className="flex min-h-10.5 items-center justify-between gap-3 rounded-sm px-3.5 py-2 text-ui font-medium wrap-anywhere hover:bg-soft data-active:bg-soft data-active:text-primary"
                >
                  {department.name}
                  <ChevronRightIcon aria-hidden className="size-4 shrink-0 text-soft-foreground" />
                </Link>
                {active && <Flyout department={department} subtree={panels.subtreeOf(department.id)} panels={panels} onNavigate={close} />}
              </li>
            );
          })}
        </ul>
      </div>
    </div>
  );
}
