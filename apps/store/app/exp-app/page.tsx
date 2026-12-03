// TEMPORARY experiment: App Router, rendered on every request (no HTML cache); the layout reads the tree from memory.
import { expData, ExpListing } from "@/exp/fixture";

export const dynamic = "force-dynamic";

export default function ExpAppPage() {
  return <ExpListing data={expData()} />;
}
