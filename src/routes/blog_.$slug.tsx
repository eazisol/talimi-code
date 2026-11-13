import { createFileRoute, Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { ArrowLeft, ArrowRight } from "lucide-react";
import { fetchBlogPost } from "@/lib/admin-api";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/blog_/$slug")({
  head: () => ({
    meta: [
      { title: "Blog — Talimi" },
      { name: "description", content: "Study tips, AI learning guides and product updates." },
    ],
  }),
  component: BlogArticle,
});

function BlogArticle() {
  const { slug } = Route.useParams();
  const { t, dir } = useAppT();
  const ta = t.blogArticle;
  const { data: post, isLoading } = useQuery({
    queryKey: ["blog", slug],
    queryFn: () => fetchBlogPost(slug),
    retry: false,
  });
  const Back = dir === "rtl" ? ArrowRight : ArrowLeft;

  return (
    <MarketingShell>
      <article className="mx-auto max-w-3xl px-4 py-12 sm:px-6 lg:px-8">
        <Button asChild variant="ghost" size="sm" className="mb-6 gap-1.5">
          <Link to="/blog">
            <Back className="h-4 w-4" /> {ta.back}
          </Link>
        </Button>
        {isLoading && <p className="text-muted-foreground">{ta.loading}</p>}
        {!isLoading && !post && (
          <div data-testid="blog-not-found">
            <h1 className="text-2xl font-bold">{ta.notFoundTitle}</h1>
            <p className="mt-2 text-muted-foreground">{ta.notFoundBody}</p>
          </div>
        )}
        {post && (
          <>
            <Badge variant="secondary">{post.category}</Badge>
            <h1 className="mt-4 font-display text-3xl font-extrabold tracking-tight sm:text-4xl">
              {post.title}
            </h1>
            <p className="mt-3 text-sm text-muted-foreground">
              {post.author ? `${fill(ta.by, { author: post.author })} · ` : ""}
              {fill(ta.minRead, { count: post.read_minutes ?? 4 })}
              {post.published_at ? ` · ${post.published_at}` : ""}
            </p>
            {/* Rendered as text, never as HTML: the body is untrusted content. */}
            <div
              data-testid="blog-body"
              className="mt-8 whitespace-pre-wrap break-words text-base leading-8"
            >
              {post.body ?? post.excerpt ?? ""}
            </div>
          </>
        )}
      </article>
    </MarketingShell>
  );
}
