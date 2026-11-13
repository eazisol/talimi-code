import { useMemo, useState } from "react";
import { createFileRoute, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Search } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { deleteAdminSummary, fetchAdminSummaries } from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/summaries/")({
  head: () => ({
    meta: [
      { title: "Summaries — Admin — Talimi" },
      {
        name: "description",
        content: "Review student summaries: filter by field and status, search and moderate.",
      },
      { property: "og:title", content: "Summaries — Admin — Talimi" },
      {
        property: "og:description",
        content: "Review student summaries: filter by field and status, search and moderate.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: SummariesAdmin,
});

const statusColor: Record<string, string> = {
  Published: "bg-success text-primary-foreground",
  Draft: "bg-secondary text-foreground",
  Flagged: "bg-destructive text-destructive-foreground",
};

/** Status values stay English in data; only the rendered label changes. */
const statusLabel = (t: AppDict, status: string) =>
  status === "Published"
    ? t.adminSummaries.statusPublished
    : status === "Draft"
      ? t.adminSummaries.statusDraft
      : status === "Flagged"
        ? t.adminSummaries.statusFlagged
        : status;

function SummariesAdmin() {
  const { t } = useAppT();
  const ts = t.adminSummaries;
  const navigate = useNavigate({ from: "/admin/summaries" });
  const [search, setSearch] = useState("");
  const [field, setField] = useState("all");
  const [status, setStatus] = useState("all");
  const qc = useQueryClient();
  const { data, isLoading } = useQuery({
    queryKey: ["admin", "summaries"],
    queryFn: fetchAdminSummaries,
  });
  const remove = useMutation({
    mutationFn: (id: number) => deleteAdminSummary(id),
    onSuccess: () => {
      toast.success(ts.deleted);
      qc.invalidateQueries({ queryKey: ["admin", "summaries"] });
    },
    onError: (e) => toast.error(errorMessage(e, ts.deleteError)),
  });

  const fields = useMemo(() => {
    const list = data ?? [];
    return Array.from(new Set(list.map((s) => s.field)));
  }, [data]);
  const rows = useMemo(() => {
    const list = data ?? [];
    const q = search.trim().toLowerCase();
    return list.filter((s) => {
      if (
        q &&
        !(
          s.title.toLowerCase().includes(q) ||
          s.student.toLowerCase().includes(q) ||
          s.course.toLowerCase().includes(q)
        )
      )
        return false;
      if (field !== "all" && s.field !== field) return false;
      if (status !== "all" && s.status !== status) return false;
      return true;
    });
  }, [data, search, field, status]);

  const openSummary = (id: string | number) => {
    id = String(id);
    navigate({ to: "/admin/summaries/$id", params: { id: String(id) } });
  };

  return (
    <AppShell title={ts.pageTitle} role="admin" activeLabel="Summaries">
      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="grid gap-3 md:grid-cols-4">
          <div className="relative md:col-span-2">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={ts.searchPlaceholder}
              className="ps-9"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>
          <Select value={field} onValueChange={setField}>
            <SelectTrigger>
              <SelectValue placeholder={ts.fieldPlaceholder} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{ts.allFields}</SelectItem>
              {fields.map((f) => (
                <SelectItem key={f} value={f}>
                  {f}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Select value={status} onValueChange={setStatus}>
            <SelectTrigger>
              <SelectValue placeholder={ts.statusPlaceholder} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{ts.allStatuses}</SelectItem>
              <SelectItem value="Published">{ts.statusPublished}</SelectItem>
              <SelectItem value="Draft">{ts.statusDraft}</SelectItem>
              <SelectItem value="Flagged">{ts.statusFlagged}</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      <Card className="border-border/70 shadow-soft">
        <div className="border-b border-border/70 px-5 py-3">
          <h3 className="font-bold">{fill(ts.summariesCount, { count: rows.length })}</h3>
        </div>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{ts.colTitle}</TableHead>
              <TableHead className="hidden md:table-cell">{ts.colStudent}</TableHead>
              <TableHead className="hidden sm:table-cell">{ts.colCourse}</TableHead>
              <TableHead className="hidden lg:table-cell">{ts.colWords}</TableHead>
              <TableHead className="hidden sm:table-cell">{ts.colDate}</TableHead>
              <TableHead>{ts.colStatus}</TableHead>
              <TableHead className="text-end">{ts.colActions}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((s) => (
              <TableRow key={s.id}>
                <TableCell>
                  <button
                    type="button"
                    className="text-start font-medium hover:text-primary hover:underline"
                    onClick={() => openSummary(s.id)}
                  >
                    {s.title}
                  </button>
                  <p className="text-xs text-muted-foreground">{s.field}</p>
                </TableCell>
                <TableCell className="hidden text-sm md:table-cell">{s.student}</TableCell>
                <TableCell className="hidden text-sm sm:table-cell">{s.course}</TableCell>
                <TableCell className="hidden text-sm text-muted-foreground lg:table-cell">
                  {s.words.toLocaleString()}
                </TableCell>
                <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                  {s.date}
                </TableCell>
                <TableCell>
                  <Badge className={statusColor[s.status]}>{statusLabel(t, s.status)}</Badge>
                </TableCell>
                <TableCell className="text-end">
                  <AdminActionsMenu
                    onView={() => openSummary(s.id)}
                    onEdit={() => openSummary(s.id)}
                    onDelete={() => remove.mutate(s.id)}
                  />
                </TableCell>
              </TableRow>
            ))}
            {rows.length === 0 && (
              <TableRow>
                <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                  {isLoading ? ts.loading : ts.noSummaries}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </Card>
    </AppShell>
  );
}
