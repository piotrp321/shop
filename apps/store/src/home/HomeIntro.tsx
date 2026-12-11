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
    <div className="flex flex-col">
      <HomeBoard departments={departments} heroHref={linked?.href ?? null} />
      {departments.length > 0 && (
        <>
          <div className="mt-9">
            <DepartmentCircles departments={departments} />
          </div>
          <div className="mt-[clamp(3rem,2rem+2vw,4.5rem)]">
            <DepartmentCards departments={departments} />
          </div>
        </>
      )}
    </div>
  );
}
