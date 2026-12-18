import { useCallback, useEffect, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { ErrorState } from "@/components/app/StateViews";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import { Folders as FoldersIcon, Plus, FileText, Trash2, ArrowLeft } from "lucide-react";
import { studentApi, type FolderDto } from "@/lib/student-api";
import { ApiError, toList } from "@/lib/api";
import { toast } from "sonner";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { fill, useAppT, tx } from "@/lib/i18n-app";

export const Route = createFileRoute("/folders")({
  head: () => ({ meta: [{ title: "Folders — Talimi" }] }),
  component: FoldersPage,
});

function FoldersPage() {
  const { t } = useAppT();
  const [folders, setFolders] = useState<FolderDto[]>([]);
  const [openId, setOpenId] = useState<string | null>(null);
  const [dialog, setDialog] = useState(false);
  const [name, setName] = useState("");
  const [loading, setLoading] = useState(true);
  const [itemsLoading, setItemsLoading] = useState(false);
  const [error, setError] = useState("");

  const loadFolders = useCallback(
    () =>
      studentApi
        .folders()
        .then((result) => {
          setFolders(toList(result));
          setError("");
        })
        .catch((cause) =>
          setError(cause instanceof ApiError ? tx(cause.message) : t.folders.loadFailed),
        )
        .finally(() => setLoading(false)),
    [t],
  );

  useEffect(() => {
    void loadFolders();
  }, [loadFolders]);
  // Folders created from the summary editor show up here without a reload.
  useStudentDataRefresh(["folders", "summaries"], loadFolders);

  async function openFolder(id: string | number) {
    setOpenId(String(id));
    setItemsLoading(true);
    try {
      let items: FolderDto["items"] = [];
      let detailFailed = false;
      try {
        const detail = await studentApi.folder(id);
        items = detail.items ?? [];
      } catch {
        detailFailed = true; // fall through to the items endpoint
      }
      if (!items.length) {
        try {
          items = await studentApi.folderItems(id);
        } catch (cause) {
          // Showing "empty folder" for a failed load would hide the student's notes.
          if (detailFailed) {
            toast.error(cause instanceof ApiError ? tx(cause.message) : t.folders.loadFailed);
          }
        }
      }
      setFolders((folders) =>
        folders.map((folder) => (String(folder.id) === String(id) ? { ...folder, items } : folder)),
      );
    } finally {
      setItemsLoading(false);
    }
  }

  async function addFolder() {
    if (!name.trim()) return;
    try {
      const created = await studentApi.createFolder(name.trim());
      setFolders((folders) => [...folders, { ...created, items: created.items ?? [] }]);
      announceStudentDataChange("folders");
      setName("");
      setDialog(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.folders.createFailed);
    }
  }

  async function removeItem(folderId: string | number, itemId: string | number) {
    try {
      await studentApi.deleteFolderItem(itemId);
      setFolders((folders) =>
        folders.map((folder) =>
          String(folder.id) === String(folderId)
            ? {
                ...folder,
                items: (folder.items ?? []).filter((item) => String(item.id) !== String(itemId)),
              }
            : folder,
        ),
      );
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.folders.removeFailed);
    }
  }

  const active = folders.find((f) => String(f.id) === openId);

  if (active) {
    return (
      <AppShell title={t.folders.title} activeLabel="Folders">
        <button
          onClick={() => setOpenId(null)}
          className="mb-4 inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.folders.allFolders}
        </button>
        <div className="mb-6 flex items-center gap-3">
          <div
            className="grid h-11 w-11 place-items-center rounded-xl bg-primary text-primary-foreground"
            style={active.color?.startsWith("#") ? { backgroundColor: active.color } : undefined}
          >
            <FoldersIcon className="h-5 w-5" />
          </div>
          <div>
            <h2 className="font-display text-2xl font-bold">{active.name}</h2>
            <p className="text-sm text-muted-foreground">
              {fill(t.folders.savedSnippets, {
                count: active.items?.length ?? active.items_count ?? 0,
              })}
            </p>
          </div>
        </div>
        <div className="space-y-3">
          {(active.items ?? []).map((it) => {
            const itemBody = (
              <>
                <FileText className="mt-0.5 h-4 w-4 shrink-0 text-primary" />
                <div className="min-w-0 flex-1">
                  <p className="text-sm leading-relaxed">{it.text}</p>
                  {it.source && (
                    <p className="mt-1 text-xs text-muted-foreground">
                      {fill(t.folders.fromSource, { source: it.source })}
                    </p>
                  )}
                </div>
              </>
            );
            return (
              <Card
                key={it.id}
                className="relative flex items-start gap-3 border-border/70 p-4 shadow-soft"
              >
                {it.summary_id ? (
                  <Link
                    to="/summaries/$id"
                    params={{ id: String(it.summary_id) }}
                    className="flex flex-1 items-start gap-3"
                  >
                    {itemBody}
                  </Link>
                ) : (
                  <div className="flex flex-1 items-start gap-3">{itemBody}</div>
                )}
                <Button
                  variant="ghost"
                  size="icon"
                  className="relative z-10 shrink-0"
                  onClick={() => void removeItem(active.id, it.id)}
                >
                  <Trash2 className="h-4 w-4" />
                </Button>
              </Card>
            );
          })}
          {itemsLoading && (active.items?.length ?? 0) === 0 && (
            <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-center text-sm text-muted-foreground">
              {t.folders.loadingSnippets}
            </div>
          )}
          {!itemsLoading && (active.items?.length ?? 0) === 0 && (
            <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-center text-sm text-muted-foreground">
              {t.folders.noSnippets}
            </div>
          )}
        </div>
      </AppShell>
    );
  }

  return (
    <AppShell
      title={t.folders.title}
      activeLabel="Folders"
      action={
        <Dialog open={dialog} onOpenChange={setDialog}>
          <DialogTrigger asChild>
            <Button variant="hero" size="sm">
              <Plus className="h-4 w-4" />{" "}
              <span className="hidden sm:inline">{t.folders.newFolder}</span>
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{t.folders.createTitle}</DialogTitle>
            </DialogHeader>
            <Input
              placeholder={t.folders.namePlaceholder}
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
            <DialogFooter>
              <Button variant="brand" onClick={() => void addFolder()}>
                {t.folders.create}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      }
    >
      <div className="mb-6">
        <h2 className="font-display text-2xl font-bold">{t.folders.heading}</h2>
        <p className="mt-1 text-muted-foreground">{t.folders.headingBody}</p>
      </div>
      {loading && (
        <div className="grid min-h-48 place-items-center text-sm text-muted-foreground">
          {t.folders.loading}
        </div>
      )}
      {error && !loading && folders.length === 0 && (
        <div role="alert">
          <ErrorState
            message={error}
            onRetry={() => {
              setError("");
              setLoading(true);
              void loadFolders();
            }}
          />
        </div>
      )}
      {error && folders.length > 0 && (
        <p role="alert" className="mb-4 text-sm text-destructive">
          {error}
        </p>
      )}
      {!loading && !error && folders.length === 0 && (
        <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-center text-sm text-muted-foreground">
          {t.folders.noSnippets}
        </div>
      )}
      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {folders.map((f) => (
          <button key={f.id} onClick={() => void openFolder(f.id)} className="text-start">
            <Card className="h-full border-border/70 p-5 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card">
              <div
                className={`grid h-11 w-11 place-items-center rounded-xl bg-primary text-primary-foreground`}
                style={f.color?.startsWith("#") ? { backgroundColor: f.color } : undefined}
              >
                <FoldersIcon className="h-5 w-5" />
              </div>
              <h3 className="mt-4 font-semibold">{f.name}</h3>
              <Badge variant="secondary" className="mt-2">
                {fill(t.folders.snippetsCount, { count: f.items_count ?? f.items?.length ?? 0 })}
              </Badge>
            </Card>
          </button>
        ))}
      </div>
    </AppShell>
  );
}
