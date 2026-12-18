import { useEffect, useMemo, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { toast } from "sonner";
import { Search, GraduationCap, MessageSquare, Loader2, Users } from "lucide-react";
import { errorMessage } from "@/lib/api";
import {
  AVATAR_TINTS,
  formatSession,
  initialsOf,
  messagesApi,
  sessionsApi,
  type MentorStudentDto,
} from "@/lib/sessions-api";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/students")({
  head: () => ({
    meta: [
      { title: "My Students — Provider — Talimi" },
      {
        name: "description",
        content: "View and manage the students who booked sessions with you.",
      },
      { property: "og:title", content: "My Students — Provider — Talimi" },
      {
        property: "og:description",
        content: "Your student roster, session history and quick chat access.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: StudentsPage,
});

function StudentsPage() {
  const { t } = useAppT();
  const [search, setSearch] = useState("");
  const [students, setStudents] = useState<MentorStudentDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    sessionsApi
      .students()
      .then((data) => {
        if (active) setStudents(data);
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, t.mentorStudents.loadError));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const rows = useMemo(() => {
    const q = search.trim().toLowerCase();
    return students.filter(
      (s) => !q || s.name?.toLowerCase().includes(q) || s.email?.toLowerCase().includes(q),
    );
  }, [search, students]);

  async function openChat(student: MentorStudentDto) {
    try {
      await messagesApi.start({ user_id: student.id });
      toast.success(fill(t.mentorStudents.chatReady, { name: student.name ?? "" }));
    } catch (cause) {
      toast.error(errorMessage(cause, t.mentorStudents.chatError));
    }
  }

  return (
    <AppShell title={t.mentorStudents.pageTitle} role="mentor" activeLabel="Students">
      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="relative max-w-md">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            placeholder={t.mentorStudents.searchPlaceholder}
            className="ps-9"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </div>
      </Card>

      {loading && (
        <div className="grid place-items-center py-16 text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
      )}
      {!loading && error && (
        <Card className="border-destructive/40 p-6 text-sm text-destructive">{error}</Card>
      )}

      {!loading && !error && (
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
          {rows.map((s, i) => (
            <Card
              key={s.id}
              className="flex min-w-0 items-start gap-4 border-border/70 p-5 shadow-soft"
            >
              <Avatar className="h-12 w-12 shrink-0">
                <AvatarFallback
                  className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} font-bold text-primary-foreground`}
                >
                  {initialsOf(s.name)}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                  <p dir="auto" className="truncate font-semibold">{s.name}</p>
                  {s.level ? (
                    <Badge variant="secondary" className="gap-1">
                      <GraduationCap className="h-3 w-3" />{" "}
                      {fill(t.mentorStudents.level, { level: s.level })}
                    </Badge>
                  ) : null}
                </div>
                {s.email ? <p dir="auto" className="truncate text-sm text-muted-foreground">{s.email}</p> : null}
                <div className="mt-3 grid grid-cols-3 gap-2 text-center text-xs">
                  <div className="rounded-lg bg-secondary/60 p-2">
                    <p className="font-bold">{s.sessions_count}</p>
                    <p className="text-muted-foreground">{t.mentorStudents.sessions}</p>
                  </div>
                  <div className="rounded-lg bg-secondary/60 p-2">
                    <p className="font-bold">{s.completed_count}</p>
                    <p className="text-muted-foreground">{t.mentorStudents.completed}</p>
                  </div>
                  <div className="rounded-lg bg-secondary/60 p-2">
                    <p className="font-bold">${s.earned_net ?? s.total_spent}</p>
                    <p className="text-muted-foreground">{t.mentorStudents.earned}</p>
                  </div>
                </div>
                <p className="mt-3 text-xs text-muted-foreground">
                  {s.next_session_at
                    ? fill(t.mentorStudents.next, {
                        date: formatSession(s.next_session_at).date,
                        time: formatSession(s.next_session_at).time,
                      })
                    : s.last_session_at
                      ? fill(t.mentorStudents.last, { date: formatSession(s.last_session_at).date })
                      : t.mentorStudents.noneScheduled}
                </p>
                <div className="mt-3 flex flex-wrap gap-2">
                  <Button size="sm" variant="outline" className="gap-1" onClick={() => openChat(s)}>
                    <MessageSquare className="h-4 w-4" /> {t.mentorStudents.message}
                  </Button>
                  <Button asChild size="sm" variant="ghost">
                    <Link to="/mentor/messages">{t.mentorStudents.openMessages}</Link>
                  </Button>
                </div>
              </div>
            </Card>
          ))}
          {rows.length === 0 && (
            <Card className="border-dashed p-10 text-center text-sm text-muted-foreground md:col-span-2">
              <Users className="mx-auto mb-3 h-8 w-8" />
              {t.mentorStudents.empty}
            </Card>
          )}
        </div>
      )}
    </AppShell>
  );
}
