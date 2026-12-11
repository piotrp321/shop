"use client";

import { ChevronDownIcon, MenuIcon, XIcon } from "lucide-react";
import Link from "next/link";
import { Suspense, useEffect, useId, useRef, useState } from "react";
import { AccountMenu } from "@/account/AccountMenu";
import { Button } from "@/components/ui/button";
import { categoryHref } from "./catalog-href";
import { announcePanel, onOtherPanel } from "./header-panels";
import { INFO_LINKS } from "@/legal/info-links";
import type { MenuCategory, MenuDepartment } from "./menu";
import { MenuStatus, menuStatusText } from "./MenuStatus";
import { useMenuPanels } from "./use-menu-panels";

const rowLink = "flex min-h-14 flex-1 items-center px-1 py-3.5 text-lg font-semibold wrap-anywhere hover:text-primary";

/** A department of the panel: its link and a button that shows its levels 2 and 3 under it. */
function Department({ department, subtree, onNavigate }: { department: MenuDepartment; subtree: MenuCategory[]; onNavigate: () => void }) {
  const [expanded, setExpanded] = useState(false);
  const listId = `menu-${department.id}`;
  return (
    <li className="border-t border-border first:border-t-0">
      <div className="flex items-center gap-2">
        <Link href={categoryHref(department.path)} prefetch={false} onClick={onNavigate} className={rowLink}>
          {department.name}
        </Link>
        {subtree.length > 0 && (
          <Button type="button" variant="ghost" size="icon" aria-expanded={expanded} aria-controls={listId} onClick={() => setExpanded(!expanded)}>
            <ChevronDownIcon aria-hidden className="size-3.5 text-muted-foreground transition-transform group-aria-expanded/button:rotate-180" />
            <span className="sr-only">{`Kategorie: ${department.name}`}</span>
          </Button>
        )}
      </div>
      {subtree.length > 0 && (
        <ul id={listId} hidden={!expanded} className="mb-3 ml-1 border-l border-border pl-4">
          {subtree.map((category) => (
            <li key={category.id}>
              <Link href={categoryHref(category.path)} prefetch={false} onClick={onNavigate} className="flex min-h-10 items-center text-ui font-semibold wrap-anywhere hover:text-primary">
                {category.name}
              </Link>
              {category.children.length > 0 && (
                <ul className="mb-1 pl-3">
                  {category.children.map((child) => (
                    <li key={child.id}>
                      <Link href={categoryHref(child.path)} prefetch={false} onClick={onNavigate} className="flex min-h-9 items-center text-sm text-soft-foreground wrap-anywhere hover:text-primary">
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
    </li>
  );
}

/**
 * The menu of a phone and a tablet (below `lg`), as in the template: the button with three lines turns into a cross and
 * opens a panel under the header row, over the whole width on the background of the page, with the departments (each
 * with a button that shows its levels 2 and 3), the account and the information pages in two columns. The panel is a
 * disclosure, not a dialog: the button closes it again, Escape closes it and gives the focus back to the button, and it
 * closes when the focus moves to something outside it (the page under it would hide that focus). The levels 2 and 3
 * are read from `GET /api/menu` when it opens first.
 */
export function MobileMenu({ departments }: { departments: MenuDepartment[] }) {
  const [open, setOpen] = useState(false);
  const panels = useMenuPanels();
  const panelId = useId();
  const button = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!open) return;
    announcePanel("menu");
    return onOtherPanel("menu", () => setOpen(false));
  }, [open]);

  const close = () => setOpen(false);

  return (
    <div
      className="lg:hidden"
      onKeyDown={(event) => {
        if (event.key === "Escape" && open) {
          event.stopPropagation();
          close();
          button.current?.focus();
        }
      }}
      onBlur={(event) => {
        if (open && event.relatedTarget !== null && !event.currentTarget.contains(event.relatedTarget)) close();
      }}
    >
      <Button
        ref={button}
        type="button"
        variant="ghost"
        size="icon"
        aria-expanded={open}
        aria-controls={panelId}
        onClick={() => {
          if (!open) panels.loadOnce();
          setOpen(!open);
        }}
      >
        {open ? <XIcon aria-hidden className="size-5" /> : <MenuIcon aria-hidden className="size-5" />}
        <span className="sr-only">Menu</span>
      </Button>
      <div id={panelId} hidden={!open} className="absolute inset-x-0 top-full z-40 max-h-[calc(100dvh-4.25rem-2.5rem)] overflow-y-auto overscroll-contain border-t border-border bg-card">
        <div className="container-page flex flex-col gap-5 py-5">
          <nav aria-label="Działy" data-menu-panel>
            <p aria-live="polite" className="sr-only">
              {menuStatusText(panels.panels)}
            </p>
            <MenuStatus panels={panels.panels} onRetry={panels.retry} />
            <ul>
              {departments.map((department) => (
                <Department key={department.id} department={department} subtree={panels.subtreeOf(department.id)} onNavigate={close} />
              ))}
            </ul>
          </nav>
          <div className="border-t border-border pt-3">
            {/* Mounted only while open, so the page has one account status (the one of the header row) at a time. */}
            {open && (
              <Suspense fallback={null}>
                <AccountMenu variant="drawer" onNavigate={close} />
              </Suspense>
            )}
          </div>
          <nav aria-labelledby={`${panelId}-info`} className="mt-1 border-t border-border pt-5">
            <p id={`${panelId}-info`} className="mb-2.5 text-sm leading-[1.6] font-semibold text-soft-foreground">
              Informacje
            </p>
            <ul>
              {INFO_LINKS.map((link) => (
                <li key={link.href}>
                  <Link href={link.href} prefetch={false} onClick={close} className="flex min-h-6 items-center text-sm leading-[1.6] hover:text-primary">
                    {link.label}
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
        </div>
      </div>
    </div>
  );
}
