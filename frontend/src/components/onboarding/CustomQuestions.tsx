import { useQuery } from "@tanstack/react-query";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { apiRequest } from "@/lib/api";
import { useI18n } from "@/lib/i18n";

export type FormField = {
  key: string;
  type: string;
  core: boolean;
  labels: Record<string, string>;
  help?: Record<string, string> | null;
  options?: { value: string; labels: Record<string, string> }[] | null;
  required: boolean;
};
export type CustomAnswers = Record<string, string | string[] | boolean | number>;

const pick = (m: Record<string, string> | null | undefined, lang: string) =>
  m?.[lang] || m?.en || "";

/** Renders the administrator-defined (non-core) questions of an onboarding form in the visitor's language. */
export function CustomQuestions({
  audience,
  value,
  onChange,
}: {
  audience: "student" | "provider";
  value: CustomAnswers;
  onChange: (v: CustomAnswers) => void;
}) {
  const { lang } = useI18n();
  const q = useQuery({
    queryKey: ["onboarding-fields", audience],
    queryFn: () =>
      apiRequest<FormField[]>(`/onboarding/fields?audience=${audience}`, { auth: false }),
  });
  const fields = (q.data ?? []).filter((f) => !f.core);
  if (fields.length === 0) return null;
  const set = (k: string, v: CustomAnswers[string]) => onChange({ ...value, [k]: v });

  return (
    <div className="space-y-4" data-testid={`custom-questions-${audience}`}>
      {fields.map((f) => {
        const id = `cq-${f.key}`;
        const label = pick(f.labels, lang) + (f.required ? " *" : "");
        const opts = f.options ?? [];
        return (
          <div key={f.key} className="space-y-2">
            {f.type !== "checkbox" && <Label htmlFor={id}>{label}</Label>}
            {f.type === "textarea" ? (
              <textarea
                id={id}
                className="w-full rounded-md border bg-background p-2 text-sm"
                rows={3}
                value={String(value[f.key] ?? "")}
                onChange={(e) => set(f.key, e.target.value)}
              />
            ) : f.type === "select" ? (
              <select
                id={id}
                className="h-11 w-full rounded-md border bg-background px-3 text-sm"
                value={String(value[f.key] ?? "")}
                onChange={(e) => set(f.key, e.target.value)}
              >
                <option value="" />
                {opts.map((o) => (
                  <option key={o.value} value={o.value}>
                    {pick(o.labels, lang)}
                  </option>
                ))}
              </select>
            ) : f.type === "radio" ? (
              <div className="flex flex-wrap gap-4 text-sm" role="radiogroup" aria-label={label}>
                {opts.map((o) => (
                  <label key={o.value} className="flex items-center gap-2">
                    <input
                      type="radio"
                      name={id}
                      checked={value[f.key] === o.value}
                      onChange={() => set(f.key, o.value)}
                    />
                    {pick(o.labels, lang)}
                  </label>
                ))}
              </div>
            ) : f.type === "multiselect" ? (
              <div className="flex flex-wrap gap-4 text-sm">
                {opts.map((o) => {
                  const cur = Array.isArray(value[f.key]) ? (value[f.key] as string[]) : [];
                  return (
                    <label key={o.value} className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        checked={cur.includes(o.value)}
                        onChange={(e) =>
                          set(
                            f.key,
                            e.target.checked ? [...cur, o.value] : cur.filter((x) => x !== o.value),
                          )
                        }
                      />
                      {pick(o.labels, lang)}
                    </label>
                  );
                })}
              </div>
            ) : f.type === "checkbox" ? (
              <label className="flex items-center gap-2 text-sm">
                <input
                  id={id}
                  type="checkbox"
                  checked={value[f.key] === true}
                  onChange={(e) => set(f.key, e.target.checked)}
                />
                {label}
              </label>
            ) : (
              <Input
                id={id}
                className="h-11"
                type={f.type === "number" ? "number" : f.type === "date" ? "date" : "text"}
                value={String(value[f.key] ?? "")}
                onChange={(e) =>
                  set(
                    f.key,
                    f.type === "number" && e.target.value !== ""
                      ? Number(e.target.value)
                      : e.target.value,
                  )
                }
              />
            )}
            {pick(f.help, lang) && (
              <p className="text-xs text-muted-foreground">{pick(f.help, lang)}</p>
            )}
          </div>
        );
      })}
    </div>
  );
}

/** Enabled professions in the visitor's language (administrator-managed). */
export function useProfessions() {
  const { lang } = useI18n();
  const q = useQuery({
    queryKey: ["professions"],
    queryFn: () =>
      apiRequest<
        { key: string; name_en: string; name_ar: string | null; name_he: string | null }[]
      >("/professions", { auth: false }),
  });
  return (q.data ?? []).map((p) => ({
    key: p.key,
    name: (lang === "ar" ? p.name_ar : lang === "he" ? p.name_he : p.name_en) || p.name_en,
    en: p.name_en,
  }));
}
