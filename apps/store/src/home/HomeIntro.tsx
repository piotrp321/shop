import { STORE_NAME } from "@/site";
import { DepartmentCards } from "./DepartmentCards";
import { DepartmentCircles } from "./DepartmentCircles";
import type { HomeIntroData } from "./home-data";
import { HomeBoard } from "./HomeBoard";
import { HomeSections } from "./HomeSections";

/** Whether the content has anything to show above the listing. Without it the listing has the h1 itself. */
export function hasIntro({ slides, departments, sections }: HomeIntroData): boolean {
  return slides.length > 0 || departments.length > 0 || sections.length > 0;
}

/**
 * What the home page shows above the listing in the default state, from the content of the panel: the board (the
 * departments, the hero of the banners, two tiles), the departments in circles, the product sections and the cards of
 * the departments. Without banners there is no board (no empty frame) and the page keeps its one h1 out of sight.
 */
export function HomeIntro({ slides, departments, sections }: HomeIntroData) {
  const hasBoard = slides.length > 0;
  return (
    <div className="flex flex-col">
      {hasBoard ? <HomeBoard slides={slides} departments={departments} /> : <h1 className="sr-only">{STORE_NAME}</h1>}
      {departments.length > 0 && (
        <div className={hasBoard ? "mt-9" : undefined}>
          <DepartmentCircles departments={departments} />
        </div>
      )}
      {sections.length > 0 && (
        <div className="mt-[clamp(3rem,2rem+2vw,4.5rem)] flex flex-col gap-[clamp(3rem,2rem+2vw,4.5rem)]">
          <HomeSections sections={sections} />
        </div>
      )}
      {departments.length > 0 && (
        <div className="mt-[clamp(3rem,2rem+2vw,4.5rem)]">
          <DepartmentCards departments={departments} />
        </div>
      )}
    </div>
  );
}
