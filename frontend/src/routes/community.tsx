import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Forum } from "@/components/community/Forum";
import { GraduationCap, BookOpen, MessageSquare, Star, Video } from "lucide-react";
import { loadMentors } from "@/lib/mentor-api";
import { fetchStudentDirectory, tintFor } from "@/lib/admin-api";
import { useQuery } from "@tanstack/react-query";
import { fill, useAppT } from "@/lib/i18n-app";
import { useAuth } from "@/lib/auth";

export const Route = createFileRoute("/community")({
  head: () => ({ meta: [{ title: "Community — Talimi" }] }),
  // `?thread=` lets a community notification deep-link straight into a discussion.
  validateSearch: (search: Record<string, unknown>): { thread?: number } => {
    const thread = Number(search.thread);
    return Number.isFinite(thread) && thread > 0 ? { thread } : {};
  },
  component: Community,
});

function StudentsGrid() {
  const { t } = useAppT();
  const { data, isLoading, isError } = useQuery({
    queryKey: ["students", "directory"],
    queryFn: fetchStudentDirectory,
  });
  const students = data ?? [];

  if (isLoading) {
    return <p className="py-10 text-center text-muted-foreground">{t.community.loadingStudents}</p>;
  }
  if (isError) {
    return <p className="py-10 text-center text-muted-foreground">{t.community.studentsError}</p>;
  }
  if (students.length === 0) {
    return <p className="py-10 text-center text-muted-foreground">{t.community.noStudents}</p>;
  }

  return (
    <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
      {students.map((p) => (
        <Card
          key={p.id}
          className="overflow-hidden border-border/70 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
        >
          <div className="h-16 bg-gradient-hero" />
          <div className="-mt-8 flex flex-col items-center px-6 pb-6 text-center">
            <Avatar className="h-16 w-16 border-4 border-card">
              <AvatarFallback
                className={`${tintFor(p.id)} text-lg font-bold text-primary-foreground`}
              >
                {p.initials}
              </AvatarFallback>
            </Avatar>
            <h3 className="mt-3 font-semibold">{p.name}</h3>
            {p.university && (
              <p className="mt-1 flex items-center gap-1 text-sm text-muted-foreground">
                <GraduationCap className="h-4 w-4" /> {p.university}
              </p>
            )}
            {p.field && (
              <p className="flex items-center gap-1 text-sm text-muted-foreground">
                <BookOpen className="h-4 w-4" /> {p.field}
              </p>
            )}
            <div className="mt-2 flex flex-wrap items-center justify-center gap-1.5">
              <Badge variant="secondary">{t.community.studentBadge}</Badge>
              {p.study_year ? (
                <Badge className="gap-1">
                  <GraduationCap className="h-3 w-3" />{" "}
                  {fill(t.community.yearBadge, { year: p.study_year })}
                </Badge>
              ) : null}
            </div>
            {p.country && <p className="mt-3 text-sm text-muted-foreground">{p.country}</p>}
          </div>
        </Card>
      ))}
    </div>
  );
}

function MentorsGrid() {
  const { t } = useAppT();
  const { data, isLoading, isError } = useQuery({
    queryKey: ["mentors", "community"],
    queryFn: () => loadMentors(),
  });
  const mentors = data?.mentors ?? [];

  if (isLoading) {
    return (
      <p className="py-10 text-center text-muted-foreground">{t.community.loadingProviders}</p>
    );
  }
  if (isError) {
    return <p className="py-10 text-center text-muted-foreground">{t.mentorB4.loadFailed}</p>;
  }
  if (mentors.length === 0) {
    return <p className="py-10 text-center text-muted-foreground">{t.providers.noMatch}</p>;
  }

  return (
    <div>
      <div className="mb-4 flex items-center justify-between">
        <p className="text-sm text-muted-foreground">
          {fill(t.community.showingProviders, { count: mentors.length })}
        </p>
        <Button asChild variant="outline" size="sm">
          <Link to="/mentors">{t.community.openProvidersPage}</Link>
        </Button>
      </div>
      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {mentors.map((m) => (
          <Card
            key={m.id}
            className="flex flex-col border-border/70 p-6 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
          >
            <div className="flex items-start gap-4">
              <Avatar className="h-14 w-14">
                <AvatarFallback className={`${m.color} text-lg font-bold text-primary-foreground`}>
                  {m.initials}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0">
                <h3 className="font-semibold">{m.name}</h3>
                <Badge variant="secondary" className="mt-0.5">
                  {m.profession}
                </Badge>
                <p className="mt-1 flex items-center gap-1 text-sm text-muted-foreground">
                  <BookOpen className="h-4 w-4" /> {m.field}
                </p>
                <p className="flex items-center gap-1 text-sm text-muted-foreground">
                  <GraduationCap className="h-4 w-4" /> {m.university} · {m.degree}
                </p>
              </div>
            </div>
            <div className="mt-3 flex items-center gap-2 text-sm">
              <Star className="h-4 w-4 fill-accent text-accent" />
              <span className="font-semibold">{m.rating}</span>
              <span className="text-muted-foreground">
                {fill(t.community.reviewsCount, { count: m.reviews })}
              </span>
            </div>
            <div className="mt-3 flex flex-wrap gap-1.5">
              {m.tags.map((tag) => (
                <Badge key={tag} variant="outline">
                  {tag}
                </Badge>
              ))}
            </div>
            <div className="mt-4 grid grid-cols-2 gap-2 border-t border-border pt-4">
              <div className="rounded-lg p-2 text-center">
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <MessageSquare className="h-3 w-3" /> {t.community.chat}
                </p>
                <p className="font-display text-lg font-bold">${m.chatPrice}</p>
              </div>
              <div className="rounded-lg p-2 text-center">
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <Video className="h-3 w-3" /> {t.community.zoom}
                </p>
                <p className="font-display text-lg font-bold">${m.zoomPrice}</p>
              </div>
            </div>
            <Button asChild variant="hero" size="sm" className="mt-4 w-full">
              <Link to="/mentors/$id" params={{ id: m.id }}>
                {t.community.viewProfileBook}
              </Link>
            </Button>
          </Card>
        ))}
      </div>
    </div>
  );
}

function Community() {
  const { thread } = Route.useSearch();
  const [tab, setTab] = useState("forum");
  const { t } = useAppT();
  // UX only: the server refuses the student directory to providers (403).
  const showStudents = useAuth().user?.role !== "mentor";

  return (
    <AppShell title={t.community.title}>
      <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-cta p-7 text-primary-foreground shadow-glow">
        <h2 className="font-display text-2xl font-extrabold">{t.community.title}</h2>
        <p className="mt-1 text-primary-foreground/85">{t.community.heroBody}</p>
      </div>

      <Tabs value={tab} onValueChange={setTab}>
        <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
          <TabsList>
            <TabsTrigger value="forum">{t.community.tabForum}</TabsTrigger>
            <TabsTrigger value="mentors">{t.community.tabProviders}</TabsTrigger>
            {showStudents && (
              <TabsTrigger value="students">{t.community.tabStudents}</TabsTrigger>
            )}
          </TabsList>
        </div>

        <TabsContent value="forum">
          <Forum initialThreadId={thread} />
        </TabsContent>
        <TabsContent value="mentors">
          <MentorsGrid />
        </TabsContent>
        {showStudents && (
          <TabsContent value="students">
            <StudentsGrid />
          </TabsContent>
        )}
      </Tabs>
    </AppShell>
  );
}
