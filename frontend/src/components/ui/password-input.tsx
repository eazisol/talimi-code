import * as React from "react";
import { Eye, EyeOff } from "lucide-react";

import { Input } from "@/components/ui/input";
import { useI18n } from "@/lib/i18n";
import { cn } from "@/lib/utils";

const LABELS = {
  en: { show: "Show password", hide: "Hide password" },
  ar: { show: "إظهار كلمة المرور", hide: "إخفاء كلمة المرور" },
  he: { show: "הצגת הסיסמה", hide: "הסתרת הסיסמה" },
} as const;

/** Password field with a show/hide toggle (client feedback PROVIDER-A-1). The value is never logged or stored by the toggle. */
export const PasswordInput = React.forwardRef<
  HTMLInputElement,
  Omit<React.ComponentProps<typeof Input>, "type">
>(({ className, ...props }, ref) => {
  const { lang } = useI18n();
  const [visible, setVisible] = React.useState(false);
  const text = LABELS[(lang as keyof typeof LABELS) in LABELS ? (lang as keyof typeof LABELS) : "en"];
  return (
    <div className="relative">
      <Input ref={ref} {...props} type={visible ? "text" : "password"} className={cn("pe-11", className)} />
      <button
        type="button"
        onClick={() => setVisible((v) => !v)}
        aria-label={visible ? text.hide : text.show}
        aria-pressed={visible}
        className="absolute inset-y-0 end-0 flex w-10 items-center justify-center text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      >
        {visible ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
      </button>
    </div>
  );
});
PasswordInput.displayName = "PasswordInput";
