import { LayoutGridIcon } from "lucide-react";
import Link from "next/link";
import { SectionHead } from "@/components/SectionHead";
import { Surface } from "@/components/Surface";
import type { DepartmentTile } from "./departments";

/**
 * „Działy” of the home page, as the template's „Shop by Department”: a card per department with its name (an h3 that
 * links to it), and up to three of its categories (the categories have no photo, so the card is
 * the template's without its picture); on a phone two narrow cards a row, without the categories.
 */
export function DepartmentCards({ departments }: { departments: DepartmentTile[] }) {
  return (
    <section aria-labelledby="home-departments" className="anim-fade-up">
      <SectionHead id="home-departments" icon={LayoutGridIcon} label="Zakupy według działu" title="Działy" />
      <ul className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-3 xl:gap-5">
        {departments.map((department) => (
          <li key={department.id}>
            <Surface as="article" padding="none" className="flex h-full flex-col p-1.5 pb-4 md:min-h-62 md:p-2 md:pl-7">
              <div className="flex min-w-0 flex-1 flex-col px-2.5 pt-3 md:px-0 md:py-5">
                <h3 className="text-[1.0625rem] leading-[1.15] font-semibold tracking-[-0.02em] wrap-anywhere md:text-[1.375rem]">
                  <Link href={department.href} prefetch={false} className="hover:text-primary">
                    {department.name}
                  </Link>
                </h3>
                {department.categories.length > 0 && (
                  <ul className="mt-auto pt-6 max-md:hidden">
                    {department.categories.map((category) => (
                      <li key={category.id}>
                        <Link href={category.href} prefetch={false} className="inline-flex min-h-8 items-center text-ui leading-6 text-soft-foreground wrap-anywhere hover:text-primary">
                          {category.name}
                        </Link>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </Surface>
          </li>
        ))}
      </ul>
    </section>
  );
}
