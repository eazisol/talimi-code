import { useEffect, useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { toast } from "sonner";
import { messagesApi } from "@/lib/sessions-api";
import { errorMessage } from "@/lib/api";
import { useInfiniteQuery, useQuery } from "@tanstack/react-query";
import { z } from "zod";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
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
  Languages,
  Loader2,
} from "lucide-react";
import { mentorApi, toMentor, type MentorQuery } from "@/lib/mentor-api";
import { fill, useAppT } from "@/lib/i18n-app";

// Deep links (assistant handoff, shared URLs) may carry numeric-looking or malformed values:
// TanStack parses "?q=2024" as a number, so each param is coerced to a string and a bad value is
// dropped instead of crashing the page.
const searchText = z
  .union([z.string(), z.number()])
  .transform((v) => String(v).trim())
  .optional()
  .catch(undefined);

const mentorSearch = z.object({
  q: searchText,
  field: searchText,
  language: searchText,
  university: searchText,
  degree: searchText,
});

export const Route = createFileRoute("/mentors/")({
  head: () => ({ meta: [{ title: "Find your service provider — Talimi" }] }),
  validateSearch: (search: Record<string, unknown>) => mentorSearch.parse(search),
  component: Mentors,
});

const ALL = "__all__";
const PAGE_SIZE = 12;

