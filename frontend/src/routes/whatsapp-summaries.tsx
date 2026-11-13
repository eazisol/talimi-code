import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Input } from "@/components/ui/input";
import {
  MessagesSquare,
  Search,
  Filter,
  ArrowRight,
  MessageSquare,
  Clock,
  Users,
  FileText,
  Download,
} from "lucide-react";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/whatsapp-summaries")({
  head: () => ({
    meta: [
      { title: "WhatsApp Summaries — Talimi" },
      {
        name: "description",
        content: "Catch up on summaries shared in your WhatsApp study groups.",
      },
      { property: "og:title", content: "WhatsApp Summaries — Talimi" },
      {
        property: "og:description",
        content: "Catch up on summaries shared in your WhatsApp study groups.",
      },
    ],
  }),
  component: WhatsAppSummaries,
});

const groups = [
  { id: "g1", name: "Biology 101 — TAU", members: 42, summaries: 8, color: "bg-chart-1" },
  { id: "g2", name: "CS Algorithms Circle", members: 128, summaries: 15, color: "bg-chart-3" },
  { id: "g3", name: "Pre-Med Support", members: 34, summaries: 5, color: "bg-chart-2" },
  { id: "g4", name: "Study Tips & Productivity", members: 210, summaries: 22, color: "bg-chart-4" },
];

const summaries = [
  {
    id: "ws-1",
    title: "Cell structure overview",
    group: "Biology 101 — TAU",
    preview:
      "A concise summary of cell organelles, membrane structure, and transport mechanisms...",
    date: "Today, 09:14",
    type: "Auto-summary",
    pages: 2,
  },
  {
    id: "ws-2",
    title: "Big-O notation cheat sheet",
    group: "CS Algorithms Circle",
    preview: "Quick reference for common time complexities: O(1), O(log n), O(n), O(n log n)...",
    date: "Yesterday, 18:42",
    type: "Shared note",
    pages: 1,
  },
  {
    id: "ws-3",
    title: "MCAT amino acids — mnemonic",
    group: "Pre-Med Support",
    preview: "Memorable phrases for essential amino acids and their properties...",
    date: "Yesterday, 11:20",
    type: "Flashcards",
    pages: 3,
  },
  {
    id: "ws-4",
    title: "Spaced repetition schedule",
    group: "Study Tips & Productivity",
    preview: "Weekly review calendar using Anki intervals for long-term retention...",
    date: "2 days ago",
    type: "Guide",
    pages: 4,
  },
  {
    id: "ws-5",
    title: "Organic chemistry functional groups",
    group: "Biology 101 — TAU",
    preview: "Visual table of functional groups, naming rules, and common reactions...",
    date: "3 days ago",
    type: "Auto-summary",
    pages: 2,
  },
];

function WhatsAppIcon() {
  return (
    <svg viewBox="0 0 24 24" className="h-5 w-5 fill-current" aria-hidden="true">
      <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.893c0 2.096.547 4.142 1.588 5.955L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413Z" />
    </svg>
  );
}

