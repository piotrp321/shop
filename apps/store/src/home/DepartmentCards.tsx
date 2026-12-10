import { LayoutGridIcon } from "lucide-react";
import Link from "next/link";
import { SectionHead } from "@/components/SectionHead";
import { Surface } from "@/components/Surface";
import type { DepartmentTile } from "./departments";
import { DepartmentPhoto } from "./DepartmentPhoto";

const PHOTO_SIZES = "(min-width: 1024px) 180px, 40vw";

/**
 * „Działy” of the home page, as the template's „Shop by Department”: a card per department with its name (an h3 that
 * links to it), up to three of its categories and its photo on the right.
 */
export function DepartmentCards({ departments }: { departments: DepartmentTile[] }) {
  return (
    <section aria-labelledby="home-departments">
      <SectionHead id="home-departments" icon={LayoutGridIcon} label="Zakupy według działu" title="Działy" />
      <ul className="grid gap-5 md:grid-cols-2 lg:grid-cols-3">
        {departments.map((department) => (
          <li key={department.id}>
            <Surface as="article" padding="none" className="grid h-full grid-cols-[minmax(0,1fr)_minmax(0,0.75fr)] gap-4 p-2 pl-6 lg:pl-7">
              <div className="flex min-w-0 flex-col py-5">
                <h3 className="text-2xl font-bold tracking-tight wrap-anywhere">
                  <Link href={department.href} prefetch={false} className="hover:text-primary">
                    {department.name}
                  </Link>
                </h3>
                {department.categories.length > 0 && (
                  <ul className="mt-auto pt-6">
                    {department.categories.map((category) => (
                      <li key={category.id}>
                        <Link href={category.href} prefetch={false} className="inline-flex min-h-8 items-center text-ui text-soft-foreground wrap-anywhere hover:text-primary">
                          {category.name}
                        </Link>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
              <DepartmentPhoto imageId={department.imageId} sizes={PHOTO_SIZES} className="h-full min-h-52 w-full rounded-lg" />
            </Surface>
          </li>
        ))}
      </ul>
    </section>
  );
}
