import { useEffect, useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Search, PenSquare } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import {
  createBlogPost,
  deleteBlogPost,
  fetchBlogPosts,
  updateBlogPost,
  type BlogPostRow,
} from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/blog")({
  head: () => ({
    meta: [
      { title: "Blog — Admin — Talimi" },
      {
        name: "description",
        content: "Write and manage articles published to the Talimi website.",
      },
    ],
  }),
  component: BlogAdmin,
});

const statusColor: Record<string, string> = {
  published: "bg-success text-primary-foreground",
  draft: "bg-secondary text-foreground",
  archived: "bg-chart-4 text-primary-foreground",
};

const blogStatusLabel = (t: AppDict, status: string) =>
  status === "published"
    ? t.adminBlog.published
    : status === "draft"
      ? t.adminBlog.draft
      : status === "archived"
        ? t.adminBlog.archived
        : status;

type Draft = {
  title: string;
  slug: string;
  category: string;
  status: BlogPostRow["status"];
  excerpt: string;
  body: string;
};

const EMPTY: Draft = {
  title: "",
  slug: "",
  category: "Product",
  status: "draft",
  excerpt: "",
  body: "",
};

function BlogAdmin() {
  const { t } = useAppT();
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("all");
  const [edit, setEdit] = useState<BlogPostRow | null>(null);
  const [add, setAdd] = useState(false);

  const qc = useQueryClient();
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "blog"],
    queryFn: () => fetchBlogPosts(true),
  });
  const invalidate = () => qc.invalidateQueries({ queryKey: ["admin", "blog"] });

  const save = useMutation({
    mutationFn: ({ id, values }: { id?: number; values: Draft }) =>
      id ? updateBlogPost(id, values) : createBlogPost(values),
    onSuccess: () => {
      toast.success(t.adminBlog.saved);
      invalidate();
      setEdit(null);
      setAdd(false);
    },
    onError: (e) => toast.error(errorMessage(e, t.adminBlog.saveError)),
  });

  const remove = useMutation({
    mutationFn: (id: number) => deleteBlogPost(id),
    onSuccess: () => {
      toast.success(t.adminBlog.deleted);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminBlog.deleteError)),
  });

  const rows = useMemo(() => {
    const list = data ?? [];
    const q = search.trim().toLowerCase();
    return list.filter((a) => {
      if (q && !(a.title.toLowerCase().includes(q) || (a.author ?? "").toLowerCase().includes(q)))
        return false;
      if (status !== "all" && a.status !== status) return false;
      return true;
    });
  }, [data, search, status]);

  return (
    <AppShell
      title={t.adminBlog.pageTitle}
      role="admin"
      activeLabel="Blog"
      action={
        <Button variant="hero" size="sm" className="gap-1.5" onClick={() => setAdd(true)}>
          <PenSquare className="h-4 w-4" />{" "}
          <span className="hidden sm:inline">{t.adminBlog.newArticle}</span>
        </Button>
      }
    >
      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="grid gap-3 md:grid-cols-3">
          <div className="relative md:col-span-2">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={t.adminBlog.searchPlaceholder}
              className="ps-9"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>
          <Select value={status} onValueChange={setStatus}>
            <SelectTrigger>
              <SelectValue placeholder={t.adminBlog.status} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t.adminBlog.allStatuses}</SelectItem>
              <SelectItem value="published">{t.adminBlog.published}</SelectItem>
              <SelectItem value="draft">{t.adminBlog.draft}</SelectItem>
              <SelectItem value="archived">{t.adminBlog.archived}</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      <Card className="border-border/70 shadow-soft">
        <div className="border-b border-border/70 px-5 py-3">
          <h3 className="font-bold">{fill(t.adminBlog.articlesCount, { count: rows.length })}</h3>
        </div>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t.adminBlog.title}</TableHead>
              <TableHead className="hidden sm:table-cell">{t.adminBlog.category}</TableHead>
              <TableHead className="hidden md:table-cell">{t.adminBlog.author}</TableHead>
              <TableHead className="hidden sm:table-cell">{t.adminBlog.date}</TableHead>
              <TableHead>{t.adminBlog.status}</TableHead>
              <TableHead className="text-end">{t.adminBlog.actions}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((a) => (
              <TableRow key={a.id}>
                <TableCell>
                  <p className="font-medium">{a.title}</p>
                  <p className="line-clamp-1 text-xs text-muted-foreground">{a.excerpt}</p>
                </TableCell>
                <TableCell className="hidden sm:table-cell">
                  <Badge variant="secondary">{a.category}</Badge>
                </TableCell>
                <TableCell className="hidden text-sm md:table-cell">{a.author ?? "—"}</TableCell>
                <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                  {a.published_at ?? a.created_at ?? "—"}
                </TableCell>
                <TableCell>
                  <Badge className={statusColor[a.status]}>{blogStatusLabel(t, a.status)}</Badge>
                </TableCell>
                <TableCell className="text-end">
                  <AdminActionsMenu
                    onView={() => setEdit(a)}
                    onEdit={() => setEdit(a)}
                    onDelete={() => {
                      if (window.confirm(t.adminB5.confirmDelete)) remove.mutate(a.id);
                    }}
                  />
                </TableCell>
              </TableRow>
            ))}
            {rows.length === 0 && (
              <TableRow>
                <TableCell colSpan={6} className="py-10 text-center text-muted-foreground">
                  {isLoading ? t.adminBlog.loading : t.adminBlog.noArticles}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </Card>

      <ArticleForm
        open={!!edit || add}
        article={edit}
        saving={save.isPending}
        onClose={() => {
          setEdit(null);
          setAdd(false);
        }}
        onSave={(values) => save.mutate({ id: edit?.id, values })}
      />
    </AppShell>
  );
}

