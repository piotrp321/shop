"use client";

import { ChevronDownIcon, MenuIcon } from "lucide-react";
import Link from "next/link";
import { Suspense, useEffect, useState } from "react";
import { AccountMenu } from "@/account/AccountMenu";
import { Button } from "@/components/ui/button";
import { Sheet, SheetContent, SheetTitle, SheetTrigger } from "@/components/ui/sheet";
import { categoryHref } from "./catalog-href";
import { announcePanel, onOtherPanel } from "./header-panels";
import { INFO_LINKS } from "@/legal/info-links";
import type { MenuCategory, MenuDepartment } from "./menu";
import { MenuStatus, menuStatusText } from "./MenuStatus";
import { useMenuPanels } from "./use-menu-panels";

const rowLink = "flex min-h-11 flex-1 items-center py-2 text-ui font-medium wrap-anywhere hover:text-primary";

/** A department of the drawer: its link and a button that shows its levels 2 and 3 under it. */
function Department({ department, subtree, onNavigate }: { department: MenuDepartment; subtree: MenuCategory[]; onNavigate: () => void }) {
  const [expanded, setExpanded] = useState(false);
  const listId = `menu-${department.id}`;
  return (
    <li className="border-b border-border-soft last:border-b-0">
      <div className="flex items-center gap-2">
        <Link href={categoryHref(department.path)} prefetch={false} onClick={onNavigate} className={rowLink}>
          {department.name}
        </Link>
        {subtree.length > 0 && (
          <Button type="button" variant="ghost" size="icon" aria-expanded={expanded} aria-controls={listId} onClick={() => setExpanded(!expanded)}>
            <ChevronDownIcon aria-hidden className="size-4.5 transition-transform group-aria-expanded/button:rotate-180" />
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
 * The menu of a phone and a tablet (below `lg`), as in the template: a round button with three lines opens a drawer from
 * the left with the departments (each with a button that shows its levels 2 and 3), the account and the information
 * pages. The drawer is a modal dialog: it keeps the focus inside, Escape and „Zamknij” close it and the focus goes back
 * to the button. The levels 2 and 3 are read from `GET /api/menu` when it opens first.
 */
export function MobileMenu({ departments }: { departments: MenuDepartment[] }) {
  const [open, setOpen] = useState(false);
  const panels = useMenuPanels();

  useEffect(() => {
    if (!open) return;
    announcePanel("menu");
    return onOtherPanel("menu", () => setOpen(false));
  }, [open]);

  const close = () => setOpen(false);

  return (
    <Sheet
      open={open}
      onOpenChange={(value) => {
        if (value) panels.loadOnce();
        setOpen(value);
      }}
    >
      <SheetTrigger asChild>
        <Button type="button" variant="ghost" size="icon" className="lg:hidden">
          <MenuIcon aria-hidden className="size-5.5" />
          <span className="sr-only">Menu</span>
        </Button>
      </SheetTrigger>
      <SheetContent side="left" aria-describedby={undefined} className="gap-0 overflow-y-auto p-0">
        <div className="flex min-h-17 items-center border-b border-border px-5">
          <SheetTitle>Menu</SheetTitle>
        </div>
        <nav aria-label="Działy" data-menu-panel className="px-5 py-2">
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
        <div className="border-t border-border px-5 py-3">
          <Suspense fallback={null}>
            <AccountMenu variant="drawer" onNavigate={close} />
          </Suspense>
        </div>
        <nav aria-label="Informacje" className="border-t border-border bg-soft px-5 py-3">
          <ul>
            {INFO_LINKS.map((link) => (
              <li key={link.href}>
                <Link href={link.href} prefetch={false} onClick={close} className="flex min-h-11 items-center text-ui text-soft-foreground hover:text-foreground">
                  {link.label}
                </Link>
              </li>
            ))}
          </ul>
        </nav>
      </SheetContent>
    </Sheet>
  );
}
