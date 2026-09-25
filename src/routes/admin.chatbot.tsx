import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { ChevronDown, ChevronUp, CornerDownRight, Plus, Bot } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { chatbotIcon, CHATBOT_ICON_NAMES } from "@/lib/chatbot-icons";
import {
  createChatbotOption,
  deleteChatbotOption,
  fetchAdminChatbot,
  reorderChatbotOptions,
  updateChatbotGreeting,
  updateChatbotOption,
  type AdminChatbotOption,
  type Translations,
} from "@/lib/chatbot-api";
import { errorMessage } from "@/lib/api";
import { LANGUAGES, type Lang } from "@/lib/i18n";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";
import type { AppRole } from "@/components/app/AppShell";

export const Route = createFileRoute("/admin/chatbot")({
  head: () => ({
    meta: [
      { title: "Assistant bot — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage the Talimi Assistant option tree and greetings in English, Arabic and Hebrew.",
      },
    ],
  }),
  component: ChatbotAdmin,
});

const roleTabs = (t: AppDict): { value: AppRole; label: string }[] => [
  { value: "student", label: t.adminChatbot.students },
  { value: "mentor", label: t.adminChatbot.mentors },
  { value: "admin", label: t.adminChatbot.admins },
];

const dirOf = (lang: Lang) => LANGUAGES.find((l) => l.code === lang)?.dir ?? "ltr";

type Draft = {
  id?: string;
  parentId: string | null;
  role: AppRole;
  label: Translations;
  hint: Translations;
  icon: string;
  route: string;
  isActive: boolean;
};

const emptyDraft = (role: AppRole, parentId: string | null): Draft => ({
  parentId,
  role,
  label: {},
  hint: {},
  icon: "Bot",
  route: "",
  isActive: true,
});

const draftFrom = (option: AdminChatbotOption): Draft => ({
  id: option.id,
  parentId: option.parentId,
  role: option.role,
  label: { ...option.label },
  hint: { ...option.hint },
  icon: option.icon ?? "Bot",
  route: option.route ?? "",
  isActive: option.isActive,
});

