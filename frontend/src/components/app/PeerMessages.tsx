import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { apiRequest } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

const TEXT = {
  en: {
    inbox: "Inbox", requests: "Requests", sent: "Sent",
    findTitle: "Message a student by username", findPlaceholder: "Exact @username", find: "Find",
    notFound: "No student with that exact username", message: "Message", firstMessage: "Write your first message (it is sent as a request)",
    sendRequest: "Send request", requestSent: "Request sent. You can write more after it is accepted.",
    empty: "Nothing here yet", pending: "Pending", anonymousStudent: "Anonymous student",
    accept: "Accept", decline: "Decline", block: "Block", report: "Report", reveal: "Reveal my identity",
    revealConfirm: "Reveal who you are to this student? This cannot be undone.",
    reportReason: "Why are you reporting this conversation?", reported: "Reported to Talimi",
    write: "Write a message…", send: "Send", waiting: "Waiting for the other student to accept your request.",
    open: "Open", back: "Back", failed: "Something went wrong", sharedCard: "Shared a summary with you",
    privacyTitle: "Allow message requests from other students", privacyHint: "Turn off to stop receiving new requests.",
  },
  he: {
    inbox: "תיבת הדואר", requests: "בקשות", sent: "נשלחו",
    findTitle: "שלחו הודעה לסטודנט לפי שם משתמש", findPlaceholder: "שם משתמש מדויק (@)", find: "חיפוש",
    notFound: "לא נמצא סטודנט עם שם המשתמש המדויק הזה", message: "הודעה", firstMessage: "כתבו את ההודעה הראשונה (היא נשלחת כבקשה)",
    sendRequest: "שליחת בקשה", requestSent: "הבקשה נשלחה. אפשר להמשיך לכתוב אחרי שתאושר.",
    empty: "אין כאן עדיין כלום", pending: "ממתין", anonymousStudent: "סטודנט אנונימי",
    accept: "אישור", decline: "דחייה", block: "חסימה", report: "דיווח", reveal: "חשיפת הזהות שלי",
    revealConfirm: "לחשוף לסטודנט הזה מי אתם? אי אפשר לבטל.",
    reportReason: "מדוע אתם מדווחים על השיחה?", reported: "הדיווח נשלח לתלימי",
    write: "כתבו הודעה…", send: "שליחה", waiting: "ממתינים שהסטודנט השני יאשר את הבקשה.",
    open: "פתיחה", back: "חזרה", failed: "משהו השתבש", sharedCard: "שיתף איתך סיכום",
    privacyTitle: "אפשר בקשות הודעה מסטודנטים אחרים", privacyHint: "כבו כדי להפסיק לקבל בקשות חדשות.",
  },
  ar: {
    inbox: "الوارد", requests: "الطلبات", sent: "المُرسَلة",
    findTitle: "راسل طالبًا عبر اسم المستخدم", findPlaceholder: "اسم المستخدم بالضبط (@)", find: "بحث",
    notFound: "لا يوجد طالب بهذا الاسم تمامًا", message: "مراسلة", firstMessage: "اكتب رسالتك الأولى (تُرسل كطلب)",
    sendRequest: "إرسال الطلب", requestSent: "تم إرسال الطلب. يمكنك الكتابة أكثر بعد قبوله.",
    empty: "لا شيء هنا بعد", pending: "قيد الانتظار", anonymousStudent: "طالب مجهول",
    accept: "قبول", decline: "رفض", block: "حظر", report: "إبلاغ", reveal: "كشف هويتي",
    revealConfirm: "هل تريد كشف هويتك لهذا الطالب؟ لا يمكن التراجع.",
    reportReason: "لماذا تُبلّغ عن هذه المحادثة؟", reported: "تم الإبلاغ إلى تعليمي",
    write: "اكتب رسالة…", send: "إرسال", waiting: "بانتظار قبول الطالب الآخر لطلبك.",
    open: "فتح", back: "رجوع", failed: "حدث خطأ ما", sharedCard: "شارك معك ملخصًا",
    privacyTitle: "السماح بطلبات المراسلة من الطلاب الآخرين", privacyHint: "أوقفه لعدم استلام طلبات جديدة.",
  },
} as const;

type Conv = {
  id: number;
  status: string;
  role: "initiator" | "recipient";
  counterpart: { anonymous: boolean; name: string | null; username: string | null };
  can_reveal: boolean;
  can_send: boolean;
  last_message: string | null;
  unread: number;
  messages?: { id: number; mine: boolean; body: string | null; card: { type: string; id: number } | null }[];
};

