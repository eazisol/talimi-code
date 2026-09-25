import { useEffect, useMemo, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import {
  Search,
  GraduationCap,
  BookOpen,
  Star,
  MessageSquare,
  Video,
  Building2,
  Award,
} from "lucide-react";
import { type Mentor } from "@/lib/mentors";
import { loadMentors } from "@/lib/mentor-api";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentors/")({
  head: () => ({ meta: [{ title: "Find your service provider — Talimi" }] }),
  component: Mentors,
});

function Mentors() {
  const { t } = useAppT();
  const [all, setAll] = useState<Mentor[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState("");
  const [major, setMajor] = useState("All majors");
  const [uni, setUni] = useState("All universities");
  const [degree, setDegree] = useState("All degrees");
  const [service, setService] = useState<"all" | "chat" | "zoom">("all");

  useEffect(() => {
    let active = true;
    loadMentors().then(({ mentors }) => {
      if (!active) return;
      setAll(mentors);
      setLoading(false);
    });
    return () => {
      active = false;
    };
  }, []);

  const MAJORS = useMemo(
    () => ["All majors", ...Array.from(new Set(all.map((m) => m.field).filter(Boolean)))],
    [all],
  );
  const UNIVERSITIES = useMemo(
    () => [
      "All universities",
      ...Array.from(new Set(all.map((m) => m.university).filter(Boolean))),
    ],
    [all],
  );
  const DEGREES = useMemo(
    () => ["All degrees", ...Array.from(new Set(all.map((m) => m.degree).filter(Boolean)))],
    [all],
  );

  const list = all.filter((m) => {
    const matchesQ =
      m.name.toLowerCase().includes(q.toLowerCase()) ||
      m.field.toLowerCase().includes(q.toLowerCase()) ||
      m.tags.some((t) => t.toLowerCase().includes(q.toLowerCase()));
    const matchesMajor = major === "All majors" || m.field === major;
    const matchesUni = uni === "All universities" || m.university === uni;
    const matchesDegree = degree === "All degrees" || m.degree === degree;
    return matchesQ && matchesMajor && matchesUni && matchesDegree;
  });

  return (
    <AppShell title={t.providers.title} activeLabel="Mentors">
      <div className="mb-6">
        <p className="text-muted-foreground">{t.providers.intro}</p>
      </div>

      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="relative mb-3">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t.providers.searchPlaceholder}
            className="h-10 ps-9"
          />
        </div>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Select value={major} onValueChange={setMajor}>
            <SelectTrigger>
              <div className="flex items-center gap-2">
                <BookOpen className="h-4 w-4 text-muted-foreground" />
                <SelectValue />
              </div>
            </SelectTrigger>
            <SelectContent>
              {MAJORS.map((m) => (
                <SelectItem key={m} value={m}>
                  {m === "All majors" ? t.providers.allMajors : m}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select value={uni} onValueChange={setUni}>
            <SelectTrigger>
              <div className="flex items-center gap-2">
                <Building2 className="h-4 w-4 text-muted-foreground" />
                <SelectValue />
              </div>
            </SelectTrigger>
            <SelectContent>
              {UNIVERSITIES.map((u) => (
                <SelectItem key={u} value={u}>
                  {u === "All universities" ? t.providers.allUniversities : u}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select value={degree} onValueChange={setDegree}>
            <SelectTrigger>
              <div className="flex items-center gap-2">
                <Award className="h-4 w-4 text-muted-foreground" />
                <SelectValue />
              </div>
            </SelectTrigger>
            <SelectContent>
              {DEGREES.map((d) => (
                <SelectItem key={d} value={d}>
                  {d === "All degrees" ? t.providers.allDegrees : d}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select value={service} onValueChange={(v) => setService(v as typeof service)}>
            <SelectTrigger>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t.providers.anyService}</SelectItem>
              <SelectItem value="chat">{t.providers.chat}</SelectItem>
              <SelectItem value="zoom">{t.providers.zoomCall}</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      <p className="mb-4 text-sm text-muted-foreground">
        {loading ? t.providers.loading : fill(t.providers.found, { count: list.length })}
      </p>

      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {list.map((m) => (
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
                {fill(t.providers.reviewsCount, { count: m.reviews })}
              </span>
            </div>
            <div className="mt-3 flex flex-wrap gap-1.5">
              {m.tags.map((t) => (
                <Badge key={t} variant="outline">
                  {t}
                </Badge>
              ))}
            </div>
            <div className="mt-4 grid grid-cols-2 gap-2 border-t border-border pt-4">
              <div
                className={`rounded-lg p-2 text-center ${service === "chat" ? "bg-secondary" : ""}`}
              >
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <MessageSquare className="h-3 w-3" /> {t.providers.chat}
                </p>
                <p className="font-display text-lg font-bold">${m.chatPrice}</p>
              </div>
              <div
                className={`rounded-lg p-2 text-center ${service === "zoom" ? "bg-secondary" : ""}`}
              >
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <Video className="h-3 w-3" /> {t.providers.zoom}
                </p>
                <p className="font-display text-lg font-bold">${m.zoomPrice}</p>
              </div>
            </div>
            <div className="mt-4 grid grid-cols-2 gap-2">
              <Button asChild variant="hero" size="sm">
                <Link to="/mentors/$id" params={{ id: m.id }}>
                  {t.providers.viewProfileBook}
                </Link>
              </Button>
              <Button asChild variant="outline" size="sm">
                <Link to="/messages" search={{ mentor: m.id } as never}>
                  <MessageSquare className="h-4 w-4" /> {t.providers.openChat}
                </Link>
              </Button>
            </div>
          </Card>
        ))}
      </div>

      {list.length === 0 && (
        <div className="grid place-items-center py-20 text-center text-muted-foreground">
          {t.providers.noMatch}
        </div>
      )}
    </AppShell>
  );
}
