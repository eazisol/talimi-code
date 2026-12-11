import { useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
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
import { Search, DollarSign, Receipt, RotateCcw, Clock } from "lucide-react";
import { ErrorState } from "@/components/app/StateViews";
import { errorMessage } from "@/lib/api";
import { useQuery } from "@tanstack/react-query";
import { fetchOrders } from "@/lib/admin-api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";
import { CommissionSettingsCard } from "@/components/admin/CommissionSettingsCard";
import { StripeTransactions } from "@/components/admin/StripeTransactions";

export const Route = createFileRoute("/admin/orders")({
  head: () => ({
    meta: [
      { title: "Orders — Admin — Talimi" },
      {
        name: "description",
        content: "Purchase history across the platform: subscriptions, chats, calls and tutoring.",
      },
    ],
  }),
  component: OrdersAdmin,
});

const statusColor: Record<string, string> = {
  Paid: "bg-success text-primary-foreground",
  Pending: "bg-chart-4 text-primary-foreground",
  Refunded: "bg-secondary text-foreground",
};

/** Order status/type values stay English in data; only the rendered label changes. */
const statusLabel = (t: AppDict, status: string) =>
  status === "Paid"
    ? t.adminOrders.statusPaid
    : status === "Pending"
      ? t.adminOrders.statusPending
      : status === "Refunded"
        ? t.adminOrders.statusRefunded
        : status;
const typeLabel = (t: AppDict, type: string) =>
  type === "Subscription"
    ? t.adminOrders.typeSubscription
    : type === "Chat"
      ? t.adminOrders.typeChat
      : type === "Zoom call"
        ? t.adminOrders.typeZoomCall
        : type === "Tutoring"
          ? t.adminOrders.typeTutoring
          : type;

function OrdersAdmin() {
  const { t } = useAppT();
  const to = t.adminOrders;
  const [search, setSearch] = useState("");
  const [type, setType] = useState("all");
  const [status, setStatus] = useState("all");

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ["admin", "orders"],
    queryFn: fetchOrders,
  });

  const rows = useMemo(() => {
    const orders = data ?? [];
    const q = search.trim().toLowerCase();
    return orders.filter((o) => {
      if (
        q &&
        !(
          o.buyer.toLowerCase().includes(q) ||
          o.item.toLowerCase().includes(q) ||
          o.reference.toLowerCase().includes(q)
        )
      )
        return false;
      if (type !== "all" && o.type !== type) return false;
      if (status !== "all" && o.status !== status) return false;
      return true;
    });
  }, [data, search, type, status]);

  const revenue = rows.filter((o) => o.status === "Paid").reduce((s, o) => s + o.amount, 0);
  const refunded = rows.filter((o) => o.status === "Refunded").reduce((s, o) => s + o.amount, 0);
  const pending = rows.filter((o) => o.status === "Pending").length;

  const kpis = [
    { label: to.revenue, value: `$${revenue.toFixed(2)}`, icon: DollarSign, tint: "bg-chart-4" },
    { label: to.orders, value: String(rows.length), icon: Receipt, tint: "bg-chart-1" },
    { label: to.refunded, value: `$${refunded.toFixed(2)}`, icon: RotateCcw, tint: "bg-chart-3" },
    { label: to.pending, value: String(pending), icon: Clock, tint: "bg-chart-2" },
  ];

  if (isError && !data) {
    return (
      <AppShell title={to.pageTitle} role="admin" activeLabel="Orders">
        <ErrorState
          message={errorMessage(error, t.states.errorMessage)}
          onRetry={() => refetch()}
        />
      </AppShell>
    );
  }

  return (
    <AppShell title={to.pageTitle} role="admin" activeLabel="Orders">
      <CommissionSettingsCard />
      <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {kpis.map((k) => (
          <Card key={k.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${k.tint} text-primary-foreground`}
            >
              <k.icon className="h-5 w-5" />
            </div>
            <p className="mt-3 text-2xl font-extrabold">{k.value}</p>
            <p className="text-sm text-muted-foreground">{k.label}</p>
          </Card>
        ))}
      </div>

      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="grid gap-3 md:grid-cols-4">
          <div className="relative md:col-span-2">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={to.searchPlaceholder}
              className="ps-9"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>
          <Select value={type} onValueChange={setType}>
            <SelectTrigger>
              <SelectValue placeholder={to.typePlaceholder} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{to.allTypes}</SelectItem>
              <SelectItem value="Subscription">{to.typeSubscription}</SelectItem>
              <SelectItem value="Chat">{to.typeChat}</SelectItem>
              <SelectItem value="Zoom call">{to.typeZoomCall}</SelectItem>
              <SelectItem value="Tutoring">{to.typeTutoring}</SelectItem>
            </SelectContent>
          </Select>
          <Select value={status} onValueChange={setStatus}>
            <SelectTrigger>
              <SelectValue placeholder={to.statusPlaceholder} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{to.allStatuses}</SelectItem>
              <SelectItem value="Paid">{to.statusPaid}</SelectItem>
              <SelectItem value="Pending">{to.statusPending}</SelectItem>
              <SelectItem value="Refunded">{to.statusRefunded}</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      <Card className="border-border/70 shadow-soft">
        <div className="border-b border-border/70 px-5 py-3">
          <h3 className="font-bold">{fill(to.ordersCount, { count: rows.length })}</h3>
        </div>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{to.colOrder}</TableHead>
              <TableHead>{to.colBuyer}</TableHead>
              <TableHead className="hidden md:table-cell">{to.colItem}</TableHead>
              <TableHead className="hidden sm:table-cell">{to.colType}</TableHead>
              <TableHead className="hidden sm:table-cell">{to.colDate}</TableHead>
              <TableHead className="text-end">{to.colAmount}</TableHead>
              <TableHead>{to.colStatus}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((o) => (
              <TableRow key={o.id}>
                <TableCell className="font-mono text-xs">{o.reference}</TableCell>
                <TableCell className="font-medium">{o.buyer}</TableCell>
                <TableCell className="hidden text-sm md:table-cell">{o.item}</TableCell>
                <TableCell className="hidden sm:table-cell">
                  <Badge variant="secondary">{typeLabel(t, o.type)}</Badge>
                </TableCell>
                <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                  {o.date}
                </TableCell>
                <TableCell className="text-end font-semibold">${o.amount.toFixed(2)}</TableCell>
                <TableCell>
                  <Badge className={statusColor[o.status]}>{statusLabel(t, o.status)}</Badge>
                </TableCell>
              </TableRow>
            ))}
            {rows.length === 0 && (
              <TableRow>
                <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                  {isLoading ? to.loading : to.noOrders}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </Card>
      <StripeTransactions />
    </AppShell>
  );
}
