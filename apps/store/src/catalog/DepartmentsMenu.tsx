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

/**
 * The levels 2 and 3 of a department beside the list, as the flyout of the template: three columns, a column per category
 * of level 2 (15/600 ink) with its level 3 links (15/400 soft), and under a line the pill „Wszystko z działu”.
 */
function Flyout({ department, subtree, panels, onNavigate }: { department: MenuDepartment; subtree: MenuCategory[]; panels: ReturnType<typeof useMenuPanels>; onNavigate: () => void }) {
  return (
    <div data-menu-panel className="pointer-events-auto absolute top-0 left-full flex min-h-full w-[calc(100cqw-17.5rem)] max-w-240 flex-col gap-5 rounded-br-lg bg-card pt-7 pr-7 pb-6 pl-9 shadow-pop">
      <MenuStatus panels={panels.panels} onRetry={panels.retry} />
      {subtree.length > 0 && (
        <ul className="grid grid-cols-3 content-start gap-6">
          {subtree.map((category) => (
            <li key={category.id} className="flex min-w-0 flex-col gap-0.5">
              <Link href={categoryHref(category.path)} prefetch={false} onClick={onNavigate} className="pb-1.5 text-ui font-semibold wrap-anywhere hover:text-primary">
                {category.name}
              </Link>
              {category.children.length > 0 && (
                <ul className="flex flex-col gap-0.5">
                  {category.children.map((child) => (
                    <li key={child.id}>
                      <Link href={categoryHref(child.path)} prefetch={false} onClick={onNavigate} className="block py-1.25 text-ui text-soft-foreground wrap-anywhere hover:text-primary">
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
      <div className="mt-auto flex justify-end border-t border-line pt-4.5">
        <Link href={categoryHref(department.path)} prefetch={false} onClick={onNavigate} className="inline-flex h-10 items-center gap-2 rounded-full bg-soft px-4 text-ui font-semibold whitespace-nowrap hover:bg-inverse hover:text-inverse-foreground">
          Wszystko z działu
          <ArrowRightIcon aria-hidden className="size-4" />
        </Link>
      </div>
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
    <div ref={root} onBlur={onBlur} className="mr-1.5 shrink-0">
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
        className="w-70 justify-start gap-3 rounded-md px-2.5"
      >
        <MenuIcon aria-hidden />
        Wszystkie działy
        <ChevronDownIcon aria-hidden className="ml-auto size-4 opacity-80 transition-transform group-aria-expanded/button:rotate-180" />
      </Button>
      <div id={panelId} hidden={!open} className="pointer-events-none absolute inset-x-(--page-side) top-full z-40 mt-px @container">
        <ul className={`pointer-events-auto relative flex w-70 scrim-below flex-col rounded-b-lg bg-card p-2 ${activeId ? "rounded-br-none" : ""}`}>
          {departments.map((department) => {
            const active = department.id === activeId;
            return (
              <li key={department.id} className="flex">
                <Link
                  href={categoryHref(department.path)}
                  prefetch={false}
                  onClick={close}
                  onFocus={() => setActiveId(department.id)}
                  onPointerEnter={() => setActiveId(department.id)}
                  data-active={active || undefined}
                  className="group/row flex min-h-11.25 flex-1 items-center gap-3.5 rounded-sm pr-3 pl-3.5 text-ui leading-4.5 font-medium wrap-anywhere hover:bg-soft data-active:bg-soft"
                >
                  <span className="min-w-0 flex-1">{department.name}</span>
                  <ChevronRightIcon aria-hidden className="size-3.5 shrink-0 -translate-x-1 opacity-0 transition group-hover/row:translate-x-0 group-hover/row:opacity-100 group-data-active/row:translate-x-0 group-data-active/row:opacity-100" />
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