function ChatbotAdmin() {
  const { t } = useAppT();
  const ROLE_TABS = roleTabs(t);
  const qc = useQueryClient();
  const queryKey = ["admin", "chatbot"];
  const { data, isLoading, error } = useQuery({ queryKey, queryFn: fetchAdminChatbot });

  const [role, setRole] = useState<AppRole>("student");
  const [draft, setDraft] = useState<Draft | null>(null);

  const invalidate = () => {
    qc.invalidateQueries({ queryKey });
    qc.invalidateQueries({ queryKey: ["chatbot", "tree"] }); // the live bot
  };

  // Each tab renders from its own role rather than the active-tab state, so the
  // two can never drift apart.
  const rootsFor = (forRole: AppRole) => (data?.options ?? []).filter((o) => o.role === forRole);
  const greetingFor = (forRole: AppRole) =>
    data?.greetings.find((g) => g.role === forRole) ?? { role: forRole, title: {}, body: {} };

  const save = useMutation({
    mutationFn: (values: Draft) => {
      const input = {
        role: values.role,
        parentId: values.parentId,
        label: values.label,
        hint: values.hint,
        icon: values.icon,
        route: values.route,
        isActive: values.isActive,
      };
      return values.id ? updateChatbotOption(values.id, input) : createChatbotOption(input);
    },
    onSuccess: () => {
      toast.success(t.adminChatbot.optionSaved);
      setDraft(null);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminChatbot.optionSaveError)),
  });

  const remove = useMutation({
    mutationFn: (id: string) => deleteChatbotOption(id),
    onSuccess: () => {
      toast.success(t.adminChatbot.optionDeleted);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminChatbot.optionDeleteError)),
  });

  const reorder = useMutation({
    mutationFn: (ids: string[]) => reorderChatbotOptions(ids),
    onSuccess: invalidate,
    onError: (e) => toast.error(errorMessage(e, t.adminChatbot.reorderError)),
  });

  /** Swap an option with the sibling above or below it, then persist the order. */
  const move = (siblings: AdminChatbotOption[], index: number, delta: number) => {
    const target = index + delta;
    if (target < 0 || target >= siblings.length) return;
    const ids = siblings.map((s) => s.id);
    [ids[index], ids[target]] = [ids[target], ids[index]];
    reorder.mutate(ids);
  };

  const submit = () => {
    if (!draft) return;
    if (!(draft.label.en ?? "").trim()) {
      toast.error(t.adminChatbot.englishLabelRequired);
      return;
    }
    save.mutate(draft);
  };

  return (
    <AppShell title={t.adminChatbot.pageTitle} role="admin" activeLabel="Assistant bot">
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-muted-foreground">
          {isLoading ? t.adminChatbot.loading : t.adminChatbot.intro}
        </p>
        <Button variant="hero" className="gap-2" onClick={() => setDraft(emptyDraft(role, null))}>
          <Plus className="h-4 w-4" /> {t.adminChatbot.addOption}
        </Button>
      </div>

      {error ? (
        <Card className="p-6 text-sm text-muted-foreground">
          {errorMessage(error, t.adminChatbot.loadError)}
        </Card>
      ) : (
        <Tabs value={role} onValueChange={(v) => setRole(v as AppRole)}>
          <TabsList>
            {ROLE_TABS.map((tab) => (
              <TabsTrigger key={tab.value} value={tab.value}>
                {tab.label}
              </TabsTrigger>
            ))}
          </TabsList>

          {ROLE_TABS.map((tab) => {
            const roots = rootsFor(tab.value);
            const greeting = greetingFor(tab.value);

            return (
              <TabsContent key={tab.value} value={tab.value} className="mt-5 space-y-5">
                <GreetingCard
                  key={tab.value}
                  role={tab.value}
                  title={greeting.title}
                  body={greeting.body}
                  onSaved={invalidate}
                />

                {roots.length === 0 && !isLoading ? (
                  <Card className="p-6 text-sm text-muted-foreground">
                    {t.adminChatbot.noOptions}
                  </Card>
                ) : (
                  <div className="space-y-3">
                    {roots.map((option, index) => (
                      <OptionCard
                        key={option.id}
                        option={option}
                        index={index}
                        siblings={roots}
                        onMove={move}
                        onEdit={(o) => setDraft(draftFrom(o))}
                        onAddChild={(o) => setDraft(emptyDraft(o.role, o.id))}
                        onDelete={(id) => remove.mutate(id)}
                      />
                    ))}
                  </div>
                )}
              </TabsContent>
            );
          })}
        </Tabs>
      )}

      <Dialog open={!!draft} onOpenChange={(o) => !o && setDraft(null)}>
        <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>
              {draft?.id ? t.adminChatbot.editOption : t.adminChatbot.addOption}
            </DialogTitle>
            <DialogDescription>
              {draft?.parentId ? t.adminChatbot.childBody : t.adminChatbot.rootBody}
            </DialogDescription>
          </DialogHeader>

          {draft && (
            <div className="space-y-4">
              <Tabs defaultValue="en">
                <TabsList className="w-full">
                  {LANGUAGES.map((lang) => (
                    <TabsTrigger key={lang.code} value={lang.code} className="flex-1">
                      {lang.native}
                    </TabsTrigger>
                  ))}
                </TabsList>
                {LANGUAGES.map((lang) => (
                  <TabsContent key={lang.code} value={lang.code} className="mt-4 space-y-3">
                    <div className="space-y-2">
                      <Label htmlFor={`label-${lang.code}`}>
                        {t.adminChatbot.label}{" "}
                        {lang.code === "en" && <span className="text-destructive">*</span>}
                      </Label>
                      <Input
                        id={`label-${lang.code}`}
                        dir={dirOf(lang.code)}
                        value={draft.label[lang.code] ?? ""}
                        onChange={(e) =>
                          setDraft({
                            ...draft,
                            label: { ...draft.label, [lang.code]: e.target.value },
                          })
                        }
                        placeholder={t.adminChatbot.labelPlaceholder}
                      />
                    </div>
                    <div className="space-y-2">
                      <Label htmlFor={`hint-${lang.code}`}>{t.adminChatbot.hint}</Label>
                      <Input
                        id={`hint-${lang.code}`}
                        dir={dirOf(lang.code)}
                        value={draft.hint[lang.code] ?? ""}
                        onChange={(e) =>
                          setDraft({
                            ...draft,
                            hint: { ...draft.hint, [lang.code]: e.target.value },
                          })
                        }
                        placeholder={t.adminChatbot.hintPlaceholder}
                      />
                    </div>
                  </TabsContent>
                ))}
              </Tabs>

              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label>{t.adminChatbot.icon}</Label>
                  <Select value={draft.icon} onValueChange={(icon) => setDraft({ ...draft, icon })}>
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent className="max-h-64">
                      {CHATBOT_ICON_NAMES.map((name) => {
                        const Icon = chatbotIcon(name);
                        return (
                          <SelectItem key={name} value={name}>
                            <span className="flex items-center gap-2">
                              <Icon className="h-4 w-4" /> {name}
                            </span>
                          </SelectItem>
                        );
                      })}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="option-route">{t.adminChatbot.route}</Label>
                  <Input
                    id="option-route"
                    value={draft.route}
                    onChange={(e) => setDraft({ ...draft, route: e.target.value })}
                    placeholder="/summaries"
                  />
                  <p className="text-xs text-muted-foreground">{t.adminChatbot.routeHelp}</p>
                </div>
              </div>

              <div className="flex items-center justify-between rounded-xl border border-border p-3">
                <div>
                  <p className="text-sm font-medium">{t.adminChatbot.visible}</p>
                  <p className="text-xs text-muted-foreground">{t.adminChatbot.visibleHelp}</p>
                </div>
                <Switch
                  checked={draft.isActive}
                  onCheckedChange={(isActive) => setDraft({ ...draft, isActive })}
                />
              </div>
            </div>
          )}

          <DialogFooter>
            <Button variant="outline" onClick={() => setDraft(null)}>
              {t.adminChatbot.cancel}
            </Button>
            <Button variant="hero" onClick={submit} disabled={save.isPending}>
              {save.isPending ? t.adminChatbot.saving : t.adminChatbot.saveOption}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}

