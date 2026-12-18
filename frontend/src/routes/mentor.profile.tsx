import { AvailabilitySummaryCard } from "@/components/mentor/AvailabilitySummaryCard";
import { zoneLabel } from "@/lib/timezone";
import { createFileRoute, Link } from "@tanstack/react-router";
import { languageName } from "@/lib/language-names";
import { useQuery } from "@tanstack/react-query";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Star,
  MessageSquare,
  Video,
  GraduationCap,
  BookOpen,
  Globe,
  CheckCircle2,
  Pencil,
  Eye,
  Loader2,
} from "lucide-react";
import { mentorApi } from "@/lib/mentor-api";
import { reviewsApi, initialsOf, AVATAR_TINTS } from "@/lib/sessions-api";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/profile")({
  head: () => ({
    meta: [
      { title: "Public Profile — Provider — Talimi" },
      {
        name: "description",
        content: "Preview and edit how your mentor profile appears to students.",
      },
      { property: "og:title", content: "Public Profile — Provider — Talimi" },
      {
        property: "og:description",
        content: "Preview and edit how your mentor profile appears to students.",
      },
      { property: "og:type", content: "profile" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: MentorPublicProfile,
});

function MentorPublicProfile() {
  const { t, lang } = useAppT();
  const {
    data: profile,
    isLoading,
    isError,
  } = useQuery({
    queryKey: ["mentor", "my-profile"],
    queryFn: () => mentorApi.myProfile(),
  });

  const { data: reviews } = useQuery({
    queryKey: ["mentor", "my-reviews"],
    queryFn: () => reviewsApi.list({ mine: true }),
  });

  const approved = (reviews ?? []).filter((r) => r.status === "published");

  return (
    <AppShell
      title={t.mentorProfile.pageTitle}
      role="mentor"
      activeLabel="Public profile"
      action={
        <Button asChild variant="outline" size="sm" className="gap-1.5">
          <Link to="/mentor/settings">
            <Pencil className="h-4 w-4" />{" "}
            <span>{t.mentorProfile.edit}</span>
          </Link>
        </Button>
      }
    >
      <Card className="mb-6 flex items-center gap-2 border-border/70 bg-secondary/40 p-3 text-sm text-muted-foreground shadow-soft">
        <Eye className="h-4 w-4" /> {t.mentorProfile.previewHint}
      </Card>

      {isLoading && (
        <div className="flex items-center gap-2 text-muted-foreground">
          <Loader2 className="h-4 w-4 animate-spin" /> {t.mentorProfile.loading}
        </div>
      )}

      {isError && !isLoading && (
        <Card className="border-border/70 p-6 text-muted-foreground shadow-soft">
          {t.mentorProfile.loadErrorBefore}{" "}
          <Link to="/mentor/settings" className="text-primary underline">
            {t.mentorProfile.loadErrorLink}
          </Link>
          {t.mentorProfile.loadErrorAfter}
        </Card>
      )}

      {profile && (
        <div className="grid gap-6 lg:grid-cols-3">
          <div className="lg:col-span-2 space-y-6">
            <Card className="overflow-hidden border-border/70 shadow-soft">
              <div className="h-24 bg-gradient-hero" />
              <div className="-mt-10 px-6 pb-6">
                <Avatar className="h-20 w-20 border-4 border-card">
                  <AvatarFallback className="bg-chart-1 text-2xl font-bold text-primary-foreground">
                    {profile.initials ?? initialsOf(profile.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="mt-3 flex flex-wrap items-center gap-2">
                  <h2 className="font-display text-2xl font-extrabold">{profile.name}</h2>
                  {profile.verification_status === "approved" && (
                    <Badge variant="secondary" className="gap-1">
                      <CheckCircle2 className="h-3 w-3" /> {t.mentorProfile.verified}
                    </Badge>
                  )}
                </div>
                <p className="text-muted-foreground">
                  {profile.profession ?? t.mentorProfile.provider}
                </p>
                <div className="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm text-muted-foreground">
                  {profile.field && (
                    <span className="flex items-center gap-1.5">
                      <BookOpen className="h-4 w-4" /> {profile.field}
                    </span>
                  )}
                  {(profile.degree || profile.university) && (
                    <span className="flex items-center gap-1.5">
                      <GraduationCap className="h-4 w-4" />{" "}
                      {[profile.degree, profile.university].filter(Boolean).join(", ")}
                    </span>
                  )}
                  {!!profile.languages?.length && (
                    <span className="flex items-center gap-1.5">
                      <Globe className="h-4 w-4" />{" "}
                      {profile.languages.map((l) => languageName(l, lang)).join(", ")}
                    </span>
                  )}
                </div>
                <div className="mt-4 flex flex-wrap gap-2">
                  {(profile.tags ?? []).map((tag) => (
                    <Badge key={tag} variant="outline">
                      {tag}
                    </Badge>
                  ))}
                </div>
              </div>
            </Card>

            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="mb-2 text-lg font-bold">{t.mentorProfile.about}</h3>
              <p className="text-muted-foreground">{profile.bio ?? t.mentorProfile.noBio}</p>
            </Card>

            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="mb-4 text-lg font-bold">
                {fill(t.mentorProfile.reviews, { count: approved.length })}
              </h3>
              {approved.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t.mentorProfile.noReviews}</p>
              ) : (
                <div className="space-y-4">
                  {approved.map((r, i) => (
                    <div key={r.id} className="flex items-start gap-3">
                      <Avatar className="h-9 w-9 shrink-0">
                        <AvatarFallback
                          className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} text-xs font-bold text-primary-foreground`}
                        >
                          {initialsOf(r.student?.name)}
                        </AvatarFallback>
                      </Avatar>
                      <div>
                        <div className="flex items-center gap-2">
                          <p className="font-medium">
                            {r.student?.name ?? t.mentorProfile.student}
                          </p>
                          <div className="flex gap-0.5">
                            {Array.from({ length: r.rating }).map((_, s) => (
                              <Star key={s} className="h-3.5 w-3.5 fill-chart-4 text-chart-4" />
                            ))}
                          </div>
                        </div>
                        {r.comment && <p className="text-sm text-muted-foreground">{r.comment}</p>}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </Card>
          </div>

          <div className="space-y-6">
            <Card className="border-border/70 p-6 shadow-soft">
              <div className="flex items-center gap-4">
                <div className="text-center">
                  <p className="text-3xl font-extrabold">{(profile.rating ?? 0).toFixed(1)}</p>
                  <div className="flex justify-center gap-0.5">
                    {Array.from({ length: 5 }).map((_, i) => (
                      <Star
                        key={i}
                        className={`h-3.5 w-3.5 ${i < Math.round(profile.rating ?? 0) ? "fill-chart-4 text-chart-4" : "text-muted-foreground/30"}`}
                      />
                    ))}
                  </div>
                  <p className="mt-1 text-xs text-muted-foreground">
                    {fill(t.mentorProfile.reviewsCount, {
                      count: profile.reviews ?? approved.length,
                    })}
                  </p>
                </div>
              </div>
            </Card>

            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="mb-4 font-bold">{t.mentorProfile.services}</h3>
              <div className="space-y-3">
                <div className="flex items-center justify-between rounded-xl border border-border/70 p-3">
                  <span className="flex items-center gap-2 text-sm font-medium">
                    <MessageSquare className="h-4 w-4 text-primary" />{" "}
                    {t.mentorProfile.chatQuestion}
                  </span>
                  <span className="font-bold">${profile.chat_price ?? 0}</span>
                </div>
                <div className="flex items-center justify-between rounded-xl border border-border/70 p-3">
                  <span className="flex items-center gap-2 text-sm font-medium">
                    <Video className="h-4 w-4 text-primary" /> {t.mentorProfile.zoomCall}
                  </span>
                  <span className="font-bold">${profile.zoom_price ?? 0}</span>
                </div>
              </div>
              <Button asChild variant="hero" className="mt-4 w-full">
                <Link to="/mentors/$id" params={{ id: String(profile.id) }}>
                  {t.mentorProfile.viewInMarketplace}
                </Link>
              </Button>
            </Card>
            <AvailabilitySummaryCard timezone={profile.timezone ? zoneLabel(profile.timezone, lang as "en" | "ar" | "he") : null} />
          </div>
        </div>
      )}
    </AppShell>
  );
}
