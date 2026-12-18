import { useCallback, useEffect, useMemo, useState } from "react";
import { Link } from "@tanstack/react-router";
import {
  ArrowLeft,
  BookOpen,
  Brain,
  Check,
  ChevronLeft,
  ChevronRight,
  Layers,
  ListChecks,
  Pencil,
  Plus,
  Sparkles,
  Trash2,
} from "lucide-react";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Progress } from "@/components/ui/progress";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { ReviewSession } from "@/components/app/ReviewSession";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, toList } from "@/lib/api";
import {
  studentApi,
  type DeckDto,
  type FlashcardDto,
  type FolderDto,
  type QuizDto,
  type SummaryDto,
} from "@/lib/student-api";
import { fill, useAppT, tx } from "@/lib/i18n-app";

import type { GlossaryTermDto } from "@/lib/student-api";

function errorMessage(cause: unknown, fallback: string) {
  return cause instanceof ApiError ? tx(cause.message) : fallback;
}
function getCards(deck: DeckDto | null) {
  return deck?.cards ?? deck?.flashcards ?? [];
}

export function StudyLive({
  requestedDeck,
  initialTab,
}: {
  requestedDeck?: string;
  initialTab?: "flashcards" | "review" | "quiz" | "glossary";
}) {
  const { t } = useAppT();
  const [decks, setDecks] = useState<DeckDto[]>([]);
  const [quizzes, setQuizzes] = useState<QuizDto[]>([]);
  const [summaries, setSummaries] = useState<SummaryDto[]>([]);
  const [folders, setFolders] = useState<FolderDto[]>([]);
  const [activeDeck, setActiveDeck] = useState<DeckDto | null>(null);
  const [activeQuiz, setActiveQuiz] = useState<QuizDto | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const openDeck = useCallback(
    async (deck: DeckDto) => {
      try {
        setActiveDeck(await studentApi.deck(deck.id));
      } catch (cause) {
        toast.error(errorMessage(cause, t.studyTools.openDeckFailed));
      }
    },
    [t],
  );
  async function openQuiz(quiz: QuizDto) {
    try {
      setActiveQuiz(await studentApi.quiz(quiz.id));
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.openQuizFailed));
    }
  }

  useEffect(() => {
    let active = true;
    Promise.all([
      studentApi.decks(),
      studentApi.quizzes(),
      studentApi.summaries(),
      studentApi.folders(),
    ])
      .then(([deckData, quizData, summaryData, folderData]) => {
        if (!active) return;
        const nextDecks = toList(deckData);
        setDecks(nextDecks);
        setQuizzes(toList(quizData));
        setSummaries(toList(summaryData));
        setFolders(toList(folderData));
        const requested = requestedDeck
          ? nextDecks.find((item) => String(item.id) === requestedDeck)
          : undefined;
        if (requested) void openDeck(requested);
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, "load-error"));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [requestedDeck, openDeck]);

  return (
    <AppShell
      title={t.studyTools.title}
      activeLabel="Study Tools"
      action={
        <Button asChild variant="soft" size="sm">
          <Link to="/summaries">{t.studyTools.fromSummary}</Link>
        </Button>
      }
    >
      <div className="mb-6">
        <h1 className="font-display text-2xl font-bold">{t.studyTools.heading}</h1>
        <p className="mt-1 text-muted-foreground">{t.studyTools.headingBody}</p>
      </div>
      {loading && (
        <div className="grid min-h-48 place-items-center text-sm text-muted-foreground">
          {t.studyTools.loading}
        </div>
      )}
      {error && (
        <Card className="border-destructive/30 p-5 text-sm text-destructive" role="alert">
          {error === "load-error" ? t.studyTools.loadFailed : error}
        </Card>
      )}
      {!loading && !error && (
        <Tabs defaultValue={initialTab ?? "flashcards"}>
          <TabsList className="grid w-full max-w-xl grid-cols-4">
            <TabsTrigger value="flashcards">
              <Layers className="h-4 w-4" /> {t.studyTools.tabFlashcards}
            </TabsTrigger>
            <TabsTrigger value="review">
              <Brain className="h-4 w-4" /> {t.studyTools.tabReview}
            </TabsTrigger>
            <TabsTrigger value="quiz">
              <ListChecks className="h-4 w-4" /> {t.studyTools.tabQuiz}
            </TabsTrigger>
            <TabsTrigger value="glossary">
              <BookOpen className="h-4 w-4" /> {t.studyTools.tabGlossary}
            </TabsTrigger>
          </TabsList>
          <TabsContent value="flashcards" className="mt-8">
            {activeDeck ? (
              <DeckStudy
                deck={activeDeck}
                onBack={() => setActiveDeck(null)}
                onChange={setActiveDeck}
              />
            ) : (
              <DeckList decks={decks} onOpen={openDeck} />
            )}
          </TabsContent>
          <TabsContent value="review" className="mt-8">
            <ReviewSession />
          </TabsContent>
          <TabsContent value="quiz" className="mt-8">
            {activeQuiz ? (
              <QuizRunner quiz={activeQuiz} onBack={() => setActiveQuiz(null)} />
            ) : (
              <QuizList
                quizzes={quizzes}
                summaries={summaries}
                folders={folders}
                onOpen={openQuiz}
                onCreated={(quiz) => setQuizzes((items) => [quiz, ...items])}
              />
            )}
          </TabsContent>
          <TabsContent value="glossary" className="mt-8">
            <GlossaryPanel summaries={summaries} />
          </TabsContent>
        </Tabs>
      )}
    </AppShell>
  );
}

