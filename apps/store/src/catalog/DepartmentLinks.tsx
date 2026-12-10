"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { categoryHref } from "./catalog-href";
import type { MenuDepartment } from "./menu";

/**
 * The links of the departments in the navigation row of the header (from `lg`): 15/500 in the soft text, the department
 * of the page in 600 ink with the blue line under it (`aria-current`). The address is the key of the page in Varnish, so
 * marking it keeps the HTML shared. A long name wraps in its place instead of running over its neighbours.
 */
export function DepartmentLinks({ departments }: { departments: MenuDepartment[] }) {
  const pathname = usePathname();
  return (
    <ul className="flex min-w-0 flex-1 flex-wrap items-center gap-x-1">
      {departments.map((department) => {
        const href = categoryHref(department.path);
        const current = pathname === href || pathname.startsWith(`${href}/`);
        return (
          <li key={department.id} className="min-w-0">
            <Link
              href={href}
              prefetch={false}
              aria-current={current ? "page" : undefined}
              className="relative inline-flex min-h-14 items-center px-2.5 text-ui font-medium text-soft-foreground wrap-anywhere after:absolute after:inset-x-2.5 after:bottom-0 after:h-0.5 hover:text-foreground aria-[current=page]:font-semibold aria-[current=page]:text-foreground aria-[current=page]:after:bg-primary"
            >
              {department.name}
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
