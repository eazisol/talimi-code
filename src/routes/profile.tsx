import { createFileRoute, Outlet } from "@tanstack/react-router";

export const Route = createFileRoute("/profile")({
  head: () => ({ meta: [{ title: "My Profile — Talimi" }] }),
  component: () => <Outlet />,
});