export function DeckList({ decks, onOpen }: { decks: DeckDto[]; onOpen: (deck: DeckDto) => void }) {
  const { t } = useAppT();
  return (
    <div>
      <div className="mb-5">
        <h2 className="font-display text-lg font-bold">{t.studyTools.yourDecks}</h2>
        <p className="text-sm text-muted-foreground">
          {fill(t.studyTools.decksAvailable, { count: decks.length })}
        </p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {decks.map((deck) => (
          <Card key={deck.id} className="p-5">
            <Layers className="h-5 w-5 text-primary" />
            <h3 className="mt-3 font-semibold">{deck.name}</h3>
            <p className="mt-1 text-xs text-muted-foreground">
              {getCards(deck).length
                ? fill(t.studyTools.cardsCount, { count: getCards(deck).length })
                : t.studyTools.generatedCards}
            </p>
            <Button className="mt-4 w-full" variant="outline" onClick={() => onOpen(deck)}>
              {t.studyTools.openDeck}
            </Button>
          </Card>
        ))}
      </div>
      {decks.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.studyTools.noDecks}
        </Card>
      )}
    </div>
  );
}

export function DeckStudy({
  deck,
  onBack,
  onChange,
}: {
  deck: DeckDto;
  onBack: () => void;
  onChange: (deck: DeckDto) => void;
}) {
  const { t } = useAppT();
  const cards = getCards(deck);
  const [index, setIndex] = useState(0);
  const [flipped, setFlipped] = useState(false);
  const [editorOpen, setEditorOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | number | null>(null);
  const [front, setFront] = useState("");
  const [back, setBack] = useState("");
  const card = cards[index];
  function openAdd() {
    setEditingId(null);
    setFront("");
    setBack("");
    setEditorOpen(true);
  }
  function openEdit() {
    if (!card) return;
    setEditingId(card.id);
    setFront(card.front);
    setBack(card.back);
    setEditorOpen(true);
  }
  const [savingCard, setSavingCard] = useState(false);
  async function save() {
    if (!front.trim() || !back.trim() || savingCard) return;
    setSavingCard(true);
    try {
      if (editingId !== null) {
        const updated = await studentApi.updateCard(editingId, {
          front: front.trim(),
          back: back.trim(),
        });
        onChange({
          ...deck,
          cards: cards.map((item) => (String(item.id) === String(editingId) ? updated : item)),
        });
        toast.success(t.studyTools.cardUpdated);
      } else {
        const created = await studentApi.addCard(deck.id, {
          front: front.trim(),
          back: back.trim(),
        });
        onChange({ ...deck, cards: [...cards, created] });
        toast.success(t.studyTools.cardAdded);
      }
      setEditorOpen(false);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.cardSaveFailed));
    } finally {
      setSavingCard(false);
    }
  }
  async function remove() {
    if (!card || !window.confirm(t.studyTools.deleteCardConfirm)) return;
    try {
      await studentApi.deleteCard(card.id);
      const remaining = cards.filter((item) => String(item.id) !== String(card.id));
      onChange({ ...deck, cards: remaining });
      setIndex(Math.max(0, Math.min(index, remaining.length - 1)));
      setFlipped(false);
      toast.success(t.studyTools.cardDeleted);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.cardDeleteFailed));
    }
  }
  return (
    <div className="mx-auto max-w-xl">
      <div className="mb-4 flex items-center justify-between">
        <Button variant="ghost" onClick={onBack}>
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.studyTools.allDecks}
        </Button>
        <Button variant="brand" size="sm" onClick={openAdd}>
          <Plus className="h-4 w-4" /> {t.studyTools.addCard}
        </Button>
      </div>
      <h2 className="mb-4 font-display text-xl font-bold">{deck.name}</h2>
      {card ? (
        <>
          <button
            onClick={() => setFlipped((value) => !value)}
            className="grid min-h-72 w-full place-items-center rounded-lg border border-border bg-card p-8 text-center shadow-card"
          >
            <div>
              <Badge variant="secondary">
                {flipped ? t.studyTools.answer : t.studyTools.question}
              </Badge>
              <p className="mt-4 text-xl font-bold">{flipped ? card.back : card.front}</p>
              <p className="mt-4 text-xs text-muted-foreground">{t.studyTools.tapToFlip}</p>
            </div>
          </button>
          <div className="mt-5 flex items-center justify-center gap-3">
            <Button
              variant="outline"
              size="icon"
              onClick={() => {
                setIndex((index - 1 + cards.length) % cards.length);
                setFlipped(false);
              }}
            >
              <ChevronLeft className="rtl:rotate-180" />
            </Button>
            <span className="text-sm text-muted-foreground">
              {index + 1} / {cards.length}
            </span>
            <Button
              variant="outline"
              size="icon"
              onClick={() => {
                setIndex((index + 1) % cards.length);
                setFlipped(false);
              }}
            >
              <ChevronRight className="rtl:rotate-180" />
            </Button>
            <Button variant="ghost" size="icon" title={t.studyTools.editCard} onClick={openEdit}>
              <Pencil className="h-4 w-4" />
            </Button>
            <Button
              variant="ghost"
              size="icon"
              title={t.studyTools.deleteCard}
              onClick={() => void remove()}
            >
              <Trash2 className="h-4 w-4 text-destructive" />
            </Button>
          </div>
        </>
      ) : (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.studyTools.noCards}
        </Card>
      )}
      <Dialog open={editorOpen} onOpenChange={setEditorOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {editingId === null ? t.studyTools.addFlashcard : t.studyTools.editFlashcard}
            </DialogTitle>
            <DialogDescription>
              {editingId === null
                ? fill(t.studyTools.addCardDescription, { deck: deck.name })
                : t.studyTools.editCardDescription}
            </DialogDescription>
          </DialogHeader>
          <Input
            value={front}
            onChange={(event) => setFront(event.target.value)}
            placeholder={t.studyTools.questionPlaceholder}
          />
          <Textarea
            value={back}
            onChange={(event) => setBack(event.target.value)}
            placeholder={t.studyTools.answerPlaceholder}
          />
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditorOpen(false)}>
              {t.studyTools.cancel}
            </Button>
            <Button variant="brand" disabled={savingCard} onClick={() => void save()}>
              {t.studyTools.saveCard}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

