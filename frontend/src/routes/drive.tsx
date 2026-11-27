import { dateLocale } from "@/lib/i18n-lang";
import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import {
  FileText,
  FileSpreadsheet,
  FileImage,
  Presentation,
  Folder,
  File,
  Search,
  ExternalLink,
  HardDrive,
  Loader2,
  RefreshCw,
  Unplug,
  Download,
} from "lucide-react";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { connectGoogleDrive, driveApi, type DriveFile } from "@/lib/google-api";
import { fill, tx, useAppT } from "@/lib/i18n-app";

function GoogleIcon({ className }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" aria-hidden="true">
      <path
        fill="currentColor"
        d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"
      />
      <path
        fill="currentColor"
        d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"
      />
      <path
        fill="currentColor"
        d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"
      />
      <path
        fill="currentColor"
        d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"
      />
    </svg>
  );
}

export const Route = createFileRoute("/drive")({
  head: () => ({
    meta: [
      { title: "Google Drive — Talimi" },
      { name: "description", content: "Browse your Google Drive files connected to Talimi." },
    ],
  }),
  component: DrivePage,
});

const iconFor: Record<DriveFile["kind"], { icon: typeof FileText; tint: string }> = {
  doc: { icon: FileText, tint: "bg-chart-1" },
  sheet: { icon: FileSpreadsheet, tint: "bg-chart-2" },
  slide: { icon: Presentation, tint: "bg-chart-4" },
  pdf: { icon: File, tint: "bg-chart-5" },
  image: { icon: FileImage, tint: "bg-chart-3" },
  folder: { icon: Folder, tint: "bg-chart-1" },
  file: { icon: File, tint: "bg-muted-foreground" },
};

/** Lecture media, PDF and plain text/Markdown. Rough client-side filter; the API enforces the real MIME/extension allow-list. */
function isLectureMedia(file: DriveFile): boolean {
  if (file.kind === "folder" || !file.mime) return false;
  return (
    file.mime.startsWith("audio/") ||
    file.mime.startsWith("video/") ||
    file.mime === "application/ogg" ||
    file.mime === "application/pdf" ||
    file.mime === "text/plain" ||
    file.mime === "text/markdown"
  );
}

