"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { Suspense } from "react";
import { categoryHref } from "./catalog-href";
import type { MenuDepartment } from "./menu";

/**
 * The links of the departments in the navigation row of the header (only when the row has room for them: 69 rem wide, 62 rem when the header is stuck and the account and the cart take their column; otherwise the row has „Wszystkie działy” only): 40 px, 15/500 in the soft text, the soft grey under the
 * pointer, the department of the page in 600 ink with the 2 px blue line at the bottom of the link (`aria-current`). The address is the key of the page in Varnish, so
 * marking it keeps the HTML shared. A long name wraps in its place instead of running over its neighbours. Only the
 * part that reads the address is in `Suspense` (as in `SearchBox`): a page rendered without it gets the links unmarked.
 */
export function DepartmentLinks({ departments }: { departments: MenuDepartment[] }) {
  return (
    <Suspense fallback={<DepartmentList departments={departments} pathname="" />}>
      <CurrentDepartmentLinks departments={departments} />
    </Suspense>
  );
}

function CurrentDepartmentLinks({ departments }: { departments: MenuDepartment[] }) {
  return <DepartmentList departments={departments} pathname={usePathname() ?? ""} />;
}

function DepartmentList({ departments, pathname }: { departments: MenuDepartment[]; pathname: string }) {
  return (
    <ul className="hidden min-w-0 flex-1 flex-wrap items-center @min-[69rem]:flex group-data-stuck/header:@min-[62rem]:flex">
      {departments.map((department) => {
        const href = categoryHref(department.path);
        const current = pathname === href || pathname.startsWith(`${href}/`);
        return (
          <li key={department.id} className="min-w-0">
            <Link
              href={href}
              prefetch={false}
              aria-current={current ? "page" : undefined}
              className="relative inline-flex min-h-10 items-center rounded-sm px-2.5 py-1.75 text-ui leading-6 font-medium text-soft-foreground wrap-anywhere after:absolute after:inset-x-0 after:bottom-0 after:h-0.5 hover:bg-soft hover:text-foreground aria-[current=page]:rounded-none aria-[current=page]:font-semibold aria-[current=page]:text-foreground aria-[current=page]:after:bg-primary"
            >
              {department.name}
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