/* ------------------------------ Greeting card ----------------------------- */

function GreetingCard({
  role,
  title,
  body,
  onSaved,
}: {
  role: AppRole;
  title: Translations;
  body: Translations;
  onSaved: () => void;
}) {
  const { t } = useAppT();
  const [draftTitle, setDraftTitle] = useState<Translations | null>(null);
  const [draftBody, setDraftBody] = useState<Translations | null>(null);

  // Fall back to the saved values until the admin edits a field.
  const currentTitle = draftTitle ?? title;
  const currentBody = draftBody ?? body;

  const save = useMutation({
    mutationFn: () => updateChatbotGreeting(role, currentTitle, currentBody),
    onSuccess: () => {
      toast.success(t.adminChatbot.greetingSaved);
      setDraftTitle(null);
      setDraftBody(null);
      onSaved();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminChatbot.greetingSaveError)),
  });

  return (
    <Card className="p-5">
      <div className="mb-4 flex items-center gap-3">
        <span className="grid h-9 w-9 place-items-center rounded-xl bg-primary/10 text-primary">
          <Bot className="h-4 w-4" />
        </span>
        <div>
          <p className="font-semibold">{t.adminChatbot.greeting}</p>
          <p className="text-xs text-muted-foreground">{t.adminChatbot.greetingHelp}</p>
        </div>
      </div>

      <Tabs defaultValue="en">
        <TabsList className="w-full">
          {LANGUAGES.map((lang) => (
            <TabsTrigger key={lang.code} value={lang.code} className="flex-1">
              {lang.native}
            </TabsTrigger>
          ))}
        </TabsList>
        {LANGUAGES.map((lang) => (
          <TabsContent key={lang.code} value={lang.code} className="mt-4 space-y-3">
            <div className="space-y-2">
              <Label htmlFor={`greet-title-${role}-${lang.code}`}>
                {t.adminChatbot.title}{" "}
                {lang.code === "en" && <span className="text-destructive">*</span>}
              </Label>
              <Input
                id={`greet-title-${role}-${lang.code}`}
                dir={dirOf(lang.code)}
                value={currentTitle[lang.code] ?? ""}
                onChange={(e) => setDraftTitle({ ...currentTitle, [lang.code]: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor={`greet-body-${role}-${lang.code}`}>{t.adminChatbot.body}</Label>
              <Input
                id={`greet-body-${role}-${lang.code}`}
                dir={dirOf(lang.code)}
                value={currentBody[lang.code] ?? ""}
                onChange={(e) => setDraftBody({ ...currentBody, [lang.code]: e.target.value })}
              />
            </div>
          </TabsContent>
        ))}
      </Tabs>

      <div className="mt-4 flex justify-end">
        <Button
          variant="hero"
          size="sm"
          onClick={() => {
            if (!(currentTitle.en ?? "").trim()) {
              toast.error(t.adminChatbot.englishTitleRequired);
              return;
            }
            save.mutate();
          }}
          disabled={save.isPending}
        >
          {save.isPending ? t.adminChatbot.saving : t.adminChatbot.saveGreeting}
        </Button>
      </div>
    </Card>
  );
}

/* ------------------------------- Option card ------------------------------ */

function OptionCard({
  option,
  index,
  siblings,
  depth = 0,
  onMove,
  onEdit,
  onAddChild,
  onDelete,
}: {
  option: AdminChatbotOption;
  index: number;
  siblings: AdminChatbotOption[];
  depth?: number;
  onMove: (siblings: AdminChatbotOption[], index: number, delta: number) => void;
  onEdit: (option: AdminChatbotOption) => void;
  onAddChild: (option: AdminChatbotOption) => void;
  onDelete: (id: string) => void;
}) {
  const { t } = useAppT();
  const Icon = chatbotIcon(option.icon);
  const missing = (["ar", "he"] as Lang[]).filter((lang) => !(option.label[lang] ?? "").trim());

  const row = (
    <div className="flex items-center gap-3">
      <div className="flex flex-col">
        <Button
          variant="ghost"
          size="icon"
          className="h-6 w-6"
          aria-label={t.adminChatbot.moveUp}
          disabled={index === 0}
          onClick={() => onMove(siblings, index, -1)}
        >
          <ChevronUp className="h-4 w-4" />
        </Button>
        <Button
          variant="ghost"
          size="icon"
          className="h-6 w-6"
          aria-label={t.adminChatbot.moveDown}
          disabled={index === siblings.length - 1}
          onClick={() => onMove(siblings, index, 1)}
        >
          <ChevronDown className="h-4 w-4" />
        </Button>
      </div>

      <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
        <Icon className="h-[18px] w-[18px]" />
      </span>

      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          <p className="truncate font-medium">{option.label.en || t.adminChatbot.untitled}</p>
          {!option.isActive && <Badge variant="secondary">{t.adminChatbot.hidden}</Badge>}
          {option.route ? (
            <Badge variant="outline" className="font-mono text-[11px]">
              {option.route}
            </Badge>
          ) : (
            <Badge variant="outline">{t.adminChatbot.menu}</Badge>
          )}
          {missing.length > 0 && (
            <Badge variant="secondary" className="text-[11px]">
              {fill(t.adminChatbot.missing, { langs: missing.join(", ") })}
            </Badge>
          )}
        </div>
        {option.hint.en && (
          <p className="truncate text-xs text-muted-foreground">{option.hint.en}</p>
        )}
      </div>

      <Button variant="ghost" size="sm" className="gap-1" onClick={() => onAddChild(option)}>
        <CornerDownRight className="h-4 w-4" /> {t.adminChatbot.subOption}
      </Button>
      <AdminActionsMenu onEdit={() => onEdit(option)} onDelete={() => onDelete(option.id)} />
    </div>
  );

  return depth === 0 ? (
    <Card className="p-4">
      {row}
      {option.children.length > 0 && (
        <div className="mt-3 space-y-2 border-l-2 border-border pl-4">
          {option.children.map((child, i) => (
            <OptionCard
              key={child.id}
              option={child}
              index={i}
              siblings={option.children}
              depth={depth + 1}
              onMove={onMove}
              onEdit={onEdit}
              onAddChild={onAddChild}
              onDelete={onDelete}
            />
          ))}
        </div>
      )}
    </Card>
  ) : (
    <div className="rounded-xl border border-border p-3">
      {row}
      {option.children.length > 0 && (
        <div className="mt-3 space-y-2 border-l-2 border-border pl-4">
          {option.children.map((child, i) => (
            <OptionCard
              key={child.id}
              option={child}
              index={i}
              siblings={option.children}
              depth={depth + 1}
              onMove={onMove}
              onEdit={onEdit}
              onAddChild={onAddChild}
              onDelete={onDelete}
            />
          ))}
        </div>
      )}
    </div>
  );
}
