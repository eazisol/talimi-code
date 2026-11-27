import { createContext, useCallback, useContext, useRef, useState, type ReactNode } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { ApiError } from "@/lib/api";
import { integrationsApi } from "@/lib/integrations-api";
import { useAppT } from "@/lib/i18n-app";

type Runner = <T>(action: () => Promise<T>) => Promise<T>;

const Ctx = createContext<Runner | null>(null);

/**
 * Credential-changing calls need a recent password confirmation. `withReauth(action)` runs the action;
 * if the server answers "confirm your password" (428) it asks for the password once, confirms it with the
 * server and runs the action again. The password is held only in this dialog's state and cleared at once.
 */
export function ReauthProvider({ children }: { children: ReactNode }) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const [open, setOpen] = useState(false);
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const waiter = useRef<{ resolve: () => void; reject: (e: unknown) => void } | null>(null);

  const askPassword = useCallback(
    () =>
      new Promise<void>((resolve, reject) => {
        waiter.current = { resolve, reject };
        setPassword("");
        setError("");
        setOpen(true);
      }),
    [],
  );

  const run: Runner = useCallback(
    async (action) => {
      try {
        return await action();
      } catch (cause) {
        if (cause instanceof ApiError && cause.status === 428) {
          await askPassword();
          return action();
        }
        throw cause;
      }
    },
    [askPassword],
  );

  async function confirm() {
    setBusy(true);
    setError("");
    try {
      await integrationsApi.reauth(password);
      setPassword("");
      setOpen(false);
      waiter.current?.resolve();
    } catch (cause) {
      setError(
        cause instanceof ApiError && cause.status === 429 ? a.reauth.tooMany : a.reauth.wrong,
      );
    } finally {
      setBusy(false);
    }
  }

  function cancel() {
    setPassword("");
    setOpen(false);
    waiter.current?.reject(new ApiError(a.buttons.cancel, 0, "cancelled"));
  }

  return (
    <Ctx.Provider value={run}>
      {children}
      <Dialog open={open} onOpenChange={(o) => (!o ? cancel() : undefined)}>
        <DialogContent data-testid="reauth-dialog">
          <DialogHeader>
            <DialogTitle>{a.reauth.title}</DialogTitle>
            <DialogDescription>{a.reauth.body}</DialogDescription>
          </DialogHeader>
          <form
            onSubmit={(e) => {
              e.preventDefault();
              void confirm();
            }}
            className="space-y-2"
          >
            <Label htmlFor="reauth-password">{a.reauth.password}</Label>
            <Input
              id="reauth-password"
              type="password"
              autoComplete="current-password"
              autoFocus
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              data-testid="reauth-password"
            />
            {error ? (
              <p role="alert" className="text-xs text-destructive" data-testid="reauth-error">
                {error}
              </p>
            ) : null}
            <DialogFooter className="pt-2">
              <Button type="button" variant="outline" onClick={cancel}>
                {a.buttons.cancel}
              </Button>
              <Button
                type="submit"
                variant="brand"
                disabled={busy || password === ""}
                data-testid="reauth-confirm"
              >
                {a.buttons.confirm}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </Ctx.Provider>
  );
}

export function useWithReauth(): Runner {
  const runner = useContext(Ctx);
  if (!runner) throw new Error("useWithReauth must be used inside ReauthProvider");
  return runner;
}
