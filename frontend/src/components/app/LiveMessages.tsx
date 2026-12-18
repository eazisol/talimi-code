import { dateLocale } from "@/lib/i18n-lang";
import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { CONVERSATIONS_UNREAD_KEY } from "@/lib/message-unread";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { cn } from "@/lib/utils";
import { toast } from "sonner";
import {
  Search,
  Send,
  MessageSquare,
  ArrowLeft,
  Loader2,
  WifiOff,
  CalendarClock,
  HandCoins,
  Video,
} from "lucide-react";
import { useAppT, errorMessage } from "@/lib/i18n-app";
import { ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { ChatOfferCard } from "@/components/app/ChatOfferCard";
import { RequestBookingDialog, RequestPaymentDialog } from "@/components/app/ProviderOfferDialogs";
import { ZoomMeetingCard } from "@/components/app/ZoomMeetingCard";
import { ZoomMeetingDialog } from "@/components/app/ZoomMeetingDialog";
import { subscribeToConversationMessages } from "@/lib/chat-socket";
import {
  AVATAR_TINTS,
  initialsOf,
  messagesApi,
  type ConversationDto,
  type MessageDto,
} from "@/lib/sessions-api";

function clockOf(iso?: string) {
  if (!iso) return "";
  return new Date(iso).toLocaleTimeString(dateLocale(), { hour: "2-digit", minute: "2-digit" });
}

/** Splits a chat message into plain text and http(s) links so a shared meeting link is clickable. */
function MessageText({ body, linkClass }: { body: string; linkClass?: string }) {
  const parts = body.split(/(https?:\/\/[^\s<>"']+)/gi);
  return (
    <p dir="auto" className="whitespace-pre-wrap">
      {parts.map((part, index) => {
        if (index % 2 === 0) return part;
        // Trailing punctuation belongs to the sentence, not to the link.
        const tail = /[.,;:!?)\]]+$/.exec(part)?.[0] ?? "";
        const url = tail ? part.slice(0, -tail.length) : part;
        return (
          <span key={index}>
            <a
              href={url}
              target="_blank"
              rel="noopener noreferrer"
              className={cn("break-all underline underline-offset-2", linkClass)}
            >
              {url}
            </a>
            {tail}
          </span>
        );
      })}
    </p>
  );
}

function mergeMessages(current: MessageDto[], incoming: MessageDto[]) {
  const byId = new Map(current.map((message) => [message.id, message]));
  incoming.forEach((message) => byId.set(message.id, message));
  return [...byId.values()].sort((a, b) => a.id - b.id);
}

function newestMessage(messages: MessageDto[]) {
  return messages.length
    ? messages.reduce((newest, item) => (item.id > newest.id ? item : newest), messages[0])
    : null;
}

function conversationTimestamp(conversation: ConversationDto) {
  return (
    new Date(
      conversation.last_message?.created_at ?? conversation.last_message_at ?? 0,
    ).getTime() || 0
  );
}

function sortConversations(conversations: ConversationDto[]) {
  return [...conversations].sort(
    (a, b) => conversationTimestamp(b) - conversationTimestamp(a) || b.id - a.id,
  );
}

function wait(ms: number) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

export function LiveMessages({
  emptyHint,
  initialConversationId,
}: {
  emptyHint: string;
  initialConversationId?: number;
}) {
  const { t } = useAppT();
  const queryClient = useQueryClient();
  const auth = useAuth();
  const isProvider = auth.me?.user.role === "mentor";
  const [bookingOpen, setBookingOpen] = useState(false);
  const [paymentOpen, setPaymentOpen] = useState(false);
  const [meetingOpen, setMeetingOpen] = useState(false);
  const { loadFailed, openFailed } = t.messages;
  const [conversations, setConversations] = useState<ConversationDto[]>([]);
  const [activeId, setActiveId] = useState<number | null>(null);
  const [messages, setMessages] = useState<MessageDto[]>([]);
  const [meId, setMeId] = useState<number | null>(null);
  const [q, setQ] = useState("");
  const [draft, setDraft] = useState("");
  const [loading, setLoading] = useState(true);
  const [threadLoading, setThreadLoading] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState("");
  const [threadError, setThreadError] = useState("");
  const [mobileOpen, setMobileOpen] = useState(false);
  const [socketReady, setSocketReady] = useState(false);
  const scrollRef = useRef<HTMLDivElement>(null);
  const lastIdRef = useRef(0);
  const activeIdRef = useRef<number | null>(null);
  // Synchronous guard: two quick Enter presses must never post the same draft twice.
  const sendingRef = useRef(false);
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    activeIdRef.current = activeId;
  }, [activeId]);

  const updateConversationFromMessages = useCallback(
    (conversationId: number, fresh: MessageDto[]) => {
      const newest = newestMessage(fresh);
      if (!newest) return;
      setConversations((prev) =>
        sortConversations(
          prev.map((conversation) =>
            conversation.id === conversationId
              ? {
                  ...conversation,
                  unread_count: 0,
                  last_message_at: newest.created_at,
                  last_message: {
                    id: newest.id,
                    body: newest.body,
                    sender_id: newest.sender_id,
                    created_at: newest.created_at,
                  },
                }
              : conversation,
          ),
        ),
      );
    },
    [],
  );

  const applyIncomingMessages = useCallback(
    (conversationId: number, fresh: MessageDto[], me?: number) => {
      if (typeof me === "number") setMeId(me);
      if (!fresh.length) return;
      lastIdRef.current = Math.max(lastIdRef.current, ...fresh.map((message) => message.id));
      setMessages((prev) => mergeMessages(prev, fresh));
      updateConversationFromMessages(conversationId, fresh);
    },
    [updateConversationFromMessages],
  );

  const loadThread = useCallback(async (conversationId: number, showSpinner = false) => {
    if (showSpinner) setThreadLoading(true);
    try {
      const { conversation, messages: list, me } = await messagesApi.thread(conversationId);
      if (activeIdRef.current !== conversationId) return;
      // Opening a thread marks it read on the server: refresh the sidebar and dashboard counters.
      void queryClient.invalidateQueries({ queryKey: CONVERSATIONS_UNREAD_KEY });
      setThreadError("");
      setMessages((prev) => (showSpinner ? list : mergeMessages(prev, list)));
      if (list.length)
        lastIdRef.current = Math.max(lastIdRef.current, ...list.map((message) => message.id));
      if (typeof me === "number") {
        setMeId(me);
      } else {
        const mine = list.find((message) => message.sender_id !== conversation.counterpart.id);
        setMeId(mine ? mine.sender_id : null);
      }
      const newest = newestMessage(list);
      setConversations((prev) => {
        const nextConversation = {
          ...conversation,
          unread_count: 0,
          last_message_at: newest?.created_at ?? conversation.last_message_at,
          last_message: newest
            ? {
                id: newest.id,
                body: newest.body,
                sender_id: newest.sender_id,
                created_at: newest.created_at,
              }
            : conversation.last_message,
        };
        const exists = prev.some((item) => item.id === conversationId);
        const next = exists
          ? prev.map((item) => (item.id === conversationId ? nextConversation : item))
          : [nextConversation, ...prev];
        return sortConversations(next);
      });
    } finally {
      if (showSpinner && activeIdRef.current === conversationId) setThreadLoading(false);
    }
  }, [queryClient]);

  useEffect(() => {
    let active = true;
    messagesApi
      .conversations()
      .then((data) => {
        if (!active) return;
        setConversations(sortConversations(data));
        const preferred =
          initialConversationId && data.some((c) => c.id === initialConversationId)
            ? initialConversationId
            : data[0]?.id;
        if (preferred) {
          setActiveId(preferred);
          if (initialConversationId) setMobileOpen(true);
        }
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, loadFailed));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [initialConversationId, loadFailed, reloadKey]);

  // Load the thread when switching conversations.
  useEffect(() => {
    if (activeId === null) return;
    lastIdRef.current = 0;
    setMessages([]);
    setThreadError("");
    loadThread(activeId, true).catch((cause) => {
      if (activeIdRef.current !== activeId) return;
      const message = errorMessage(cause, openFailed);
      setThreadError(message);
      toast.error(message);
    });
  }, [activeId, loadThread, openFailed]);

  useEffect(() => {
    if (activeId === null) {
      setSocketReady(false);
      return;
    }

    const unsubscribe = subscribeToConversationMessages(
      activeId,
      (message) => {
        applyIncomingMessages(activeId, [message]);
      },
      (status) => {
        setSocketReady(status === "subscribed");
      },
    );
    if (!unsubscribe) setSocketReady(false);

    return () => {
      setSocketReady(false);
      if (unsubscribe) unsubscribe();
    };
  }, [activeId, applyIncomingMessages]);

  // Fallback for environments where the realtime host is not configured yet.
  useEffect(() => {
    if (activeId === null || socketReady) return;
    const conversationId = activeId;
    let stopped = false;
    let controller: AbortController | null = null;

    async function loop() {
      let backoff = 1000;
      while (!stopped) {
        controller = new AbortController();
        const timeout = window.setTimeout(() => controller?.abort(), 25000);
        try {
          const lastId = lastIdRef.current;
          const { messages: fresh, me } = await messagesApi.poll(
            conversationId,
            lastId,
            controller.signal,
          );
          window.clearTimeout(timeout);
          if (stopped) return;
          applyIncomingMessages(conversationId, fresh, me);
          backoff = 1000;
          if (!fresh.length) await wait(1200);
        } catch {
          window.clearTimeout(timeout);
          if (controller?.signal.aborted && stopped) return;
          if (stopped) return;
          await loadThread(conversationId, false).catch(() => undefined);
          await wait(backoff);
          backoff = Math.min(8000, Math.round(backoff * 1.5));
        }
      }
    }

    void loop();
    return () => {
      stopped = true;
      controller?.abort();
    };
  }, [activeId, applyIncomingMessages, loadThread, socketReady]);

  // Fallback for mobile/webviews that occasionally suspend long-poll requests.
  useEffect(() => {
    if (activeId === null) return;
    const timer = window.setInterval(() => {
      if (document.visibilityState === "hidden") return;
      void loadThread(activeId, false).catch(() => undefined);
    }, 5000);
    return () => window.clearInterval(timer);
  }, [activeId, loadThread]);

  // Keep the conversation list fresh (new threads, unread badges).
  useEffect(() => {
    const timer = window.setInterval(() => {
      messagesApi
        .conversations()
        .then((data) =>
          setConversations(
            sortConversations(data.map((c) => (c.id === activeId ? { ...c, unread_count: 0 } : c))),
          ),
        )
        .catch(() => undefined);
    }, 5000);
    return () => window.clearInterval(timer);
  }, [activeId]);

  useEffect(() => {
    const el = scrollRef.current;
    if (!el) return;
    window.requestAnimationFrame(() => {
      window.setTimeout(() => {
        el.scrollTo({ top: el.scrollHeight, behavior: "smooth" });
      }, 50);
    });
  }, [messages.length, activeId]);

  useEffect(() => {
    lastIdRef.current = messages.length ? Math.max(...messages.map((m) => m.id)) : 0;
  }, [messages]);

  // An open offer can be answered from the other side: refresh the thread while one is waiting.
  const hasPendingOffer = messages.some((m) => m.offer?.status === "pending");
  useEffect(() => {
    if (activeId === null || !hasPendingOffer) return;
    const timer = setInterval(
      () => void loadThread(activeId, false).catch(() => undefined),
      15_000,
    );
    return () => clearInterval(timer);
  }, [activeId, hasPendingOffer, loadThread]);

  const active = conversations.find((c) => c.id === activeId) ?? null;
  const filtered = conversations.filter(
    (c) =>
      (c.counterpart.name ?? "").toLowerCase().includes(q.toLowerCase()) ||
      (c.subject ?? "").toLowerCase().includes(q.toLowerCase()),
  );

  async function send() {
    const text = draft.trim();
    if (!text || activeId === null || sending || sendingRef.current) return;
    sendingRef.current = true;
    setDraft("");
    setSending(true);
    try {
      const created = await messagesApi.send(activeId, text);
      lastIdRef.current = Math.max(lastIdRef.current, created.id);
      setMessages((prev) => mergeMessages(prev, [created]));
      setMeId(created.sender_id);
      setConversations((prev) =>
        sortConversations(
          prev.map((c) =>
            c.id === activeId
              ? {
                  ...c,
                  last_message_at: created.created_at,
                  last_message: {
                    id: created.id,
                    body: created.body,
                    sender_id: created.sender_id,
                    created_at: created.created_at,
                  },
                }
              : c,
          ),
        ),
      );
      // Long-poll / interval cover peers when broadcast is unavailable.
      void loadThread(activeId, false).catch(() => undefined);
    } catch (cause) {
      setDraft(text);
      if (
        cause instanceof ApiError &&
        cause.status === 429 &&
        cause.code === "MESSAGE_RATE_LIMITED"
      ) {
        toast.error(t.messages.rateLimited.replace("{seconds}", String(cause.retryAfter ?? 60)));
      } else {
        toast.error(errorMessage(cause, t.messages.notSent));
      }
    } finally {
      sendingRef.current = false;
      setSending(false);
    }
  }

  function retryThread() {
    if (activeId === null) return;
    setThreadError("");
    loadThread(activeId, true).catch((cause) => {
      if (activeIdRef.current !== activeId) return;
      const message = errorMessage(cause, openFailed);
      setThreadError(message);
      toast.error(message);
    });
  }

  if (loading)
    return (
      <div className="grid place-items-center py-24 text-muted-foreground">
        <Loader2 className="h-6 w-6 animate-spin" />
      </div>
    );
  if (error)
    return (
      <Card className="grid gap-3 border-destructive/40 p-6 text-sm text-destructive" role="alert">
        <p>{error}</p>
        <div>
          <Button
            variant="outline"
            size="sm"
            onClick={() => {
              setError("");
              setLoading(true);
              setReloadKey((n) => n + 1);
            }}
          >
            {t.messages.retry}
          </Button>
        </div>
      </Card>
    );

  // minmax(0, 1fr): a long name or unbroken word can never widen the column past the screen.
  return (
    <div className="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-[320px_minmax(0,1fr)]">
      <Card
        className={cn("min-w-0 border-border/70 p-0 shadow-soft", mobileOpen && "hidden lg:block")}
      >
        <div className="border-b border-border/70 p-3">
          <div className="relative">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={t.messages.searchPlaceholder}
              className="ps-9"
              value={q}
              onChange={(e) => setQ(e.target.value)}
            />
          </div>
        </div>
        <div className="max-h-[60vh] overflow-y-auto">
          {filtered.map((c, i) => (
            <button
              key={c.id}
              onClick={() => {
                setActiveId(c.id);
                setMobileOpen(true);
              }}
              className={cn(
                "flex w-full items-center gap-3 border-b border-border/50 p-3 text-start transition-colors hover:bg-secondary/60",
                c.id === activeId && "bg-secondary",
              )}
            >
              <Avatar className="h-10 w-10 shrink-0">
                <AvatarFallback
                  className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} font-bold text-primary-foreground`}
                >
                  {initialsOf(c.counterpart.name)}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1">
                <p dir="auto" className="truncate text-sm font-semibold">
                  {c.counterpart.name ?? t.messages.conversation}
                </p>
                <p dir="auto" className="truncate text-xs text-muted-foreground">
                  {c.last_message?.body ?? c.subject ?? t.messages.noMessagesYet}
                </p>
              </div>
              {c.unread_count > 0 && (
                <Badge className="bg-primary text-primary-foreground">{c.unread_count}</Badge>
              )}
            </button>
          ))}
          {filtered.length === 0 && (
            <p className="p-6 text-center text-sm text-muted-foreground">{emptyHint}</p>
          )}
        </div>
      </Card>

      <Card
        className={cn(
          "flex min-h-[60vh] min-w-0 flex-col border-border/70 p-0 shadow-soft",
          !mobileOpen && "hidden lg:flex",
        )}
      >
        {active ? (
          <>
            <div className="flex items-center gap-3 border-b border-border/70 p-4">
              <Button
                variant="ghost"
                size="icon"
                className="lg:hidden"
                aria-label={t.messages.back}
                onClick={() => setMobileOpen(false)}
              >
                <ArrowLeft className="h-4 w-4 rtl:rotate-180" />
              </Button>
              <Avatar className="h-10 w-10 shrink-0">
                <AvatarFallback className="bg-chart-1 font-bold text-primary-foreground">
                  {initialsOf(active.counterpart.name)}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1">
                <p className="truncate font-semibold">
                  {active.counterpart.name ?? t.messages.conversation}
                </p>
                <p className="truncate text-xs text-muted-foreground">
                  {active.subject ?? active.counterpart.role ?? ""}
                </p>
              </div>
              <Button
                variant="outline"
                size="icon"
                aria-label={t.zoomMeetings.button}
                title={t.zoomMeetings.button}
                data-testid="chat-video-button"
                onClick={() => setMeetingOpen(true)}
              >
                <Video className="h-4 w-4" />
              </Button>
            </div>

            {!socketReady && (
              <div
                className="flex items-center gap-2 border-b border-border/50 bg-secondary/40 px-4 py-2 text-xs text-muted-foreground"
                role="status"
              >
                <WifiOff className="h-3.5 w-3.5 shrink-0" aria-hidden />
                <span>{t.messages.pollingNote}</span>
              </div>
            )}

            <div
              ref={scrollRef}
              className="h-[60vh] max-h-[60vh] flex-1 space-y-3 overflow-y-auto overflow-x-hidden p-4"
            >
              {threadLoading && (
                <div className="grid place-items-center py-8 text-muted-foreground">
                  <Loader2 className="h-5 w-5 animate-spin" />
                </div>
              )}
              {!threadLoading && threadError && (
                <div className="grid place-items-center gap-3 py-10 text-center">
                  <p className="text-sm text-destructive">{threadError}</p>
                  <Button variant="outline" size="sm" onClick={retryThread}>
                    {t.messages.retry}
                  </Button>
                </div>
              )}
              {!threadLoading &&
                !threadError &&
                messages.map((m) => {
                  const mine =
                    meId !== null ? m.sender_id === meId : m.sender_id !== active.counterpart.id;
                  if (m.meeting) {
                    const meeting = m.meeting;
                    return (
                      <div
                        key={m.id}
                        className={cn("flex", mine ? "justify-end" : "justify-start")}
                      >
                        <ZoomMeetingCard
                          meeting={meeting}
                          meId={meId}
                          onChange={(next) =>
                            setMessages((prev) =>
                              prev.map((x) => (x.meeting?.id === next.id ? { ...x, meeting: next } : x)),
                            )
                          }
                        />
                      </div>
                    );
                  }
                  if (m.offer) {
                    return (
                      <div
                        key={m.id}
                        className={cn("flex", mine ? "justify-end" : "justify-start")}
                      >
                        <ChatOfferCard
                          offer={m.offer}
                          onChange={(next) =>
                            setMessages((prev) =>
                              prev.map((x) => (x.id === m.id ? { ...x, offer: next } : x)),
                            )
                          }
                        />
                      </div>
                    );
                  }
                  return (
                    <div key={m.id} className={cn("flex", mine ? "justify-end" : "justify-start")}>
                      <div
                        className={cn(
                          "max-w-[75%] break-words rounded-2xl px-4 py-2 text-sm shadow-soft",
                          mine
                            ? "bg-primary text-primary-foreground"
                            : "bg-secondary text-foreground",
                        )}
                      >
                        <MessageText body={m.body} />
                        <p
                          className={cn(
                            "mt-1 text-[10px]",
                            mine ? "text-primary-foreground/70" : "text-muted-foreground",
                          )}
                        >
                          {clockOf(m.created_at)}
                        </p>
                      </div>
                    </div>
                  );
                })}
              {!threadLoading && !threadError && messages.length === 0 && (
                <p className="py-10 text-center text-sm text-muted-foreground">
                  {t.messages.sayHello}
                </p>
              )}
            </div>

            {isProvider && activeId !== null && (
              <div className="flex flex-wrap gap-2 border-t border-border/70 px-3 pt-3">
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setBookingOpen(true)}
                  data-testid="request-booking"
                >
                  <CalendarClock className="me-1 h-4 w-4" /> {t.chatOffers.requestBooking}
                </Button>
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setPaymentOpen(true)}
                  data-testid="request-payment"
                >
                  <HandCoins className="me-1 h-4 w-4" /> {t.chatOffers.requestPayment}
                </Button>
              </div>
            )}
            <div className="flex items-center gap-2 border-t border-border/70 p-3">
              <Input
                value={draft}
                onChange={(e) => setDraft(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === "Enter" && !e.shiftKey) {
                    e.preventDefault();
                    void send();
                  }
                }}
                placeholder={t.messages.writePlaceholder}
                maxLength={5000}
                disabled={sending || Boolean(threadError)}
              />
              <Button
                variant="hero"
                size="icon"
                onClick={() => void send()}
                aria-label={t.messages.send}
                disabled={sending || !draft.trim() || Boolean(threadError)}
              >
                {sending ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <Send className="h-4 w-4" />
                )}
              </Button>
            </div>
          </>
        ) : (
          <div className="grid flex-1 place-items-center p-10 text-center text-muted-foreground">
            <div>
              <MessageSquare className="mx-auto mb-3 h-8 w-8" />
              {emptyHint}
            </div>
          </div>
        )}
      </Card>
      {activeId !== null && (
        <ZoomMeetingDialog
          conversationId={activeId}
          open={meetingOpen}
          onOpenChange={setMeetingOpen}
          onCreated={() => void loadThread(activeId, false).catch(() => undefined)}
        />
      )}
      {isProvider && activeId !== null && (
        <>
          <RequestBookingDialog
            conversationId={activeId}
            open={bookingOpen}
            onOpenChange={setBookingOpen}
            onCreated={() => void loadThread(activeId, false).catch(() => undefined)}
          />
          <RequestPaymentDialog
            conversationId={activeId}
            open={paymentOpen}
            onOpenChange={setPaymentOpen}
            onCreated={() => void loadThread(activeId, false).catch(() => undefined)}
          />
        </>
      )}
    </div>
  );
}
