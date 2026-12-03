// TEMPORARY experiment: Pages Router, classic SSR with getServerSideProps over the same data in memory.
import type { GetServerSideProps } from "next";
import { expData, type ExpData, ExpListing, ExpShell } from "@/exp/fixture";

export const getServerSideProps: GetServerSideProps<{ data: ExpData }> = async () => ({ props: { data: expData() } });

export default function ExpPagesPage({ data }: { data: ExpData }) {
  return (
    <ExpShell categories={data.tree}>
      <ExpListing data={data} />
    </ExpShell>
  );
}
