import { useCallback, useEffect, useMemo, useState } from "react";
import { simplifyInlineMath } from "@/lib/math-text";
import { createFileRoute, Link } from "@tanstack/react-router";
import { Loader2, Share2 } from "lucide-react";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { Button } from "@/components/ui/button";
import { apiRequest, ApiError } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

type SharedSummary = {
  title: string;
  content_html: string | null;
  content_markdown: string | null;
  language: string | null;
  created_at: string | null;
};

export const Route = createFileRoute("/share/$token")({
  head: () => ({
    meta: [
      { title: "Shared summary — Talimi" },
      // Share links are capability URLs: keep them out of search indexes.
      { name: "robots", content: "noindex, nofollow" },
    ],
  }),
  component: SharedSummaryPage,
});

const BLOCKED_TAGS = new Set([
  "SCRIPT",
  "STYLE",
  "IFRAME",
  "OBJECT",
  "EMBED",
  "LINK",
  "META",
  "FORM",
  "BASE",
]);

/** Defence in depth: the API purifies on write; strip anything executable again before rendering. */
function sanitizeSharedHtml(html: string): string {
  if (typeof DOMParser === "undefined") return "";
  const doc = new DOMParser().parseFromString(html, "text/html");
  const walk = (node: Element) => {
    for (const child of Array.from(node.children)) {
      if (BLOCKED_TAGS.has(child.tagName)) {
        child.remove();
        continue;
      }
      for (const attr of Array.from(child.attributes)) {
        const name = attr.name.toLowerCase();
        const value = attr.value.trim().toLowerCase();
        if (
          name.startsWith("on") ||
          ((name === "href" || name === "src" || name === "xlink:href") &&
            /^(javascript|data|vbscript):/.test(value.replace(/\s+/g, "")))
        ) {
          child.removeAttribute(attr.name);
        }
      }
      if (child.tagName === "A") {
        child.setAttribute("rel", "noopener noreferrer nofollow");
        child.setAttribute("target", "_blank");
      }
      walk(child);
    }
  };
  walk(doc.body);
  return doc.body.innerHTML;
}

function escapeHtml(value: string) {
  return value.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
}

function markdownToHtml(markdown: string) {
  return markdown
    .split("\n")
    .filter((line) => line.trim().length > 0)
    .map((line) => {
      const safe = escapeHtml(line)
        .replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>")
        .replace(/\*(.+?)\*/g, "<em>$1</em>");
      if (safe.startsWith("### ")) return `<h4>${safe.slice(4)}</h4>`;
      if (safe.startsWith("## ")) return `<h4>${safe.slice(3)}</h4>`;
      if (safe.startsWith("# ")) return `<h3>${safe.slice(2)}</h3>`;
      if (safe.startsWith("- ") || safe.startsWith("* ")) return `<p>• ${safe.slice(2)}</p>`;
      return `<p>${safe}</p>`;
    })
    .join("");
}

function isRtlSummary(summary: SharedSummary, html: string) {
  const lang = (summary.language ?? "").toLowerCase();
  if (lang === "he" || lang === "ar" || lang.startsWith("he-") || lang.startsWith("ar-")) {
    return true;
  }
  if (lang === "" || lang === "auto") {
    return /[֐-׿؀-ۿ]/.test(summary.content_markdown || html);
  }
  return false;
}

type LoadState =
  | { status: "loading" }
  | { status: "ready"; summary: SharedSummary }
  | { status: "missing" }
  | { status: "error" };

