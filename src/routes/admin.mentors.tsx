import { createFileRoute } from "@tanstack/react-router";
import { MentorVerificationQueue } from "@/components/admin/MentorVerificationQueue";
import { PeopleAdminLive } from "@/components/admin/PeopleAdminLive";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/mentors")({
  head: () => ({
    meta: [
      { title: "Mentors — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage mentors: verify certificates, filter by date, status and subscription, search, view and edit.",
      },
    ],
  }),
  component: MentorsAdmin,
});

function MentorsAdmin() {
  const { t } = useAppT();
  return (
    <>
      <MentorVerificationQueue />
      <PeopleAdminLive
        title={t.adminPeople.mentorsTitle}
        role="mentor"
        addLabel={t.adminPeople.addMentor}
      />
    </>
  );
}
