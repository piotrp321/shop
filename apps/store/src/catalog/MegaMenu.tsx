"use client";

import { ArrowRightIcon, MenuIcon } from "lucide-react";
import Link from "next/link";
import { type FocusEvent, type MouseEvent as ReactMouseEvent, type PointerEvent, useEffect, useId, useRef, useState } from "react";
import { loadMenu } from "@/api/client";
import { categoryHref } from "./catalog-href";
import { DEPARTMENT_PANEL_OPENED } from "./header-panels";
import type { MenuCategory, MenuDepartment } from "./menu";

// The links of the list of the narrow screen (`lg:hidden`): 44 px tall rows (36 px for a deeper level).
const linkClass = "block min-h-9 px-1 py-2 text-ui hover:underline";

/** The levels 2 and 3 of the menu by department id, read from `GET /api/menu` when the menu opens first. */
type Panels = { status: "idle" | "loading" | "failed" } | { status: "ready"; byDepartment: Map<string, MenuCategory[]> };

const NO_CATEGORIES: MenuCategory[] = [];

/** The category (at `level`, a department is 1) and the levels under it as nested lists of links. */
function Branch({ category, subtree, level, onNavigate }: { category: MenuDepartment; subtree: MenuCategory[]; level: number; onNavigate: () => void }) {
  return (
    <li className={level === 1 ? "border-b border-border py-1 last:border-b-0" : undefined}>
      <Link href={categoryHref(category.path)} prefetch={false} onClick={onNavigate} className={level === 1 ? `${linkClass} font-semibold` : linkClass}>
        {category.name}
      </Link>
      {subtree.length > 0 && (
        <ul className="ml-3 border-l border-input pl-2.5">
          {subtree.map((child) => (
            <Branch key={child.id} category={child} subtree={child.children} level={level + 1} onNavigate={onNavigate} />
          ))}
        </ul>
      )}
    </li>
  );
}

/**
 * The state of the panels while they are not ready, in a live region: „Wczytywanie kategorii…” or the error with
 * „Spróbuj ponownie”. The retry moves the focus to the first link of the panel (it is there in every state), because
 * the button goes away.
 */
function PanelsStatus({ panels, onRetry }: { panels: Panels; onRetry: () => void }) {
  const retry = (event: ReactMouseEvent<HTMLButtonElement>) => {
    event.currentTarget.closest("[data-menu-panel]")?.querySelector<HTMLElement>("a")?.focus();
    onRetry();
  };
  return (
    <div className="text-ui">
      {panels.status === "loading" && <p className="py-2">Wczytywanie kategorii…</p>}
      {panels.status === "failed" && (
        <p className="flex flex-wrap items-center gap-x-3 py-2">
          Nie udało się wczytać kategorii.
          <button type="button" onClick={retry} className="min-h-9 font-semibold text-link underline underline-offset-4">
            Spróbuj ponownie
          </button>
        </p>
      )}
    </div>
  );
}

/** A column of the wide panel: the category of level 2 as a heading link and its level 3 links under it. */
function MegaColumn({ category, onNavigate }: { category: MenuCategory; onNavigate: () => void }) {
  return (
    <li>
      <Link href={categoryHref(category.path)} prefetch={false} onClick={onNavigate} className="mb-1.5 inline-block py-1 text-lg font-semibold underline-offset-4 hover:underline">
        {category.name}
      </Link>
      {category.children.length > 0 && (
        <ul>
          {category.children.map((child) => (
            <li key={child.id}>
              <Link href={categoryHref(child.path)} prefetch={false} onClick={onNavigate} className="inline-block py-1.5 text-ui underline-offset-4 hover:underline">
                {child.name}
              </Link>
            </li>
          ))}
        </ul>
      )}
    </li>
  );
}

/**
 * The menu of the departments (the top categories). From `lg` the menu is a bar of department buttons; the panel of a
 * department (its levels 2 and 3 and „Wszystko z działu”) opens with a click, Enter, Space or hover and closes with
 * Escape (wherever the focus is), a click outside, the focus leaving the menu, a link or another department. Below it a
 * „Menu” button with the list of all three levels. The page carries only the departments (their links are in the HTML
 * while the menu is closed); levels 2 and 3 are read from `GET /api/menu` once, when a panel or the list opens first,
 * so the tree is not in the HTML and the RSC payload of every page.
 */
