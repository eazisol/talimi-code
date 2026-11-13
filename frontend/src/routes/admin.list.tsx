import { createFileRoute } from "@tanstack/react-router";
import { PeopleAdminLive } from "@/components/admin/PeopleAdminLive";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/list")({
  head: () => ({
    meta: [
      { title: "Admins — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage platform administrators: filter by date and status, search, view and edit.",
      },
    ],
  }),
  component: AdminsAdmin,
});

function AdminsAdmin() {
  const { t } = useAppT();
  return (
    <PeopleAdminLive
      title={t.adminPeople.adminsTitle}
      role="admin"
      addLabel={t.adminPeople.addAdmin}
    />
  );
}
