import { apiRequest } from "@/lib/api";
import type { Lang } from "@/lib/i18n";
import type { AppRole } from "@/components/app/AppShell";

export const CHATBOT_ROLES: AppRole[] = ["student", "mentor", "admin"];

/** A translations map: at least `en`, optionally `ar` and `he`. */
export type Translations = Partial<Record<Lang, string>>;

/* ------------------------------ Assistant tree ----------------------------- */

export type ChatbotOption = {
  id: string;
  label: string;
  hint?: string;
  icon?: string;
  to?: string;
  children: ChatbotOption[];
};

export type ChatbotTree = {
  role: AppRole;
  locale: Lang;
  greeting: { title?: string; body?: string };
  options: ChatbotOption[];
};

type RawOption = {
  id: string | number;
  label: string | null;
  hint?: string | null;
  icon?: string | null;
  to?: string | null;
  children?: RawOption[];
};

const toOption = (o: RawOption): ChatbotOption => ({
  id: String(o.id),
  label: o.label ?? "",
  hint: o.hint ?? undefined,
  icon: o.icon ?? undefined,
  to: o.to ?? undefined,
  children: (o.children ?? []).map(toOption),
});

/** The tree for the signed-in user, in their language. */
export async function fetchChatbotTree(locale: Lang) {
  const raw = await apiRequest<{
    role: AppRole;
    locale: Lang;
    greeting: { title?: string | null; body?: string | null };
    options: RawOption[];
  }>(`/chatbot/options?locale=${encodeURIComponent(locale)}`);

  return {
    role: raw.role,
    locale: raw.locale,
    greeting: {
      title: raw.greeting?.title ?? undefined,
      body: raw.greeting?.body ?? undefined,
    },
    options: (raw.options ?? []).map(toOption),
  } satisfies ChatbotTree;
}

/* --------------------------------- Admin --------------------------------- */

export type AdminChatbotOption = {
  id: string;
  parentId: string | null;
  role: AppRole;
  label: Translations;
  hint: Translations;
  icon?: string;
  route?: string;
  sortOrder: number;
  isActive: boolean;
  children: AdminChatbotOption[];
};

export type AdminChatbotGreeting = { role: AppRole; title: Translations; body: Translations };

export type AdminChatbotData = {
  options: AdminChatbotOption[];
  greetings: AdminChatbotGreeting[];
  locales: Lang[];
};

type RawAdminOption = {
  id: string | number;
  parent_id?: string | number | null;
  role: AppRole;
  label?: Translations | null;
  hint?: Translations | null;
  icon?: string | null;
  route?: string | null;
  sort_order?: number;
  is_active?: boolean;
  children?: RawAdminOption[];
};

const toAdminOption = (o: RawAdminOption): AdminChatbotOption => ({
  id: String(o.id),
  parentId: o.parent_id != null ? String(o.parent_id) : null,
  role: o.role,
  label: o.label ?? {},
  hint: o.hint ?? {},
  icon: o.icon ?? undefined,
  route: o.route ?? undefined,
  sortOrder: o.sort_order ?? 0,
  isActive: o.is_active ?? true,
  children: (o.children ?? []).map(toAdminOption),
});

export async function fetchAdminChatbot(): Promise<AdminChatbotData> {
  const raw = await apiRequest<{
    options: RawAdminOption[];
    greetings: Array<{ role: AppRole; title?: Translations | null; body?: Translations | null }>;
    locales: Lang[];
  }>("/admin/chatbot/options");

  return {
    options: (raw.options ?? []).map(toAdminOption),
    greetings: (raw.greetings ?? []).map((g) => ({
      role: g.role,
      title: g.title ?? {},
      body: g.body ?? {},
    })),
    locales: raw.locales ?? ["en", "ar", "he"],
  };
}

export type ChatbotOptionInput = {
  role: AppRole;
  parentId?: string | null;
  label: Translations;
  hint?: Translations;
  icon?: string | null;
  route?: string | null;
  isActive?: boolean;
};

/** Blank strings are dropped so an untranslated field stays absent, not empty. */
const trimmed = (translations: Translations = {}) =>
  Object.fromEntries(
    Object.entries(translations)
      .map(([lang, text]) => [lang, (text ?? "").trim()])
      .filter(([, text]) => text !== ""),
  );

const optionBody = (input: ChatbotOptionInput) => ({
  role: input.role,
  parent_id: input.parentId ? Number(input.parentId) : null,
  label: trimmed(input.label),
  hint: trimmed(input.hint),
  icon: input.icon || null,
  route: input.route?.trim() || null,
  is_active: input.isActive ?? true,
});

export async function createChatbotOption(input: ChatbotOptionInput) {
  return toAdminOption(
    await apiRequest<RawAdminOption>("/admin/chatbot/options", {
      method: "POST",
      body: optionBody(input),
    }),
  );
}

export async function updateChatbotOption(id: string, input: ChatbotOptionInput) {
  return toAdminOption(
    await apiRequest<RawAdminOption>(`/admin/chatbot/options/${id}`, {
      method: "PUT",
      body: optionBody(input),
    }),
  );
}

export function deleteChatbotOption(id: string) {
  return apiRequest(`/admin/chatbot/options/${id}`, { method: "DELETE" });
}

/** Persists a new ordering for one set of siblings. */
export function reorderChatbotOptions(ids: string[]) {
  return apiRequest("/admin/chatbot/options/reorder", {
    method: "POST",
    body: { ids: ids.map(Number) },
  });
}

export function updateChatbotGreeting(role: AppRole, title: Translations, body: Translations) {
  return apiRequest(`/admin/chatbot/greetings/${role}`, {
    method: "PUT",
    body: { title: trimmed(title), body: trimmed(body) },
  });
}