function formatSize(bytes: number | null) {
  if (bytes === null) return "—";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function formatDate(value: string | null) {
  if (!value) return "—";
  return new Date(value).toLocaleDateString(dateLocale(), {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

function DrivePage() {
  const queryClient = useQueryClient();
  const { t } = useAppT();
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [importingId, setImportingId] = useState<string | null>(null);

  const status = useQuery({ queryKey: ["drive", "status"], queryFn: driveApi.status });
  const connected = status.data?.connected ?? false;
  const importEnabled = status.data?.import_enabled ?? false;

  const pages = useInfiniteQuery({
    queryKey: ["drive", "files", query],
    queryFn: ({ pageParam }) => driveApi.page(query || undefined, pageParam),
    initialPageParam: null as string | null,
    getNextPageParam: (last) => last.next_page_token,
    enabled: connected,
    retry: false,
  });
  const files = {
    data: pages.data?.pages.flatMap((p) => p.files),
    isFetching: pages.isFetching,
    refetch: pages.refetch,
  };
  const loadError = pages.error instanceof ApiError ? pages.error : null;
  const loadErrorText =
    loadError?.code === "GOOGLE_DRIVE_REAUTH_REQUIRED"
      ? t.googleB5.reconnectNeeded
      : loadError?.code === "GOOGLE_DRIVE_RATE_LIMITED"
        ? t.googleB5.rateLimited
        : loadError?.code === "GOOGLE_DRIVE_UNAVAILABLE"
          ? t.googleB5.unavailable
          : loadError?.code === "GOOGLE_DRIVE_FAILED"
            ? t.googleB5.rejected
            : t.drive.loadFailed;

  const connect = useMutation({
    mutationFn: connectGoogleDrive,
    onSuccess: () => {
      setError("");
      void queryClient.invalidateQueries({ queryKey: ["drive"] });
    },
    onError: (cause: Error) => setError(tx(cause.message)),
  });

  const disconnect = useMutation({
    mutationFn: driveApi.disconnect,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ["drive"] }),
  });

  const importFile = useMutation({
    mutationFn: (file: DriveFile) =>
      driveApi.import(file.id, { title: file.name.replace(/\.[^.]+$/, "") || file.name }),
    onMutate: (file) => {
      setImportingId(file.id);
      setError("");
      setNotice("");
    },
    onSuccess: (result: unknown) => {
      const already = (result as { code?: string } | undefined)?.code === "DRIVE_ALREADY_IMPORTED";
      setNotice(already ? t.drive.importAlready : t.drive.importSuccess);
      void queryClient.invalidateQueries({ queryKey: ["lectures"] });
    },
    onError: (cause: unknown) => {
      const api = cause instanceof ApiError ? cause : null;
      const text =
        api?.code === "DRIVE_IMPORT_DISABLED"
          ? t.drive.importDisabled
          : api?.code === "DRIVE_FILE_TYPE_NOT_ALLOWED" || api?.code === "INVALID_FILE"
            ? t.drive.importWrongType
            : api?.code === "DRIVE_FILE_TOO_LARGE" || api?.code === "FILE_TOO_LARGE"
              ? t.drive.importTooLarge
              : api?.code === "GOOGLE_DRIVE_REAUTH_REQUIRED" ||
                  api?.code === "GOOGLE_DRIVE_NOT_CONNECTED"
                ? t.drive.importReconnect
                : api?.message
                  ? tx(api.message)
                  : t.drive.importFailed;
      setError(text);
    },
    onSettled: () => setImportingId(null),
  });

  const showImportActions = connected && importEnabled;

  return (
    <AppShell title={t.drive.pageTitle} activeLabel="Google Drive">
      <div className="mb-6 flex flex-wrap items-center justify-between gap-4 overflow-hidden rounded-2xl bg-gradient-hero p-6">
        <div className="flex items-center gap-3">
          <div className="grid h-12 w-12 place-items-center rounded-xl bg-gradient-brand text-primary-foreground shadow-glow">
            <HardDrive className="h-6 w-6" />
          </div>
          <div>
            <h2 className="font-display text-xl font-bold">{t.drive.heading}</h2>
            <p className="text-sm text-muted-foreground">
              {connected ? (status.data?.email ?? t.drive.connected) : t.drive.notConnected}
            </p>
          </div>
        </div>
        <div className="flex flex-col items-end gap-2">
          {connected && (
            <Badge className="gap-1 bg-gradient-brand text-primary-foreground">
              {t.drive.connectedBadge}
            </Badge>
          )}
          <div className="flex gap-2">
            <Button
              variant="hero"
              data-testid="drive-connect"
              aria-label={connected ? t.drive.sync : t.drive.connect}
              size="sm"
              className="gap-1.5"
              disabled={connect.isPending}
              onClick={() => connect.mutate()}
            >
              {connect.isPending ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <GoogleIcon className="h-4 w-4" />
              )}
              <span className="hidden sm:inline">{connected ? t.drive.sync : t.drive.connect}</span>
            </Button>
            {connected && (
              <>
                <Button
                  variant="outline"
                  size="sm"
                  className="gap-1.5"
                  aria-label={t.drive.refresh}
                  onClick={() => void files.refetch()}
                >
                  <RefreshCw className={`h-4 w-4 ${files.isFetching ? "animate-spin" : ""}`} />
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  className="gap-1.5"
                  aria-label={t.drive.disconnect}
                  onClick={() => disconnect.mutate()}
                >
                  <Unplug className="h-4 w-4" />
                </Button>
              </>
            )}
          </div>
        </div>
      </div>

      {error && (
        <p role="alert" className="mb-4 text-sm text-destructive">
          {error}
        </p>
      )}

      {notice && (
        <p role="status" className="mb-4 text-sm text-muted-foreground">
          {notice}
        </p>
      )}

      {!connected ? (
        <Card className="grid place-items-center gap-3 border-dashed p-12 text-center">
          <HardDrive className="h-8 w-8 text-muted-foreground" />
          <h3 className="font-display text-lg font-semibold">{t.drive.connectTitle}</h3>
          <p className="max-w-sm text-sm text-muted-foreground">{t.drive.connectBody}</p>
        </Card>
      ) : (
        <>
          {status.isSuccess && !importEnabled && (
            <p className="mb-4 text-sm text-muted-foreground">{t.drive.importPending}</p>
          )}

          <form
            className="mb-5 relative max-w-sm"
            onSubmit={(event) => {
              event.preventDefault();
              setQuery(search.trim());
            }}
          >
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={t.drive.searchPlaceholder}
              className="h-10 ps-9"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
          </form>

          <Card className="overflow-hidden border-border/70 shadow-soft">
            <div className="hidden grid-cols-[1fr_120px_140px_100px] gap-4 border-b border-border/70 px-5 py-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:grid">
              <span>{t.drive.name}</span>
              <span>{t.drive.owner}</span>
              <span>{t.drive.modified}</span>
              <span className="text-end">{t.drive.size}</span>
            </div>

            {pages.isLoading && (
              <div className="flex items-center gap-2 px-5 py-8 text-sm text-muted-foreground">
                <Loader2 className="h-4 w-4 animate-spin" /> {t.drive.loading}
              </div>
            )}

            {pages.isError && (
              <p role="alert" className="px-5 py-8 text-sm text-destructive">
                {loadErrorText}
              </p>
            )}

            {files.data?.length === 0 && (
              <p className="px-5 py-8 text-sm text-muted-foreground">{t.drive.noFiles}</p>
            )}

            {files.data?.map((f) => {
              const { icon: Icon, tint } = iconFor[f.kind] ?? iconFor.file;
              const canImport = showImportActions && isLectureMedia(f);
              const busy = importingId === f.id;
              return (
                <div
                  key={f.id}
                  className="group flex items-center gap-4 border-b border-border/50 px-5 py-3 transition-colors last:border-0 hover:bg-secondary/40 sm:grid sm:grid-cols-[1fr_120px_140px_100px]"
                >
                  <div className="flex min-w-0 items-center gap-3">
                    <div
                      className={`grid h-9 w-9 shrink-0 place-items-center rounded-lg ${tint} text-primary-foreground`}
                    >
                      <Icon className="h-4 w-4" />
                    </div>
                    <span className="truncate text-sm font-medium">{f.name}</span>
                  </div>
                  <span className="hidden truncate text-sm text-muted-foreground sm:block">
                    {f.owner}
                  </span>
                  <span className="hidden truncate text-sm text-muted-foreground sm:block">
                    {formatDate(f.modified_at)}
                  </span>
                  <div className="ms-auto flex items-center gap-1 sm:ms-0 sm:justify-end">
                    <span className="text-sm text-muted-foreground">{formatSize(f.size)}</span>
                    {canImport && (
                      <Button
                        variant="ghost"
                        size="sm"
                        className="h-8 gap-1 px-2 opacity-100 sm:opacity-0 sm:transition-opacity sm:group-hover:opacity-100"
                        disabled={busy || importFile.isPending}
                        aria-label={fill(t.drive.importAsLecture, { name: f.name })}
                        data-testid={`drive-import-${f.id}`}
                        onClick={() => importFile.mutate(f)}
                      >
                        {busy ? (
                          <Loader2 className="h-4 w-4 animate-spin" />
                        ) : (
                          <Download className="h-4 w-4" />
                        )}
                        <span className="hidden text-xs sm:inline">
                          {busy ? t.drive.importing : t.drive.import}
                        </span>
                      </Button>
                    )}
                    {f.web_view_link && (
                      <Button
                        asChild
                        variant="ghost"
                        size="icon"
                        className="h-8 w-8 opacity-0 transition-opacity group-hover:opacity-100"
                      >
                        <a
                          href={f.web_view_link}
                          target="_blank"
                          rel="noreferrer"
                          aria-label={fill(t.drive.openInDrive, { name: f.name })}
                        >
                          <ExternalLink className="h-4 w-4" />
                        </a>
                      </Button>
                    )}
                  </div>
                </div>
              );
            })}
          </Card>
          {pages.hasNextPage && (
            <div className="mt-4 flex justify-center">
              <Button
                variant="outline"
                size="sm"
                disabled={pages.isFetchingNextPage}
                onClick={() => void pages.fetchNextPage()}
              >
                {pages.isFetchingNextPage && <Loader2 className="me-2 h-4 w-4 animate-spin" />}
                {t.googleB5.loadMore}
              </Button>
            </div>
          )}
        </>
      )}
    </AppShell>
  );
}