function ArticleForm({
  open,
  article,
  saving,
  onClose,
  onSave,
}: {
  open: boolean;
  article: BlogPostRow | null;
  saving: boolean;
  onClose: () => void;
  onSave: (values: Draft) => void;
}) {
  const { t } = useAppT();
  const isEdit = !!article;
  const [form, setForm] = useState<Draft>(EMPTY);

  useEffect(() => {
    setForm(
      article
        ? {
            title: article.title,
            slug: article.slug ?? "",
            category: article.category,
            status: article.status,
            excerpt: article.excerpt ?? "",
            body: article.body ?? "",
          }
        : EMPTY,
    );
  }, [article, open]);

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-2xl">
        <DialogHeader>
          <DialogTitle>{isEdit ? t.adminBlog.editArticle : t.adminBlog.newArticle}</DialogTitle>
          <DialogDescription>{t.adminBlog.formBody}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <div className="grid gap-1.5">
            <Label>{t.adminBlog.title}</Label>
            <Input
              value={form.title}
              onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))}
              placeholder={t.adminBlog.titlePlaceholder}
            />
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="blog-slug">{t.adminB5.slug}</Label>
            <Input
              id="blog-slug"
              dir="ltr"
              value={form.slug}
              onChange={(e) => setForm((f) => ({ ...f, slug: e.target.value }))}
              placeholder="my-article"
            />
            <p className="text-xs text-muted-foreground">{t.adminB5.slugHelp}</p>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="grid gap-1.5">
              <Label>{t.adminBlog.category}</Label>
              <Input
                value={form.category}
                onChange={(e) => setForm((f) => ({ ...f, category: e.target.value }))}
                placeholder={t.adminBlog.categoryPlaceholder}
              />
            </div>
            <div className="grid gap-1.5">
              <Label>{t.adminBlog.status}</Label>
              <Select
                value={form.status}
                onValueChange={(v) => setForm((f) => ({ ...f, status: v as Draft["status"] }))}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="published">{t.adminBlog.published}</SelectItem>
                  <SelectItem value="draft">{t.adminBlog.draft}</SelectItem>
                  <SelectItem value="archived">{t.adminBlog.archived}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>
          <div className="grid gap-1.5">
            <Label>{t.adminBlog.excerpt}</Label>
            <Textarea
              value={form.excerpt}
              onChange={(e) => setForm((f) => ({ ...f, excerpt: e.target.value }))}
              placeholder={t.adminBlog.excerptPlaceholder}
            />
          </div>
          <div className="grid gap-1.5">
            <Label>{t.adminBlog.content}</Label>
            <Textarea
              className="min-h-40"
              value={form.body}
              onChange={(e) => setForm((f) => ({ ...f, body: e.target.value }))}
              placeholder={t.adminBlog.contentPlaceholder}
            />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t.adminBlog.cancel}
          </Button>
          <Button variant="hero" disabled={!form.title || saving} onClick={() => onSave(form)}>
            {form.status === "published" && !isEdit ? t.adminBlog.publish : t.adminBlog.save}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
