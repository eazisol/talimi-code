import { useState } from "react";
import { useNavigate } from "@tanstack/react-router";
import { toast } from "sonner";
import { ShieldAlert, LogOut } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/lib/auth";
import { errorMessage } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";

/**
 * Always-visible warning that the current session belongs to an admin acting as
 * someone else. Deliberately loud: mistaking it for a real login is the whole
 * risk of an impersonation feature.
 */
export function ImpersonationBanner() {
  const auth = useAuth();
  const navigate = useNavigate();
  const { t } = useAppT();
  const ti = t.impersonation;
  const [stopping, setStopping] = useState(false);

  if (!auth.impersonation || !auth.user) return null;

  const stop = async () => {
    setStopping(true);
    try {
      await auth.stopImpersonating();
      toast.success(ti.backToAdmin);
      navigate({ to: "/admin/users" });
    } catch (e) {
      toast.error(errorMessage(e, ti.endError));
    } finally {
      setStopping(false);
    }
  };

  return (
    <div
      role="alert"
      className="sticky top-0 z-[70] flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-destructive/40 bg-destructive px-4 py-2 text-destructive-foreground"
    >
      <ShieldAlert className="h-4 w-4 shrink-0" />
      <p className="min-w-0 flex-1 text-sm">
        <span className="font-semibold">{fill(ti.viewingAs, { name: auth.user.name })}</span>
        <span className="opacity-90">
          {" "}
          {fill(ti.impersonatedBy, { name: auth.impersonation.by.name })}
        </span>
      </p>
      <Button
        size="sm"
        variant="secondary"
        className="h-8 shrink-0 gap-1.5"
        onClick={stop}
        disabled={stopping}
      >
        <LogOut className="h-3.5 w-3.5" />
        {stopping ? ti.leaving : ti.stop}
      </Button>
    </div>
  );
}
