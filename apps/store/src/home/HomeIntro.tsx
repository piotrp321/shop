import type { components } from "@/api/schema";
import { DepartmentCards } from "./DepartmentCards";
import { DepartmentCircles } from "./DepartmentCircles";
import { departmentTiles } from "./departments";
import { HERO } from "./home-content";
import { HomeBoard } from "./HomeBoard";

type CategoryNode = components["schemas"]["CategoryNode"];

/**
 * What the home page shows above the listing in the default state: the board (the departments, the hero, two tiles),
 * the departments in circles and the cards of the departments. The tree is the one the header reads; an empty tree
 * gives the hero alone.
 */
export function HomeIntro({ categories }: { categories: CategoryNode[] }) {
  const departments = departmentTiles(categories);
  const linked = departments.find((department) => department.slug === HERO.link.slug);
  return (
    <div className="flex flex-col gap-8 lg:gap-10">
      <HomeBoard departments={departments} heroHref={linked?.href ?? null} />
      {departments.length > 0 && (
        <>
          <DepartmentCircles departments={departments} />
          <div className="mt-8 lg:mt-14">
            <DepartmentCards departments={departments} />
          </div>
        </>
      )}
    </div>
  );
}