export function QuizList({
  quizzes,
  summaries,
  folders,
  onOpen,
  onCreated,
}: {
  quizzes: QuizDto[];
  summaries: SummaryDto[];
  folders: FolderDto[];
  onOpen: (quiz: QuizDto) => void;
  onCreated: (quiz: QuizDto) => void;
}) {
  const { t } = useAppT();
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState<"summary" | "folder">("summary");
  const [source, setSource] = useState("");
  const choices = useMemo(
    () =>
      kind === "summary"
        ? summaries.map((item) => ({ id: String(item.id), label: item.title }))
        : folders.map((item) => ({ id: String(item.id), label: item.name })),
    [kind, summaries, folders],
  );
  const [creating, setCreating] = useState(false);
  async function create() {
    if (!source || creating) return;
    setCreating(true);
    try {
      const quiz = await studentApi.createQuiz(
        kind === "summary" ? { summary_id: source } : { folder_id: source },
      );
      onCreated(quiz);
      setOpen(false);
      setSource("");
      toast.success(t.studyTools.quizCreated);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.quizCreateFailed));
    } finally {
      setCreating(false);
    }
  }
  return (
    <div>
      <div className="mb-5 flex items-center justify-between">
        <div>
          <h2 className="font-display text-lg font-bold">{t.studyTools.yourQuizzes}</h2>
          <p className="text-sm text-muted-foreground">
            {fill(t.studyTools.quizzesAvailable, { count: quizzes.length })}
          </p>
        </div>
        <Button variant="brand" size="sm" onClick={() => setOpen(true)}>
          <Plus className="h-4 w-4" /> {t.studyTools.createQuiz}
        </Button>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        {quizzes.map((quiz) => (
          <Card key={quiz.id} className="flex items-center gap-4 p-5">
            <ListChecks className="h-6 w-6 text-primary" />
            <div className="min-w-0 flex-1">
              <h3 className="truncate font-semibold">{quiz.title}</h3>
              <p className="text-xs text-muted-foreground">
                {fill(t.studyTools.questionsCount, {
                  count: quiz.questions?.length ?? quiz.questions_count ?? 0,
                })}
              </p>
            </div>
            <Button variant="outline" size="sm" onClick={() => onOpen(quiz)}>
              {t.studyTools.start}
            </Button>
          </Card>
        ))}
      </div>
      {quizzes.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.studyTools.noQuizzes}
        </Card>
      )}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t.studyTools.createQuiz}</DialogTitle>
            <DialogDescription>{t.studyTools.createQuizDescription}</DialogDescription>
          </DialogHeader>
          <Select
            value={kind}
            onValueChange={(value) => {
              setKind(value as "summary" | "folder");
              setSource("");
            }}
          >
            <SelectTrigger>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="summary">{t.studyTools.fromSummaryOption}</SelectItem>
              <SelectItem value="folder">{t.studyTools.fromFolderOption}</SelectItem>
            </SelectContent>
          </Select>
          <Select value={source} onValueChange={setSource}>
            <SelectTrigger>
              <SelectValue placeholder={t.studyTools.chooseSource} />
            </SelectTrigger>
            <SelectContent>
              {choices.map((item) => (
                <SelectItem key={item.id} value={item.id}>
                  {item.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>
              {t.studyTools.cancel}
            </Button>
            <Button variant="brand" disabled={!source || creating} onClick={() => void create()}>
              {t.studyTools.generate}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

export function QuizRunner({ quiz, onBack }: { quiz: QuizDto; onBack: () => void }) {
  const { t } = useAppT();
  const questions = quiz.questions ?? [];
  const [index, setIndex] = useState(0);
  const [picked, setPicked] = useState<number | null>(null);
  const [answers, setAnswers] = useState<number[]>([]);
  const [done, setDone] = useState(false);
  const question = questions[index];
  async function next() {
    if (picked === null) return;
    const nextAnswers = [...answers, picked];
    if (index + 1 < questions.length) {
      setAnswers(nextAnswers);
      setIndex(index + 1);
      setPicked(null);
      return;
    }
    try {
      await studentApi.submitQuiz(quiz.id, nextAnswers);
      setAnswers(nextAnswers);
      setDone(true);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.submitFailed));
    }
  }
  if (!question)
    return (
      <Card className="p-8 text-center">
        <p className="text-muted-foreground">{t.studyTools.noQuestions}</p>
        <Button className="mt-4" variant="outline" onClick={onBack}>
          {t.studyTools.back}
        </Button>
      </Card>
    );
  if (done) {
    const score = answers.filter((answer, i) => answer === questions[i]?.correct_index).length;
    return (
      <Card className="mx-auto max-w-md p-8 text-center">
        <Sparkles className="mx-auto h-8 w-8 text-primary" />
        <h2 className="mt-4 text-2xl font-bold">
          {score} / {questions.length}
        </h2>
        <Button className="mt-5" onClick={onBack}>
          {t.studyTools.allQuizzes}
        </Button>
      </Card>
    );
  }
  return (
    <div className="mx-auto max-w-xl">
      <Button variant="ghost" onClick={onBack}>
        <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.studyTools.allQuizzes}
      </Button>
      <p className="mt-4 text-sm text-muted-foreground">
        {fill(t.studyTools.questionOf, { index: index + 1, total: questions.length })}
      </p>
      <Progress className="my-3" value={(index / questions.length) * 100} />
      <Card className="p-6">
        <h2 className="text-lg font-bold">{question.question}</h2>
        <div className="mt-5 space-y-2">
          {question.options.map((option, optionIndex) => (
            <button
              key={optionIndex}
              onClick={() => setPicked(optionIndex)}
              className={`flex w-full items-center justify-between rounded-lg border p-3 text-start text-sm ${picked === optionIndex ? "border-primary bg-secondary" : "border-border"}`}
            >
              {option}
              {picked === optionIndex && <Check className="h-4 w-4 text-primary" />}
            </button>
          ))}
        </div>
        <Button
          className="mt-5 w-full"
          variant="brand"
          disabled={picked === null}
          onClick={() => void next()}
        >
          {index + 1 === questions.length ? t.studyTools.submitQuiz : t.studyTools.nextQuestion}
        </Button>
      </Card>
    </div>
  );
}
export function GlossaryPanel({ summaries }: { summaries: SummaryDto[] }) {
  const { t } = useAppT();
  const [terms, setTerms] = useState<GlossaryTermDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [generating, setGenerating] = useState(false);
  const [sourceId, setSourceId] = useState<string>("");
  const [editorOpen, setEditorOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | number | null>(null);
  const [term, setTerm] = useState("");
  const [definition, setDefinition] = useState("");

  useEffect(() => {
    let active = true;
    setLoading(true);
    studentApi
      .glossary()
      .then((payload) => {
        if (active) setTerms(toList(payload));
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, "load-error"));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const visible = useMemo(() => {
    const needle = search.trim().toLowerCase();
    if (!needle) return terms;
    return terms.filter(
      (item) =>
        item.term.toLowerCase().includes(needle) || item.definition.toLowerCase().includes(needle),
    );
  }, [terms, search]);

  function openAdd() {
    setEditingId(null);
    setTerm("");
    setDefinition("");
    setEditorOpen(true);
  }
  function openEdit(item: GlossaryTermDto) {
    setEditingId(item.id);
    setTerm(item.term);
    setDefinition(item.definition);
    setEditorOpen(true);
  }

  async function save() {
    if (!term.trim() || !definition.trim()) return;
    try {
      if (editingId !== null) {
        const updated = await studentApi.updateGlossaryTerm(editingId, {
          term: term.trim(),
          definition: definition.trim(),
        });
        setTerms((items) =>
          items.map((item) => (String(item.id) === String(editingId) ? updated : item)),
        );
        toast.success(t.studyTools.termUpdated);
      } else {
        const created = await studentApi.addGlossaryTerm({
          term: term.trim(),
          definition: definition.trim(),
          ...(sourceId ? { summary_id: sourceId } : {}),
        });
        setTerms((items) => [created, ...items]);
        toast.success(t.studyTools.termAdded);
      }
      setEditorOpen(false);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.termSaveFailed));
    }
  }

  async function remove(item: GlossaryTermDto) {
    if (!window.confirm(fill(t.studyTools.deleteTermConfirm, { term: item.term }))) return;
    try {
      await studentApi.deleteGlossaryTerm(item.id);
      setTerms((items) => items.filter((entry) => String(entry.id) !== String(item.id)));
      toast.success(t.studyTools.termDeleted);
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.termDeleteFailed));
    }
  }

  async function generate() {
    if (!sourceId) {
      toast.error(t.studyTools.pickSummary);
      return;
    }
    setGenerating(true);
    try {
      const created = await studentApi.generateGlossary(sourceId);
      setTerms((items) => [...created, ...items]);
      toast.success(
        created.length
          ? fill(t.studyTools.termsAdded, { count: created.length })
          : t.studyTools.noNewTerms,
      );
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.glossaryFailed));
    } finally {
      setGenerating(false);
    }
  }

  return (
    <div>
      <div className="mb-5 flex flex-wrap items-end gap-3">
        <div className="min-w-48 flex-1">
          <h2 className="font-display text-lg font-bold">{t.studyTools.glossary}</h2>
          <p className="text-sm text-muted-foreground">
            {fill(t.studyTools.termsSaved, { count: terms.length })}
          </p>
        </div>
        <Input
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder={t.studyTools.searchTerms}
          className="w-full sm:w-56"
        />
        <Select value={sourceId} onValueChange={setSourceId}>
          <SelectTrigger className="w-full sm:w-56">
            <SelectValue placeholder={t.studyTools.fromSummaryOption} />
          </SelectTrigger>
          <SelectContent>
            {summaries.map((summary) => (
              <SelectItem key={summary.id} value={String(summary.id)}>
                {summary.title}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <Button variant="brand" disabled={generating} onClick={() => void generate()}>
          <Sparkles className="h-4 w-4" />{" "}
          {generating ? t.studyTools.generating : t.studyTools.generate}
        </Button>
        <Button variant="outline" onClick={openAdd}>
          <Plus className="h-4 w-4" /> {t.studyTools.addTerm}
        </Button>
      </div>

      {loading && (
        <div className="grid min-h-32 place-items-center text-sm text-muted-foreground">
          {t.studyTools.loadingGlossary}
        </div>
      )}
      {error && (
        <Card className="border-destructive/30 p-5 text-sm text-destructive" role="alert">
          {error === "load-error" ? t.studyTools.glossaryLoadFailed : error}
        </Card>
      )}

      {!loading && !error && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {visible.map((item) => (
            <Card key={item.id} className="p-5">
              <div className="flex items-start justify-between gap-2">
                <h3 className="font-bold text-primary">{item.term}</h3>
                {item.source === "ai" && <Badge variant="secondary">AI</Badge>}
              </div>
              <p className="mt-1 text-sm text-muted-foreground">{item.definition}</p>
              {item.summary_title && (
                <p className="mt-2 text-xs text-muted-foreground">
                  {fill(t.studyTools.fromLabel, { title: item.summary_title })}
                </p>
              )}
              <div className="mt-3 flex gap-1">
                <Button
                  variant="ghost"
                  size="icon"
                  title={t.studyTools.editTerm}
                  onClick={() => openEdit(item)}
                >
                  <Pencil className="h-4 w-4" />
                </Button>
                <Button
                  variant="ghost"
                  size="icon"
                  title={t.studyTools.deleteTerm}
                  onClick={() => void remove(item)}
                >
                  <Trash2 className="h-4 w-4 text-destructive" />
                </Button>
              </div>
            </Card>
          ))}
        </div>
      )}

      {!loading && !error && visible.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.studyTools.noTerms}
        </Card>
      )}

      <Dialog open={editorOpen} onOpenChange={setEditorOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {editingId === null ? t.studyTools.addTerm : t.studyTools.editTerm}
            </DialogTitle>
            <DialogDescription>{t.studyTools.termDescription}</DialogDescription>
          </DialogHeader>
          <Input
            value={term}
            onChange={(event) => setTerm(event.target.value)}
            placeholder={t.studyTools.termPlaceholder}
          />
          <Textarea
            value={definition}
            onChange={(event) => setDefinition(event.target.value)}
            placeholder={t.studyTools.definitionPlaceholder}
            className="min-h-24"
          />
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditorOpen(false)}>
              {t.studyTools.cancel}
            </Button>
            <Button variant="brand" onClick={() => void save()}>
              {t.studyTools.saveTerm}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
