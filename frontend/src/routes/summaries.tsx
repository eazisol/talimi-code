import { createFileRoute, Outlet } from "@tanstack/react-router";

export const Route = createFileRoute("/summaries")({
  head: () => ({ meta: [{ title: "Summaries — Talimi" }] }),
  component: SummariesLayout,
});

function SummariesLayout() {
  return <Outlet />;
}
