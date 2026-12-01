import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Loader2, Mail } from "lucide-react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { fetchContactMessages, updateContactMessage } from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";

/** QA B-44 / LP-07: messages sent through the public contact form. */
export function ContactMessagesPanel() {
  const { t } = useAppT();
  const a = t.adminFeedbacks;
  const queryClient = useQueryClient();
  const { data, isLoading, isError, error } = useQuery({
    queryKey: ["admin", "contact-messages"],
    queryFn: fetchContactMessages,
  });
  const mark = useMutation({
    mutationFn: ({ id, status }: { id: number; status: "new" | "handled" }) =>
      updateContactMessage(id, status),
    onSuccess: () =>
      void queryClient.invalidateQueries({ queryKey: ["admin", "contact-messages"] }),
    onError: (cause) => toast.error(errorMessage(cause, a.contactEmpty)),
  });

  if (isLoading)
    return (
      <div className="grid place-items-center py-16 text-muted-foreground">
        <Loader2 className="h-6 w-6 animate-spin" />
      </div>
    );
  if (isError)
    return <p className="text-sm text-destructive">{errorMessage(error, a.contactEmpty)}</p>;

  const rows = data?.data ?? [];
  if (rows.length === 0)
    return <p className="py-10 text-center text-sm text-muted-foreground">{a.contactEmpty}</p>;

  return (
    <div className="space-y-3" data-testid="contact-messages">
      {rows.map((m) => (
        <Card key={m.id} className="border-border/70 p-4 shadow-soft">
          <div className="flex flex-wrap items-center gap-2">
            <Mail className="h-4 w-4 text-primary" />
            <span className="font-semibold">{m.name}</span>
            <a className="text-sm text-primary hover:underline" href={`mailto:${m.email}`}>
              {m.email}
            </a>
            <Badge variant={m.status === "new" ? "default" : "secondary"}>
              {m.status === "new" ? a.contactNew : a.contactHandled}
            </Badge>
            <span className="ms-auto text-xs text-muted-foreground">
              {m.created_at ? new Date(m.created_at).toLocaleString(dateLocale()) : ""}
            </span>
          </div>
          {m.subject && <p className="mt-2 text-sm font-medium">{m.subject}</p>}
          <p dir="auto" className="mt-1 whitespace-pre-wrap text-sm text-muted-foreground">
            {m.message}
          </p>
          <div className="mt-3 flex flex-wrap items-center gap-3 text-xs text-muted-foreground">
            <span>{m.email_status === "sent" ? a.contactEmailSent : a.contactEmailNotSent}</span>
            {m.status === "new" && (
              <Button
                size="sm"
                variant="outline"
                disabled={mark.isPending}
                onClick={() => mark.mutate({ id: m.id, status: "handled" })}
              >
                {a.contactMarkHandled}
              </Button>
            )}
          </div>
        </Card>
      ))}
    </div>
  );
}