export function PeerMessages() {
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const [box, setBox] = useState<"inbox" | "requests" | "sent">("inbox");
  const [list, setList] = useState<Conv[]>([]);
  const [open, setOpen] = useState<Conv | null>(null);
  const [text, setText] = useState("");
  const [uname, setUname] = useState("");
  const [found, setFound] = useState<{ username: string; display_name: string } | null>(null);
  const [searched, setSearched] = useState(false);
  const [first, setFirst] = useState("");

  // Only the latest request may update the list: switching tabs quickly must not let a stale answer win.
  const latest = useRef(0);
  const load = useCallback(async () => {
    const ticket = ++latest.current;
    try {
      const r = await apiRequest<Conv[]>(`/peer/conversations?box=${box}`);
      if (ticket === latest.current) setList(r);
    } catch {
      if (ticket === latest.current) setList([]);
    }
  }, [box]);

  useEffect(() => {
    void load();
  }, [load]);

  async function openConv(id: number) {
    const r = await apiRequest<Conv>(`/peer/conversations/${id}`);
    setOpen(r);
  }
  async function act(path: string, body?: unknown) {
    if (!open) return;
    try {
      await apiRequest(`/peer/conversations/${open.id}/${path}`, { method: "POST", body: body ?? {} });
      if (path === "decline" || path === "block") setOpen(null);
      else await openConv(open.id);
      await load();
    } catch {
      toast.error(x.failed);
    }
  }
  async function find() {
    setSearched(true);
    try {
      const r = await apiRequest<{ username: string; display_name: string }>(`/users/by-username/${encodeURIComponent(uname.trim().replace(/^@/, ""))}`);
      setFound(r);
    } catch {
      setFound(null);
    }
  }
  async function sendRequest() {
    if (!found) return;
    try {
      await apiRequest("/peer/conversations", { method: "POST", body: { username: found.username, body: first } });
      toast.success(x.requestSent);
      setFirst("");
      setFound(null);
      setUname("");
      setSearched(false);
      setBox("sent"); // the box change reloads the list
    } catch {
      toast.error(x.failed);
    }
  }
  const name = (c: Conv) => (c.counterpart.anonymous ? x.anonymousStudent : `${c.counterpart.name ?? ""}${c.counterpart.username ? ` @${c.counterpart.username}` : ""}`);

  if (open) {
    return (
      <Card className="p-4" data-testid="peer-thread">
        <div className="flex items-center justify-between gap-2">
          <Button variant="ghost" size="sm" onClick={() => setOpen(null)}>{x.back}</Button>
          <p className="font-semibold" dir="auto" data-testid="peer-counterpart">{name(open)}</p>
        </div>
        <div className="mt-3 max-h-[50vh] space-y-2 overflow-y-auto">
          {open.messages?.map((m) => (
            <div key={m.id} className={`flex ${m.mine ? "justify-end" : "justify-start"}`}>
              <p dir="auto" className={`max-w-[80%] rounded-2xl px-3 py-2 text-sm ${m.mine ? "bg-primary text-primary-foreground" : "bg-secondary"}`}>
                {m.card ? x.sharedCard : m.body}
              </p>
            </div>
          ))}
        </div>
        {open.role === "recipient" && open.status === "pending" && (
          <div className="mt-3 flex flex-wrap gap-2">
            <Button size="sm" onClick={() => void act("accept")}>{x.accept}</Button>
            <Button size="sm" variant="outline" onClick={() => void act("decline")}>{x.decline}</Button>
            <Button size="sm" variant="outline" onClick={() => void act("block")}>{x.block}</Button>
          </div>
        )}
        {open.role === "initiator" && open.status !== "accepted" && <p className="mt-3 text-sm text-muted-foreground">{x.waiting}</p>}
        {open.can_reveal && (
          <Button size="sm" variant="outline" className="mt-3" onClick={() => { if (window.confirm(x.revealConfirm)) void act("reveal"); }}>
            {x.reveal}
          </Button>
        )}
        {open.can_send && (
          <form className="mt-3 flex gap-2" onSubmit={(e) => { e.preventDefault(); if (!text.trim()) return; void act("messages", { body: text }).then(() => setText("")); }}>
            <Input dir="auto" value={text} placeholder={x.write} onChange={(e) => setText(e.target.value)} />
            <Button type="submit" size="sm">{x.send}</Button>
          </form>
        )}
        <div className="mt-3 flex gap-2">
          {open.status === "accepted" && <Button size="sm" variant="ghost" onClick={() => void act("block")}>{x.block}</Button>}
          <Button size="sm" variant="ghost" onClick={() => { const r = window.prompt(x.reportReason); if (r !== null) void act("report", { reason: r }).then(() => toast.success(x.reported)); }}>{x.report}</Button>
        </div>
      </Card>
    );
  }

  return (
    <div className="space-y-4" data-testid="peer-messages">
      <Card className="p-4">
        <p className="font-medium">{x.findTitle}</p>
        <div className="mt-2 flex gap-2">
          <span dir="ltr" className="self-center text-muted-foreground">@</span>
          <Input dir="ltr" value={uname} placeholder={x.findPlaceholder} aria-label={x.findTitle} onChange={(e) => setUname(e.target.value)} />
          <Button size="sm" onClick={() => void find()} disabled={!uname.trim()}>{x.find}</Button>
        </div>
        {searched && !found && <p className="mt-2 text-sm text-muted-foreground">{x.notFound}</p>}
        {found && (
          <div className="mt-3 space-y-2" data-testid="peer-found">
            <p dir="auto" className="font-semibold">{found.display_name} <span dir="ltr" className="text-muted-foreground">@{found.username}</span></p>
            <Textarea dir="auto" value={first} placeholder={x.firstMessage} onChange={(e) => setFirst(e.target.value)} />
            <Button size="sm" disabled={!first.trim()} onClick={() => void sendRequest()}>{x.sendRequest}</Button>
          </div>
        )}
      </Card>
      <div className="flex gap-2" role="tablist">
        {(["inbox", "requests", "sent"] as const).map((b) => (
          <Button key={b} size="sm" variant={box === b ? "brand" : "outline"} role="tab" aria-selected={box === b} onClick={() => setBox(b)}>
            {x[b]}
          </Button>
        ))}
      </div>
      <div className="space-y-2">
        {list.length === 0 && <p className="text-sm text-muted-foreground">{x.empty}</p>}
        {list.map((c) => (
          <Card key={c.id} className="flex items-center justify-between gap-3 p-3">
            <div className="min-w-0">
              <p dir="auto" className="truncate font-medium">{name(c)}</p>
              <p dir="auto" className="truncate text-sm text-muted-foreground">{c.status === "pending" && c.role === "initiator" ? x.pending : c.last_message}</p>
            </div>
            <Button size="sm" variant="outline" onClick={() => void openConv(c.id)}>{x.open}</Button>
          </Card>
        ))}
      </div>
    </div>
  );
}
