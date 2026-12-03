import { useEffect, useRef, useState } from "react";
import { useN7 } from "@/lib/i18n/n7";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { ApiError } from "@/lib/api";
import { dateLocale } from "@/lib/i18n-lang";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { offersApi, type ChatOfferDto, type OfferSlots } from "@/lib/offers-api";

const MAX_SLOTS = 5;

function newKey() {
  return typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

function money(cents: number) {
  return (cents / 100).toLocaleString(dateLocale(), {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
}

/** The provider's "Request booking" dialog: real available slots, the existing price, nothing invented. */
export function RequestBookingDialog({
  conversationId,
  open,
  onOpenChange,
  onCreated,
}: {
  conversationId: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (offer: ChatOfferDto) => void;
}) {
  const { t } = useAppT();
  const o = t.chatOffers;
  const [data, setData] = useState<OfferSlots | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [type, setType] = useState<"zoom" | "chat">("zoom");
  const [duration, setDuration] = useState(60);
  const [title, setTitle] = useState("");
  const [description, setDescription] = useState("");
  const [picked, setPicked] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  // One key per dialog opening: a double click or a retry sends the same offer once.
  const key = useRef(newKey());

  useEffect(() => {
    if (!open) return;
    key.current = newKey();
    setPicked([]);
    setLoadFailed(false);
    let cancelled = false;
    offersApi
      .slots(conversationId)
      .then((r) => !cancelled && setData(r))
      .catch(() => !cancelled && setLoadFailed(true));
    return () => {
      cancelled = true;
    };
  }, [open, conversationId]);

  function toggle(slot: string) {
    setPicked((cur) =>
      cur.includes(slot)
        ? cur.filter((s) => s !== slot)
        : cur.length >= MAX_SLOTS
          ? cur
          : [...cur, slot],
    );
  }

  async function submit() {
    if (busy || picked.length === 0) return;
    setBusy(true);
    try {
      const offer = await offersApi.createBooking(
        conversationId,
        {
          type,
          duration_minutes: duration,
          slots: picked,
          title: title.trim() || undefined,
          description: description.trim() || undefined,
        },
        key.current,
      );
      toast.success(o.sent);
      onCreated(offer);
      onOpenChange(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : o.failed);
    } finally {
      setBusy(false);
    }
  }

  const price = data ? (type === "chat" ? data.prices.chat : data.prices.zoom) : null;
  const days = data?.days ?? [];

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{o.bookingTitle}</DialogTitle>
          <DialogDescription>{o.bookingIntro}</DialogDescription>
        </DialogHeader>

        {loadFailed && <p className="text-sm text-destructive">{o.loadSlotsFailed}</p>}
        {data && days.length === 0 && <p className="text-sm text-muted-foreground">{o.noSlots}</p>}

        <div className="space-y-3">
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.titleLabel}</span>
            <Input
              value={title}
              maxLength={160}
              onChange={(e) => setTitle(e.target.value)}
              data-testid="offer-title"
            />
          </label>
          <div className="grid grid-cols-2 gap-3">
            <label className="block text-sm">
              <span className="mb-1 block text-muted-foreground">{o.typeLabel}</span>
              <select
                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                value={type}
                onChange={(e) => setType(e.target.value as "zoom" | "chat")}
                data-testid="offer-type"
              >
                <option value="zoom">{o.sessionType.zoom}</option>
                <option value="chat">{o.sessionType.chat}</option>
              </select>
            </label>
            <label className="block text-sm">
              <span className="mb-1 block text-muted-foreground">{o.durationLabel}</span>
              <Input
                type="number"
                min={15}
                max={180}
                step={15}
                value={duration}
                onChange={(e) => setDuration(Number(e.target.value) || 60)}
                data-testid="offer-duration"
              />
            </label>
          </div>
          {price !== null && (
            <p className="text-xs text-muted-foreground" dir="auto">
              {fill(o.priceFromProfile, { price: money(price) })}
            </p>
          )}
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.descriptionLabel}</span>
            <Textarea
              value={description}
              maxLength={2000}
              onChange={(e) => setDescription(e.target.value)}
            />
          </label>

          <div>
            <p className="mb-1 text-sm font-medium">
              {o.slotsLabel}{" "}
              <span className="text-xs font-normal text-muted-foreground">
                {fill(o.slotsHint, { max: MAX_SLOTS })}
              </span>
            </p>
            {data && (
              <p className="mb-2 text-xs text-muted-foreground">
                {fill(o.timeZone, { zone: data.timezone })}
              </p>
            )}
            <div className="max-h-48 space-y-2 overflow-y-auto pe-1">
              {days.slice(0, 14).map((day) => (
                <div key={day.date}>
                  <p className="text-xs font-medium">
                    {new Intl.DateTimeFormat(dateLocale(), {
                      weekday: "short",
                      day: "numeric",
                      month: "short",
                    }).format(new Date(`${day.date}T12:00:00`))}
                  </p>
                  <div className="mt-1 flex flex-wrap gap-1.5">
                    {day.slots.map((time) => {
                      const slot = `${day.date} ${time}`;
                      return (
                        <button
                          key={slot}
                          type="button"
                          onClick={() => toggle(slot)}
                          aria-pressed={picked.includes(slot)}
                          data-testid={`pick-slot-${slot.replace(/[^0-9]/g, "")}`}
                          className={`rounded-full border px-2.5 py-1 text-xs ${picked.includes(slot) ? "border-primary bg-primary/10 text-primary" : "border-border"}`}
                        >
                          {time}
                        </button>
                      );
                    })}
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>

        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>
            {o.cancelDialog}
          </Button>
          <Button
            variant="hero"
            disabled={busy || picked.length === 0}
            onClick={() => void submit()}
            data-testid="offer-send-booking"
          >
            {busy ? (
              <>
                <Loader2 className="me-1 h-4 w-4 animate-spin" /> {o.sending}
              </>
            ) : (
              o.send
            )}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** The provider's "Request payment" dialog. Nothing is charged: the dialog says so. */
export function RequestPaymentDialog({
  conversationId,
  open,
  onOpenChange,
  onCreated,
}: {
  conversationId: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (offer: ChatOfferDto) => void;
}) {
  const { t } = useAppT();
  const o = t.chatOffers;
  const [amount, setAmount] = useState("");
  const [quantity, setQuantity] = useState("");
  const [title, setTitle] = useState("");
  const [description, setDescription] = useState("");
  const [busy, setBusy] = useState(false);
  const key = useRef(newKey());
  const n7 = useN7();
  const [currency, setCurrency] = useState<"" | "USD" | "ILS">("");

  useEffect(() => {
    if (open) {
      key.current = newKey();
      setAmount("");
      setQuantity("");
      setTitle("");
      setDescription("");
      setCurrency("");
    }
  }, [open]);

  const cents = Math.round(Number(amount.replace(",", ".")) * 100);
  const qty = quantity.trim() === "" ? null : Math.floor(Number(quantity));
  const valid =
    Number.isFinite(cents) &&
    cents >= 1 &&
    (qty === null || (Number.isFinite(qty) && qty >= 1 && qty <= 1000));

  async function submit() {
    if (busy || !valid) return;
    setBusy(true);
    try {
      const offer = await offersApi.createPayment(
        conversationId,
        {
          amount_cents: cents,
          message_quantity: qty ?? undefined,
          title: title.trim() || undefined,
          description: description.trim() || undefined,
          currency: currency || undefined,
        },
        key.current,
      );
      toast.success(o.sent);
      onCreated(offer);
      onOpenChange(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : o.failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{o.paymentTitle}</DialogTitle>
          <DialogDescription>{o.paymentIntro}</DialogDescription>
        </DialogHeader>
        <div className="space-y-3">
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.amountLabel}</span>
            <Input
              type="number"
              inputMode="decimal"
              min="0.01"
              step="0.01"
              value={amount}
              onChange={(e) => setAmount(e.target.value)}
              dir="ltr"
              data-testid="offer-amount"
            />
          </label>
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{n7.billing.currency}</span>
            <select
              className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
              value={currency}
              onChange={(e) => setCurrency(e.target.value as "" | "USD" | "ILS")}
              data-testid="offer-currency"
            >
              <option value="">—</option>
              <option value="USD">USD</option>
              <option value="ILS">ILS</option>
            </select>
          </label>
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.packageQuantityLabel}</span>
            <Input
              type="number"
              inputMode="numeric"
              min="1"
              max="1000"
              step="1"
              value={quantity}
              onChange={(e) => setQuantity(e.target.value)}
              dir="ltr"
              data-testid="offer-message-quantity"
            />
          </label>
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.titleLabel}</span>
            <Input value={title} maxLength={160} onChange={(e) => setTitle(e.target.value)} />
          </label>
          <label className="block text-sm">
            <span className="mb-1 block text-muted-foreground">{o.descriptionLabel}</span>
            <Textarea
              value={description}
              maxLength={2000}
              onChange={(e) => setDescription(e.target.value)}
            />
          </label>
          <p className="rounded-lg bg-secondary/60 p-2 text-xs text-muted-foreground">
            {o.paymentNotice} {o.currencyNotice}
          </p>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>
            {o.cancelDialog}
          </Button>
          <Button
            variant="hero"
            disabled={busy || !valid}
            onClick={() => void submit()}
            data-testid="offer-send-payment"
          >
            {busy ? (
              <>
                <Loader2 className="me-1 h-4 w-4 animate-spin" /> {o.sending}
              </>
            ) : (
              o.sendRequest
            )}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