function WhatsAppSummaries() {
  const { t } = useAppT();
  const [q, setQ] = useState("");
  const [selectedGroup, setSelectedGroup] = useState<string | "all">("all");

  const filtered = summaries.filter((s) => {
    const matchesGroup =
      selectedGroup === "all" || s.group === groups.find((g) => g.id === selectedGroup)?.name;
    const matchesQ =
      !q.trim() ||
      s.title.toLowerCase().includes(q.toLowerCase()) ||
      s.group.toLowerCase().includes(q.toLowerCase());
    return matchesGroup && matchesQ;
  });

  return (
    <AppShell title={t.whatsapp.title} activeLabel="WhatsApp Summaries">
      {/* Hero */}
      <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-cta p-7 text-primary-foreground shadow-glow">
        <div className="flex items-center gap-3">
          <div className="grid h-12 w-12 place-items-center rounded-xl bg-background text-primary">
            <WhatsAppIcon />
          </div>
          <div>
            <h2 className="font-display text-2xl font-extrabold">{t.whatsapp.title}</h2>
            <p className="mt-1 text-primary-foreground/85">{t.whatsapp.heroBody}</p>
          </div>
        </div>
        <div className="mt-5 flex flex-wrap items-center gap-3">
          <Button size="sm" className="bg-background text-primary hover:bg-background/90">
            <MessagesSquare className="me-2 h-4 w-4" /> {t.whatsapp.connect}
          </Button>
          <Badge className="bg-background/20 text-primary-foreground hover:bg-background/20">
            {t.whatsapp.comingSoon}
          </Badge>
        </div>
      </div>

      {/* Group filter */}
      <div className="mb-6 flex flex-wrap items-center gap-2">
        <button
          onClick={() => setSelectedGroup("all")}
          className={`rounded-full px-3.5 py-1.5 text-sm font-medium transition-colors ${selectedGroup === "all" ? "bg-primary text-primary-foreground" : "bg-secondary text-foreground hover:bg-secondary/80"}`}
        >
          {t.whatsapp.allGroups}
        </button>
        {groups.map((g) => (
          <button
            key={g.id}
            onClick={() => setSelectedGroup(g.id)}
            className={`flex items-center gap-2 rounded-full px-3.5 py-1.5 text-sm font-medium transition-colors ${selectedGroup === g.id ? "bg-primary text-primary-foreground" : "bg-secondary text-foreground hover:bg-secondary/80"}`}
          >
            <span className={`h-2 w-2 rounded-full ${g.color}`} />
            {g.name}
          </button>
        ))}
      </div>

      {/* Search & stats */}
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div className="relative w-full max-w-sm">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t.whatsapp.searchPlaceholder}
            className="h-9 ps-9"
          />
        </div>
        <div className="flex items-center gap-3 text-sm text-muted-foreground">
          <span className="flex items-center gap-1">
            <FileText className="h-4 w-4" />{" "}
            {fill(t.whatsapp.summariesCount, { count: summaries.length })}
          </span>
          <span className="flex items-center gap-1">
            <Users className="h-4 w-4" />{" "}
            {fill(t.whatsapp.membersCount, { count: groups.reduce((n, g) => n + g.members, 0) })}
          </span>
        </div>
      </div>

      {/* Group cards */}
      <div className="mb-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {groups.map((g) => (
          <Card
            key={g.id}
            className="border-border/70 p-5 shadow-soft transition-all hover:-translate-y-0.5 hover:shadow-card"
          >
            <div className="flex items-start gap-3">
              <Avatar className="h-10 w-10">
                <AvatarFallback className={`${g.color} text-primary-foreground`}>
                  <MessagesSquare className="h-4 w-4" />
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1">
                <p className="truncate font-semibold">{g.name}</p>
                <p className="text-xs text-muted-foreground">
                  {fill(t.whatsapp.groupMeta, { members: g.members, summaries: g.summaries })}
                </p>
              </div>
            </div>
            <Button
              variant="soft"
              size="sm"
              className="mt-4 w-full"
              onClick={() => setSelectedGroup(g.id)}
            >
              {t.whatsapp.viewSummaries} <ArrowRight className="ms-1 h-3.5 w-3.5 rtl:rotate-180" />
            </Button>
          </Card>
        ))}
      </div>

      {/* Summary list */}
      <div className="space-y-3">
        {filtered.length === 0 && (
          <Card className="border-border/70 p-8 text-center shadow-soft">
            <MessageSquare className="mx-auto h-8 w-8 text-muted-foreground" />
            <p className="mt-3 font-semibold">{t.whatsapp.noResultsTitle}</p>
            <p className="text-sm text-muted-foreground">{t.whatsapp.noResultsBody}</p>
          </Card>
        )}
        {filtered.map((s) => (
          <Card
            key={s.id}
            className="flex flex-col gap-4 border-border/70 p-5 shadow-soft sm:flex-row sm:items-center"
          >
            <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
              <FileText className="h-5 w-5" />
            </div>
            <div className="min-w-0 flex-1">
              <div className="flex flex-wrap items-center gap-2">
                <h3 className="font-semibold">{s.title}</h3>
                <Badge variant="secondary" className="text-[10px]">
                  {s.type}
                </Badge>
              </div>
              <p className="mt-0.5 text-sm text-muted-foreground">{s.group}</p>
              <p className="mt-2 text-sm text-muted-foreground">{s.preview}</p>
              <div className="mt-2 flex flex-wrap items-center gap-3 text-xs text-muted-foreground">
                <span className="flex items-center gap-1">
                  <Clock className="h-3.5 w-3.5" /> {s.date}
                </span>
                <span>
                  {s.pages > 1
                    ? fill(t.whatsapp.pagesMany, { count: s.pages })
                    : t.whatsapp.pageOne}
                </span>
              </div>
            </div>
            <div className="flex shrink-0 gap-2">
              <Button asChild variant="outline" size="sm">
                <Link to="/summaries/$id" params={{ id: s.id }}>
                  {t.whatsapp.open}
                </Link>
              </Button>
              <Button variant="ghost" size="icon" title={t.whatsapp.downloadPdf}>
                <Download className="h-4 w-4" />
              </Button>
            </div>
          </Card>
        ))}
      </div>
    </AppShell>
  );
}
