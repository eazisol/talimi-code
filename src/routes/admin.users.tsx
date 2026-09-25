import { createFileRoute } from "@tanstack/react-router";
import { PeopleAdminLive } from "@/components/admin/PeopleAdminLive";
import { StudentVerificationQueue } from "@/components/admin/StudentVerificationQueue";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/users")({
  head: () => ({
    meta: [
      { title: "Users — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage registered students: filter by date, status and subscription, search, view and edit.",
      },
    ],
  }),
  component: UsersAdmin,
});

function UsersAdmin() {
  const { t } = useAppT();
  return (
    <div>
      <StudentVerificationQueue />
      <PeopleAdminLive
        title={t.adminPeople.usersTitle}
        role="student"
        addLabel={t.adminPeople.addUser}
      />
    </div>
  );
}