function Mentors() {
  const { t } = useAppT();
  const navigate = useNavigate();
  // Client feedback M-1: resolve the CHOSEN provider to its conversation (open or create) before navigating.
  // The Messages page only understands ?c=<conversation id>, so a bare provider id used to open the default chat.
  async function openChat(slug: string, name: string) {
    try {
      const conversation = await messagesApi.start({ mentor: slug, subject: name });
      navigate({ to: "/messages", search: { c: conversation?.id } as never });
    } catch (cause) {
      toast.error(errorMessage(cause, t.providerProfile.chatError));
    }
  }
  const tm = t.mentorB4;
  const initial = Route.useSearch();
  const [q, setQ] = useState(initial.q ?? "");
  const [debouncedQ, setDebouncedQ] = useState(initial.q ?? "");
  const [major, setMajor] = useState(initial.field || ALL);
  const [uni, setUni] = useState(initial.university || ALL);
  const [degree, setDegree] = useState(initial.degree || ALL);
  const [language, setLanguage] = useState(initial.language || ALL);
  const [availableOnly, setAvailableOnly] = useState(false);

  useEffect(() => {
    const id = setTimeout(() => setDebouncedQ(q.trim()), 300);
    return () => clearTimeout(id);
  }, [q]);

  // Filters are applied by the API so every page of the directory is searchable.
  const query: MentorQuery = {
    q: debouncedQ || undefined,
    field: major === ALL ? undefined : major,
    university: uni === ALL ? undefined : uni,
    degree: degree === ALL ? undefined : degree,
    language: language === ALL ? undefined : language,
    available: availableOnly || undefined,
    per_page: PAGE_SIZE,
  };

  const options = useQuery({
    queryKey: ["mentors", "filters"],
    queryFn: () => mentorApi.filters(),
  });

  const directory = useInfiniteQuery({
    queryKey: ["mentors", "directory", query],
    initialPageParam: 1,
    queryFn: ({ pageParam }) => mentorApi.listPage({ ...query, page: pageParam }),
    getNextPageParam: (last) => (last.page < last.lastPage ? last.page + 1 : undefined),
  });

  const pages = directory.data?.pages ?? [];
  const list = pages.flatMap((p) => p.mentors).map((dto, i) => toMentor(dto, i));
  const total = pages[0]?.total ?? 0;
  const loading = directory.isLoading;

  const MAJORS = options.data?.fields ?? [];
  const UNIVERSITIES = options.data?.universities ?? [];
  const DEGREES = options.data?.degrees ?? [];
  const LANGUAGES = options.data?.languages ?? [];

  return (
    <AppShell title={t.providers.title} activeLabel="Providers" role="auto">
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
            aria-label={t.providers.searchPlaceholder}
            data-testid="mentor-search"
            className="h-10 ps-9"
          />
        </div>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <Select value={major} onValueChange={setMajor}>
            <SelectTrigger data-testid="filter-major">
              <div className="flex items-center gap-2">
                <BookOpen className="h-4 w-4 text-muted-foreground" />
                <SelectValue />
              </div>
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL}>{t.providers.allMajors}</SelectItem>
              {MAJORS.map((m) => (
                <SelectItem key={m} value={m}>
                  {m}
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
              <SelectItem value={ALL}>{t.providers.allUniversities}</SelectItem>
              {UNIVERSITIES.map((u) => (
                <SelectItem key={u} value={u}>
                  {u}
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
              <SelectItem value={ALL}>{t.providers.allDegrees}</SelectItem>
              {DEGREES.map((d) => (
                <SelectItem key={d} value={d}>
                  {d}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-4">
          <div className="w-full sm:w-64">
            <Select value={language} onValueChange={setLanguage}>
              <SelectTrigger aria-label={tm.language} data-testid="filter-language">
                <div className="flex items-center gap-2">
                  <Languages className="h-4 w-4 text-muted-foreground" />
                  <SelectValue />
                </div>
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{tm.allLanguages}</SelectItem>
                {LANGUAGES.map((l) => (
                  <SelectItem key={l} value={l}>
                    {l}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <Switch
              checked={availableOnly}
              onCheckedChange={setAvailableOnly}
              data-testid="filter-available"
            />
            {tm.availableOnly}
          </label>
        </div>
      </Card>

      <p className="mb-4 text-sm text-muted-foreground" data-testid="mentor-count">
        {loading ? t.providers.loading : fill(t.providers.found, { count: total })}
      </p>
      {directory.isError && (
        <p role="alert" className="mb-4 text-sm text-destructive">
          {tm.loadFailed}
        </p>
      )}

      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {list.map((m) => (
          <Card
            key={m.id}
            data-testid="mentor-card"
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
              <div className="rounded-lg p-2 text-center">
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <MessageSquare className="h-3 w-3" /> {t.providers.chat}
                </p>
                <p className="font-display text-lg font-bold">${m.chatPrice}</p>
              </div>
              <div className="rounded-lg p-2 text-center">
                <p className="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                  <Video className="h-3 w-3" /> {t.providers.zoom}
                </p>
                <p className="font-display text-lg font-bold">${m.zoomPrice}</p>
              </div>
            </div>
            <div className="mt-4 grid grid-cols-2 gap-2">
              <Button asChild variant="hero" size="sm" className="h-auto min-h-9 whitespace-normal py-2 text-center">
                <Link to="/mentors/$id" params={{ id: m.id }}>
                  {t.providers.viewProfileBook}
                </Link>
              </Button>
              <Button variant="outline" size="sm" onClick={() => openChat(m.id, m.name)}>
                <MessageSquare className="h-4 w-4" /> {t.providers.openChat}
              </Button>
            </div>
          </Card>
        ))}
      </div>

      {directory.hasNextPage && (
        <div className="mt-6 grid place-items-center">
          <Button
            variant="outline"
            data-testid="mentor-load-more"
            disabled={directory.isFetchingNextPage}
            onClick={() => void directory.fetchNextPage()}
          >
            {directory.isFetchingNextPage ? (
              <>
                <Loader2 className="h-4 w-4 animate-spin" /> {tm.loadingMore}
              </>
            ) : (
              tm.loadMore
            )}
          </Button>
        </div>
      )}

      {!loading && list.length === 0 && (
        <div className="grid place-items-center py-20 text-center text-muted-foreground">
          {t.providers.noMatch}
        </div>
      )}
    </AppShell>
  );
}
