import { useState } from "react";
import { Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { CalendarClock, ChevronDown, ChevronUp, HandCoins, Loader2 } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api";
import { dateLocale, dateOnlyLocale } from "@/lib/i18n-lang";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { offersApi, type ChatOfferDto, type OfferHistoryEntry } from "@/lib/offers-api";

/** Slots are "YYYY-MM-DD HH:mm" in the provider's timezone: show them as written, never shifted by the viewer's zone. */
function slotLabel(slot: string) {
  const [date, time] = slot.split(" ");
  const d = new Date(`${date}T12:00:00`);
  const day = new Intl.DateTimeFormat(dateLocale(), {
    weekday: "short",
    day: "numeric",
    month: "short",
  }).format(d);
  return `${day} · ${time}`;
}

function money(cents: number | null) {
  return cents === null
    ? ""
    : (cents / 100).toLocaleString(dateLocale(), {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      });
}

/**
 * A provider's booking offer or payment request as a card inside the conversation, for both sides.
 * Accepting a payment request never pays anything: the card says so.
 */
export function ChatOfferCard({
  offer,
  onChange,
}: {
  offer: ChatOfferDto;
  onChange: (offer: ChatOfferDto) => void;
}) {
  const { t } = useAppT();
  const o = t.chatOffers;
  const [slot, setSlot] = useState<string>("");
  const [busy, setBusy] = useState<"accept" | "decline" | "cancel" | "pay" | null>(null);
  const [history, setHistory] = useState<OfferHistoryEntry[] | null>(null);
  const [showHistory, setShowHistory] = useState(false);

  const booking = offer.kind === "booking";
  const pending = offer.status === "pending";

  async function pay() {
    setBusy("pay");
    try {
      const res = await offersApi.pay(offer.id);
      if (res.checkout_url && typeof window !== "undefined") window.location.href = res.checkout_url;
    } catch (e) {
      toast.error(e instanceof ApiError ? tx(e.message) : o.payFailed);
    } finally {
      setBusy(null);
    }
  }

  async function run(kind: "accept" | "decline" | "cancel") {
    if (busy) return;
    if (kind === "accept" && booking && !slot) return;
    setBusy(kind);
    try {
      const next =
        kind === "accept"
          ? await offersApi.accept(offer.id, booking ? slot : undefined)
          : kind === "decline"
            ? await offersApi.decline(offer.id)
            : await offersApi.cancel(offer.id);
      onChange(next);
      setHistory(null);
      toast.success(o.answered);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : o.failed);
    } finally {
      setBusy(null);
    }
  }

  async function toggleHistory() {
    const next = !showHistory;
    setShowHistory(next);
    if (next && history === null) {
      try {
        setHistory(await offersApi.history(offer.id));
      } catch {
        setHistory([]);
      }
    }
  }

  return (
    <div
      className="w-full max-w-sm rounded-2xl border border-border bg-card p-4 text-start text-sm shadow-soft"
      data-testid={`offer-card-${offer.id}`}
      data-offer-kind={offer.kind}
      data-offer-status={offer.status}
    >
      <div className="flex items-center justify-between gap-2">
        <span className="flex items-center gap-2 font-semibold">
          {booking ? (
            <CalendarClock className="h-4 w-4 text-primary" aria-hidden />
          ) : (
            <HandCoins className="h-4 w-4 text-primary" aria-hidden />
          )}
          {booking ? o.bookingOffer : o.paymentRequest}
        </span>
        <Badge
          variant={pending ? "secondary" : offer.status === "accepted" ? "default" : "outline"}
          data-testid={`offer-status-${offer.id}`}
        >
          {o.status[offer.status] ?? offer.status}
        </Badge>
      </div>

      {offer.title && <p className="mt-2 font-medium">{offer.title}</p>}
      {offer.description && (
        <p className="mt-1 whitespace-pre-wrap text-muted-foreground">{offer.description}</p>
      )}

      <dl className="mt-3 space-y-1 text-xs text-muted-foreground">
        {booking && offer.session_type && (
          <div className="flex justify-between gap-3">
            <dt>{o.service}</dt>
            <dd className="font-medium text-foreground">
              {o.sessionType[offer.session_type] ?? offer.session_type}
              {offer.duration_minutes
                ? ` · ${fill(o.duration, { minutes: offer.duration_minutes })}`
                : ""}
            </dd>
          </div>
        )}
        <div className="flex justify-between gap-3">
          <dt>{booking ? o.price : o.amount}</dt>
          <dd className="font-medium text-foreground" dir="ltr">
            {money(offer.amount_cents)}
            {offer.currency ? ` ${offer.currency}` : ""}
          </dd>
        </div>
        {offer.expires_at && pending && (
          <div className="flex justify-between gap-3">
            <dt />
            <dd>
              {fill(o.expires, {
                date: new Date(offer.expires_at).toLocaleDateString(dateOnlyLocale()),
              })}
            </dd>
          </div>
        )}
      </dl>

      {!booking && offer.message_quantity && (
        <div className="mt-3 space-y-1 rounded-lg border p-2 text-xs" data-testid="offer-package">
          <p className="font-medium">
            {fill(o.packageTitle, { n: String(offer.message_quantity) })}
          </p>
          {offer.package && (
            <>
              <p>
                {fill(o.packageLeft, {
                  left: String(offer.package.remaining),
                  total: String(offer.package.total),
                })}
              </p>
              <p className="text-muted-foreground">
                {offer.package.status === "pending_payment"
                  ? o.packagePending
                  : offer.package.status === "exhausted"
                    ? o.packageExhausted
                    : o.packageActive}
              </p>
              {offer.package.active && !offer.package.counting_rule_confirmed && (
                <p className="text-muted-foreground">{o.packageRuleBlocked}</p>
              )}
            </>
          )}
        </div>
      )}

      {!booking && (
        <p className="mt-3 rounded-lg bg-secondary/60 p-2 text-xs text-muted-foreground">
          {offer.paid
            ? o.paidNote
            : offer.status === "accepted"
              ? o.acceptedPaymentNote
              : o.paymentNotice}
          {!offer.currency_confirmed ? ` ${o.currencyNotice}` : ""}
        </p>
      )}

      {booking && pending && offer.slots && (
        <div className="mt-3">
          <p className="mb-1 text-xs font-medium">
            {o.pickSlot}
            {offer.timezone ? ` · ${fill(o.timeZone, { zone: offer.timezone })}` : ""}
          </p>
          <div className="flex flex-wrap gap-2">
            {offer.slots.map((s) => (
              <button
                key={s}
                type="button"
                disabled={!offer.can_respond}
                onClick={() => setSlot(s)}
                aria-pressed={slot === s}
                data-testid={`offer-slot-${s.replace(/[^0-9]/g, "")}`}
                className={`rounded-full border px-3 py-1 text-xs ${slot === s ? "border-primary bg-primary/10 text-primary" : "border-border"} disabled:opacity-60`}
              >
                {slotLabel(s)}
              </button>
            ))}
          </div>
        </div>
      )}

      {booking && offer.status === "accepted" && offer.selected_slot && (
        <p className="mt-3 text-xs">
          {fill(o.booked, { slot: slotLabel(offer.selected_slot) })}{" "}
          <Link to="/sessions" className="text-primary underline-offset-2 hover:underline">
            {o.openSession}
          </Link>
        </p>
      )}

      {offer.can_respond && (
        <div className="mt-3 flex flex-wrap gap-2">
          <Button
            size="sm"
            variant="hero"
            disabled={busy !== null || (booking && !slot)}
            onClick={() => void run("accept")}
            data-testid={`offer-accept-${offer.id}`}
          >
            {busy === "accept" && <Loader2 className="me-1 h-3 w-3 animate-spin" />}
            {booking ? o.acceptSlot : o.accept}
          </Button>
          <Button
            size="sm"
            variant="outline"
            disabled={busy !== null}
            onClick={() => void run("decline")}
            data-testid={`offer-decline-${offer.id}`}
          >
            {o.decline}
          </Button>
        </div>
      )}
      {offer.can_pay && (
        <div className="mt-3">
          <Button
            size="sm"
            variant="hero"
            disabled={busy !== null}
            onClick={() => void pay()}
            data-testid={`offer-pay-${offer.id}`}
          >
            {busy === "pay" && <Loader2 className="me-1 h-3 w-3 animate-spin" />}
            {o.payNow}
          </Button>
        </div>
      )}
      {offer.can_cancel && (
        <div className="mt-3">
          <Button
            size="sm"
            variant="outline"
            disabled={busy !== null}
            onClick={() => void run("cancel")}
            data-testid={`offer-cancel-${offer.id}`}
          >
            {o.cancel}
          </Button>
        </div>
      )}

      <button
        type="button"
        className="mt-3 flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
        onClick={() => void toggleHistory()}
      >
        {showHistory ? <ChevronUp className="h-3 w-3" /> : <ChevronDown className="h-3 w-3" />}
        {showHistory ? o.historyHide : o.history}
      </button>
      {showHistory && history && (
        <ul className="mt-1 space-y-0.5 text-xs text-muted-foreground">
          {history.map((h) => (
            <li key={h.id}>
              {(o as Record<string, unknown>)[h.action] as string} ·{" "}
              {new Date(h.created_at).toLocaleString(dateLocale())}
              {h.actor ? ` · ${h.actor}` : ""}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
