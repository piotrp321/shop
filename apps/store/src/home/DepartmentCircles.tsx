import Link from "next/link";
import type { DepartmentTile } from "./departments";

/**
 * The row of the departments in circles under the board, as the template: a round badge with the first letter of the name (the categories have no photo) and the name under it. From
 * `lg` the circles share the width; on a phone the row scrolls sideways (the links stay in the tab order).
 */
export function DepartmentCircles({ departments }: { departments: DepartmentTile[] }) {
  return (
    <nav aria-label="Działy w skrócie" className="-mx-gutter overflow-x-auto px-gutter lg:mx-0 lg:overflow-visible lg:px-0">
      <ul className="flex gap-3 lg:justify-between lg:gap-6">
        {departments.map((department) => (
          <li key={department.id} className="w-22 shrink-0 lg:w-auto lg:flex-1">
            <Link href={department.href} prefetch={false} className="group flex flex-col items-center gap-3 text-center">
              <span
                aria-hidden="true"
                className="grid size-22 place-items-center rounded-full bg-card text-3xl font-semibold text-soft-foreground ring-1 ring-line group-hover:text-primary group-hover:ring-[1.5px] group-hover:ring-primary lg:size-[clamp(5.5rem,6.4vw,7rem)]"
              >
                {Array.from(department.name)[0]?.toLocaleUpperCase("pl")}
              </span>
              <span className="text-ui leading-[1.3] font-semibold wrap-anywhere group-hover:text-primary">{department.name}</span>
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