function SharedSummaryPage() {
  const { token } = Route.useParams();
  const { t } = useAppT();
  const [state, setState] = useState<LoadState>({ status: "loading" });

  const load = useCallback(() => {
    setState({ status: "loading" });
    apiRequest<SharedSummary>(`/public/shared/${encodeURIComponent(token)}`, { auth: false })
      .then((summary) => setState({ status: "ready", summary }))
      .catch((cause) =>
        setState(
          cause instanceof ApiError && cause.status === 404
            ? { status: "missing" }
            : { status: "error" },
        ),
      );
  }, [token]);

  useEffect(() => {
    load();
  }, [load]);

  const rendered = useMemo(() => {
    if (state.status !== "ready") return null;
    const raw = state.summary.content_html?.trim()
      ? state.summary.content_html
      : markdownToHtml(state.summary.content_markdown ?? "");
    const html = sanitizeSharedHtml(simplifyInlineMath(raw));
    return { html, rtl: isRtlSummary(state.summary, html) };
  }, [state]);

  return (
    <MarketingShell>
      <section className="py-10 sm:py-16" data-testid="shared-summary-page">
        <div className="mx-auto w-full max-w-3xl px-4 sm:px-6 lg:px-8">
          {state.status === "loading" && (
            <p
              className="flex items-center justify-center gap-2 py-24 text-sm text-muted-foreground"
              role="status"
            >
              <Loader2 className="h-4 w-4 animate-spin" /> {t.studyB5.loading}
            </p>
          )}

          {(state.status === "missing" || state.status === "error") && (
            <div
              className="rounded-2xl border border-border bg-card p-8 text-center"
              data-testid={state.status === "missing" ? "shared-missing" : "shared-error"}
            >
              <h1 className="font-display text-xl font-extrabold">
                {state.status === "missing" ? t.studyB5.notFoundTitle : t.studyB5.errorTitle}
              </h1>
              <p className="mt-2 text-sm text-muted-foreground">
                {state.status === "missing" ? t.studyB5.notFoundBody : t.studyB5.errorBody}
              </p>
              <div className="mt-5 flex justify-center">
                {state.status === "error" ? (
                  <Button onClick={load}>{t.studyB5.retry}</Button>
                ) : (
                  <Button asChild>
                    <Link to="/">{t.studyB5.home}</Link>
                  </Button>
                )}
              </div>
            </div>
          )}

          {state.status === "ready" && rendered && (
            <article data-testid="shared-summary">
              <p className="inline-flex items-center gap-1.5 rounded-full bg-primary/10 px-3 py-1 text-xs font-semibold text-primary">
                <Share2 className="h-3.5 w-3.5" /> {t.studyB5.sharedBadge}
              </p>
              <h1
                className="mt-3 break-words font-display text-2xl font-extrabold sm:text-3xl"
                dir="auto"
                data-testid="shared-title"
              >
                {state.summary.title}
              </h1>
              <p className="mt-1 text-xs text-muted-foreground">{t.studyB5.sharedBy}</p>
              {rendered.html.trim() ? (
                <div
                  dir={rendered.rtl ? "rtl" : "ltr"}
                  style={{ textAlign: rendered.rtl ? "right" : undefined }}
                  data-testid="shared-content"
                  className="mt-6 space-y-3 break-words rounded-lg text-sm leading-relaxed text-foreground/90 sm:text-base [&_blockquote]:max-w-full [&_h3]:font-display [&_h3]:text-lg [&_h3]:font-extrabold [&_h4]:pt-2 [&_h4]:font-display [&_h4]:text-base [&_h4]:font-bold [&_img]:h-auto [&_img]:max-w-full [&_mark]:rounded [&_mark]:bg-primary/30 [&_mark]:px-0.5 [&_pre]:max-w-full [&_pre]:whitespace-pre-wrap [&_pre]:break-words [&_table]:mt-2 [&_table]:w-full [&_table]:max-w-full [&_table]:table-fixed [&_table]:border-collapse [&_td]:break-words [&_td]:border [&_td]:p-1.5 [&_td]:align-top [&_th]:break-words [&_th]:border [&_th]:p-1.5 [&_ol]:ps-5 [&_ul]:ps-5"
                  dangerouslySetInnerHTML={{ __html: rendered.html }}
                />
              ) : (
                <p className="mt-6 text-sm text-muted-foreground">{t.studyB5.emptyBody}</p>
              )}
              <div className="mt-10 rounded-2xl border border-border bg-card p-5 text-center">
                <p className="text-sm font-semibold">{t.studyB5.cta}</p>
                <Button asChild className="mt-3">
                  <Link to="/">{t.studyB5.home}</Link>
                </Button>
              </div>
            </article>
          )}
        </div>
      </section>
    </MarketingShell>
  );
}