export function MegaMenu({ departments }: { departments: MenuDepartment[] }) {
  const id = useId();
  const navRef = useRef<HTMLElement>(null);
  const departmentButtons = useRef(new Map<string, HTMLButtonElement>());
  const menuButton = useRef<HTMLButtonElement>(null);
  // A department opened by hover stays open for the click that follows, so the click does not close it at once.
  const openedByHover = useRef(false);
  const [openId, setOpenId] = useState<string | null>(null);
  const [menuOpen, setMenuOpen] = useState(false);
  const [panels, setPanels] = useState<Panels>({ status: "idle" });
  const loading = useRef(false);
  const anythingOpen = openId !== null || menuOpen;

  // One read at a time; a failed one is read again only by the retry of the error.
  const loadPanels = () => {
    if (loading.current) return;
    loading.current = true;
    setPanels({ status: "loading" });
    void loadMenu().then((tree) => {
      loading.current = false;
      setPanels(tree === null ? { status: "failed" } : { status: "ready", byDepartment: new Map(tree.map((department) => [department.id, department.children])) });
    });
  };
  const subtreeOf = (departmentId: string) => (panels.status === "ready" ? (panels.byDepartment.get(departmentId) ?? NO_CATEGORIES) : NO_CATEGORIES);
  // The first opening of a panel or of the list reads the levels 2 and 3.
  const loadPanelsOnce = () => {
    if (panels.status === "idle") loadPanels();
  };

  const closeAll = () => {
    openedByHover.current = false;
    setOpenId(null);
    setMenuOpen(false);
  };

  // The compact search panel lies in the same place under the header: tell it to close.
  useEffect(() => {
    if (openId !== null) document.dispatchEvent(new Event(DEPARTMENT_PANEL_OPENED));
  }, [openId]);

  useEffect(() => {
    if (!anythingOpen) return;
    const closeOutside = (event: MouseEvent) => {
      if (!navRef.current?.contains(event.target as Node)) closeAll();
    };
    document.addEventListener("mousedown", closeOutside);
    return () => document.removeEventListener("mousedown", closeOutside);
  }, [anythingOpen]);

  // Escape closes the menu wherever the focus is: a panel opened by hover leaves it on the body, and Safari and Firefox
  // do not focus a button on click. The focus goes back to the button that opened the panel only when it was in the menu
  // or nowhere; a field elsewhere on the page keeps it. An Escape that something else already handled is left alone.
  useEffect(() => {
    if (!anythingOpen) return;
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== "Escape" || event.defaultPrevented) return;
      const active = document.activeElement;
      const focusBelongsToMenu = active === null || active === document.body || !!navRef.current?.contains(active);
      const focusTarget = openId !== null ? departmentButtons.current.get(openId) : menuButton.current;
      closeAll();
      if (focusBelongsToMenu) focusTarget?.focus();
    };
    document.addEventListener("keydown", closeOnEscape);
    return () => document.removeEventListener("keydown", closeOnEscape);
  }, [anythingOpen, openId]);

  // Only a move of the focus to an element outside the menu closes it: a null target (a click on a non-focusable area,
  // a browser that does not focus buttons on click) is left to the click-outside handler.
  const onBlur = (event: FocusEvent) => {
    const next = event.relatedTarget;
    if (next instanceof Node && !navRef.current?.contains(next)) closeAll();
  };

  const clickDepartment = (departmentId: string) => {
    loadPanelsOnce();
    setMenuOpen(false);
    if (openedByHover.current && openId === departmentId) {
      openedByHover.current = false;
      return;
    }
    setOpenId(openId === departmentId ? null : departmentId);
  };

  const hoverDepartment = (event: PointerEvent, departmentId: string) => {
    if (event.pointerType !== "mouse") return;
    loadPanelsOnce();
    setMenuOpen(false);
    if (openId !== departmentId) {
      openedByHover.current = true;
      setOpenId(departmentId);
    }
  };

  return (
    <nav ref={navRef} aria-label="Działy" onBlur={onBlur} className="mr-3 min-w-0 [grid-area:nav] lg:mr-4 xl:mr-6">
      {/* The one live region of the status: outside the hidden panels and there from the start, so a screen reader
          announces the text that appears in it; the panels show the same text with the retry. */}
      <p aria-live="polite" className="sr-only">
        {panels.status === "loading" ? "Wczytywanie kategorii…" : panels.status === "failed" ? "Nie udało się wczytać kategorii." : ""}
      </p>
      {/* From `lg`: the bar of departments; the panel of the open one spans the whole header (it is positioned
          against the `header`, so this `nav` is not positioned). */}
      <div className="hidden lg:block">
        <ul className="flex flex-wrap">
          {departments.map((department) => {
            const panelId = `${id}-panel-${department.id}`;
            const open = openId === department.id;
            return (
              <li key={department.id}>
                <button
                  type="button"
                  ref={(element) => {
                    if (element) departmentButtons.current.set(department.id, element);
                    return () => {
                      departmentButtons.current.delete(department.id);
                    };
                  }}
                  aria-expanded={open}
                  aria-controls={panelId}
                  onClick={() => clickDepartment(department.id)}
                  onPointerEnter={(event) => hoverDepartment(event, department.id)}
                  className="relative h-11 rounded-md px-2 text-ui font-medium whitespace-nowrap hover:bg-muted aria-expanded:bg-card aria-expanded:after:absolute aria-expanded:after:inset-x-2 xl:px-3 xl:aria-expanded:after:inset-x-3 aria-expanded:after:bottom-0.5 aria-expanded:after:h-[3px] aria-expanded:after:bg-primary"
                >
                  {department.name}
                </button>
                <div
                  id={panelId}
                  hidden={!open}
                  data-menu-panel
                  className="absolute inset-x-0 top-full z-20 border-y border-border bg-card pt-9 pb-11"
                >
                  <div className="mx-auto max-w-content px-gutter">
                    <Link
                      href={categoryHref(department.path)}
                      prefetch={false}
                      onClick={closeAll}
                      className="mb-5 inline-flex items-center gap-2 py-1 font-semibold text-link underline-offset-4 hover:underline"
                    >
                      Wszystko z działu
                      <ArrowRightIcon aria-hidden className="size-4" />
                    </Link>
                    <PanelsStatus panels={panels} onRetry={loadPanels} />
                    {subtreeOf(department.id).length > 0 && (
                      <ul className="grid grid-cols-4 gap-x-12 gap-y-7">
                        {subtreeOf(department.id).map((category) => (
                          <MegaColumn key={category.id} category={category} onNavigate={closeAll} />
                        ))}
                      </ul>
                    )}
                  </div>
                </div>
              </li>
            );
          })}
        </ul>
      </div>
      {/* Below `lg`: the „Menu” button in the first row of the header; the list of all three levels opens as a panel
          under the header. */}
      <div className="lg:hidden">
        <button
          type="button"
          ref={menuButton}
          aria-expanded={menuOpen}
          aria-controls={`${id}-list`}
          onClick={() => {
            loadPanelsOnce();
            setOpenId(null);
            setMenuOpen(!menuOpen);
          }}
          className="inline-flex h-11 items-center gap-2.5 rounded-md border border-input bg-card px-4 font-semibold hover:bg-muted aria-expanded:bg-muted"
        >
          <MenuIcon aria-hidden className="size-5" />
          Menu
        </button>
        <div
          id={`${id}-list`}
          hidden={!menuOpen}
          data-menu-panel
          className="absolute inset-x-gutter top-full z-40 max-h-[460px] overflow-auto rounded-md border border-input bg-card px-3 py-2"
        >
          <PanelsStatus panels={panels} onRetry={loadPanels} />
          <ul>
            {departments.map((department) => (
              <Branch key={department.id} category={department} subtree={subtreeOf(department.id)} level={1} onNavigate={closeAll} />
            ))}
          </ul>
        </div>
      </div>
    </nav>
  );
}
