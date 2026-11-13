import type { ReactNode } from "react";
import { Loader2, AlertTriangle, CheckCircle2, Sparkles } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { useAppT } from "@/lib/i18n-app";

/**
 * Shared screen-state building blocks.
 * Use across pages with actions (bookings, uploads, deletes, recordings, moderation).
 */

export function LoadingState({ title: titleProp, hint }: { title?: string; hint?: string }) {
  const { t } = useAppT();
  const title = titleProp ?? t.states.loading;
  return (
    <Card className="border-border/70 p-8 shadow-soft">
      <div className="flex flex-col items-center gap-3 text-center">
        <div className="grid h-14 w-14 place-items-center rounded-2xl bg-primary/10 text-primary">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
        <div>
          <p className="font-display text-lg font-bold">{title}</p>
          {hint && <p className="mt-1 text-sm text-muted-foreground">{hint}</p>}
        </div>
      </div>
    </Card>
  );
}

/**
 * Processing state for AI-heavy tasks like summarising a recording.
 * Shows step chips so users know what's happening if they click a "Processing" summary.
 */
export function ProcessingState({
  title: titleProp,
  steps: stepsProp,
  activeStep = 1,
}: {
  title?: string;
  steps?: string[];
  activeStep?: number;
}) {
  const { t } = useAppT();
  const title = titleProp ?? t.states.processingTitle;
  const steps = stepsProp ?? [
    t.states.stepTranscribing,
    t.states.stepExtracting,
    t.states.stepBuilding,
  ];
  return (
    <Card className="border-border/70 p-8 shadow-soft">
      <div className="mx-auto flex max-w-md flex-col items-center gap-4 text-center">
        <div className="grid h-14 w-14 place-items-center rounded-2xl bg-gradient-brand text-primary-foreground shadow-glow">
          <Sparkles className="h-6 w-6" />
        </div>
        <div>
          <p className="font-display text-lg font-bold">{title}</p>
          <p className="mt-1 text-sm text-muted-foreground">{t.states.processingBody}</p>
        </div>
        <ul className="w-full space-y-2 text-start">
          {steps.map((s, i) => {
            const done = i < activeStep;
            const active = i === activeStep;
            return (
              <li
                key={s}
                className={`flex items-center gap-3 rounded-lg border px-3 py-2 text-sm ${
                  active
                    ? "border-primary/40 bg-primary/5 text-foreground"
                    : done
                      ? "border-success/40 bg-success/5 text-foreground"
                      : "border-border/60 text-muted-foreground"
                }`}
              >
                {done ? (
                  <CheckCircle2 className="h-4 w-4 text-success" />
                ) : active ? (
                  <Loader2 className="h-4 w-4 animate-spin text-primary" />
                ) : (
                  <span className="h-4 w-4 rounded-full border border-current" />
                )}
                <span>{s}</span>
              </li>
            );
          })}
        </ul>
      </div>
    </Card>
  );
}

export function ErrorState({
  title: titleProp,
  message: messageProp,
  onRetry,
  onSecondary,
  secondaryLabel: secondaryLabelProp,
}: {
  title?: string;
  message?: string;
  onRetry?: () => void;
  onSecondary?: () => void;
  secondaryLabel?: string;
}) {
  const { t } = useAppT();
  const title = titleProp ?? t.states.errorTitle;
  const message = messageProp ?? t.states.errorMessage;
  const secondaryLabel = secondaryLabelProp ?? t.states.goBack;
  return (
    <Card className="border-destructive/40 p-8 shadow-soft">
      <div className="flex flex-col items-center gap-3 text-center">
        <div className="grid h-14 w-14 place-items-center rounded-2xl bg-destructive/10 text-destructive">
          <AlertTriangle className="h-6 w-6" />
        </div>
        <div>
          <p className="font-display text-lg font-bold">{title}</p>
          <p className="mt-1 max-w-md text-sm text-muted-foreground">{message}</p>
        </div>
        <div className="mt-2 flex flex-wrap justify-center gap-2">
          {onRetry && (
            <Button variant="brand" onClick={onRetry}>
              {t.states.tryAgain}
            </Button>
          )}
          {onSecondary && (
            <Button variant="outline" onClick={onSecondary}>
              {secondaryLabel}
            </Button>
          )}
        </div>
      </div>
    </Card>
  );
}

export function SuccessState({
  title: titleProp,
  message,
  primary,
  secondary,
}: {
  title?: string;
  message?: string;
  primary?: { label: string; onClick: () => void };
  secondary?: { label: string; onClick: () => void };
}) {
  const { t } = useAppT();
  const title = titleProp ?? t.states.successTitle;
  return (
    <Card className="border-success/40 p-8 shadow-soft">
      <div className="flex flex-col items-center gap-3 text-center">
        <div className="grid h-14 w-14 place-items-center rounded-2xl bg-success/10 text-success">
          <CheckCircle2 className="h-6 w-6" />
        </div>
        <div>
          <p className="font-display text-lg font-bold">{title}</p>
          {message && <p className="mt-1 max-w-md text-sm text-muted-foreground">{message}</p>}
        </div>
        <div className="mt-2 flex flex-wrap justify-center gap-2">
          {primary && (
            <Button variant="brand" onClick={primary.onClick}>
              {primary.label}
            </Button>
          )}
          {secondary && (
            <Button variant="outline" onClick={secondary.onClick}>
              {secondary.label}
            </Button>
          )}
        </div>
      </div>
    </Card>
  );
}

/**
 * Destructive-action confirmation modal. Wraps AlertDialog for consistent copy.
 * Prefer this over window.confirm() for delete / cancel / archive flows.
 */
export function ConfirmDialog({
  open,
  onOpenChange,
  title,
  description,
  confirmLabel: confirmLabelProp,
  cancelLabel: cancelLabelProp,
  destructive = false,
  onConfirm,
  children,
}: {
  open: boolean;
  onOpenChange: (v: boolean) => void;
  title: string;
  description?: string;
  confirmLabel?: string;
  cancelLabel?: string;
  destructive?: boolean;
  onConfirm: () => void;
  children?: ReactNode;
}) {
  const { t } = useAppT();
  const confirmLabel = confirmLabelProp ?? t.states.confirm;
  const cancelLabel = cancelLabelProp ?? t.states.cancel;
  return (
    <AlertDialog open={open} onOpenChange={onOpenChange}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{title}</AlertDialogTitle>
          {description && <AlertDialogDescription>{description}</AlertDialogDescription>}
        </AlertDialogHeader>
        {children}
        <AlertDialogFooter>
          <AlertDialogCancel>{cancelLabel}</AlertDialogCancel>
          <AlertDialogAction
            onClick={onConfirm}
            className={
              destructive
                ? "bg-destructive text-destructive-foreground hover:bg-destructive/90"
                : ""
            }
          >
            {confirmLabel}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
