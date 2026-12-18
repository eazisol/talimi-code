import { ApiError, apiRequest, toItem, toList, type Paginated } from "@/lib/api";

export type CourseDto = {
  id: string | number;
  name: string;
  color?: string;
  summaries_count?: number;
  lectures_count?: number;
};
export type FolderItemDto = {
  id: string | number;
  text: string;
  source?: string;
  summary_id?: string | number;
};
export type FolderDto = {
  id: string | number;
  name: string;
  color?: string;
  items?: FolderItemDto[];
  items_count?: number;
};
export type BookDto = {
  id: string | number;
  title: string;
  author?: string;
  /** A known code (en, he, ar, fr, es) or a language name typed via "Other"; null when unset. */
  language?: string | null;
  pages?: number;
  course_id?: string | number | null;
  course?: CourseDto | null;
  created_at?: string;
  summaries_count?: number;
};
export type SummaryDto = {
  id: string | number;
  lecture_id?: string | number | null;
  title: string;
  content_markdown?: string;
  content_html?: string;
  language?: string;
  created_at?: string;
  share_url?: string | null;
  deck_id?: string | number | null;
  course?: CourseDto | null;
  folders?: FolderDto[];
  book?: BookDto | null;
  lecture?: {
    id: string | number;
    lecture_no?: number;
    duration_seconds?: number;
    status: string;
    progress_hint?: string;
  };
};
export type LectureDto = {
  id: string | number;
  status: string;
  progress_hint?: string;
  failure_reason?: string;
  failure_code?: string;
  summary_id?: string | number;
  title?: string;
  lecture_no?: number;
  course_id?: string | number | null;
  duration_seconds?: number;
  created_at?: string;
  /** Whether "Continue" would actually restart this lecture. */
  can_retry?: boolean;
  retry_blocked_reason?: string | null;
  /** 0-100 completion, reported by the pipeline as it moves through stages. */
  progress?: number;
  progress_stage?: string | null;
  /** What is really happening, which `status` alone cannot say. */
  processing_state?: "running" | "waiting" | "stalled" | "failed" | "ready";
  started_at?: string | null;
  heartbeat_at?: string | null;
  /** CM-B5: 'audio' | 'pdf' | 'text' | 'manual' */
  source_type?: string;
};
export type WeeklyGoalDto = { completed_minutes: number; target_minutes: number };
export type DashboardDto = {
  greeting_name?: string;
  streak?: number;
  streak_longest?: number;
  last_active_date?: string | null;
  week_days?: { label: string; date?: string; done: boolean }[];
  weekly_goal?: WeeklyGoalDto | null;
  counts?: {
    summaries?: number;
    flashcards?: number;
    flashcards_due?: number;
    quizzes?: number;
    upcoming_sessions?: number;
  };
  recent_summaries?: SummaryDto[];
  courses?: CourseDto[];
  study_minutes?: number;
};
export type SearchResultsDto = {
  query: string;
  /** `snippet` is set when the words were found inside the summary rather than its title. */
  summaries: {
    id: string | number;
    title: string;
    course?: string | null;
    snippet?: string | null;
  }[];
  courses: { id: string | number; name: string; color?: string | null }[];
  folders: { id: string | number; name: string; color?: string | null; items_count?: number }[];
  highlights: {
    id: string | number;
    folder_id: string | number;
    folder?: string | null;
    text: string;
    source?: string | null;
  }[];
  books: { id: string | number; title: string; author?: string | null }[];
  decks: { id: string | number; name: string; cards_count?: number }[];
  flashcards: {
    id: string | number;
    deck_id: string | number;
    deck?: string | null;
    front: string;
  }[];
  quizzes: { id: string | number; title: string; summary_id?: string | number | null }[];
  glossary: {
    id: string | number;
    term: string;
    definition: string;
    summary_id?: string | number | null;
  }[];
  sessions: {
    id: string | number;
    topic?: string | null;
    status: string;
    scheduled_at?: string | null;
    with?: string | null;
  }[];
  threads: {
    id: string | number;
    title: string;
    category?: string | null;
    replies_count?: number;
  }[];
  providers: {
    id: string | number;
    slug: string;
    name?: string | null;
    profession?: string | null;
    field?: string | null;
  }[];
};
export type RewriteProposal = { original: string; proposed: string };
export type GraphProposal = {
  type: "bar" | "line" | "pie";
  title: string;
  labels: string[];
  data: number[];
};
/** Stored with a plain answer: which mode produced it (AI-6). */
export type AskMeta = { source: "material" | "general"; not_in_material: boolean };
/** Stored with a persisted title edit (AI-4). */
export type TitleEditMeta = { target: "title"; before: string; after: string; undone: boolean };
export type AiHistoryEntryDto = {
  id: number;
  question: string;
  selection: string | null;
  answer: string;
  action: "ask" | "rewrite" | "graph" | "edit";
  proposal: RewriteProposal | GraphProposal | AskMeta | TitleEditMeta | null;
  thread_id: number | null;
  created_at: string | null;
};
export type AssistantTurn = { role: "user" | "assistant"; text: string; at?: string | null };
export type AssistantConversationSummary = {
  id: number;
  title: string;
  locale?: string;
  message_count: number;
  updated_at: string | null;
};
export type AssistantConversationDto = {
  id: number;
  title: string;
  locale?: string;
  messages: AssistantTurn[];
  updated_at: string | null;
};
export type FlashcardDto = { id: string | number; front: string; back: string };
export type DeckDto = {
  id: string | number;
  name: string;
  lecture_id?: string | number | null;
  cards?: FlashcardDto[];
  flashcards?: FlashcardDto[];
};
export type QuizDto = {
  id: string | number;
  title: string;
  summary_id?: string | number | null;
  /** The list endpoint sends only the count; the full questions come with a single quiz. */
  questions_count?: number;
  attempts_count?: number;
  questions?: {
    id: string | number;
    question: string;
    options: string[];
    correct_index?: number;
    explanation?: string | null;
  }[];
};
export type GlossaryTermDto = {
  id: string | number;
  term: string;
  definition: string;
  source?: string;
  summary_id?: string | number | null;
  summary_title?: string | null;
};
export type PlanDto = {
  id: string | number;
  code: "free" | "student" | "provider";
  name: string;
  price_cents: number;
  interval?: string;
  features?: string[];
  prices?: Record<string, { month?: number; year?: number }> | null;
  trial_days?: number;
};
export type StudentAssignmentDto = {
  id: number;
  title: string;
  due_at: string | null;
  course_id: number | null;
  course_name?: string | null;
  status: string;
  notes: string | null;
  created_at?: string | null;
  updated_at?: string | null;
};
export type StudentGoalDto = {
  id: number;
  title: string;
  target: number;
  progress: number;
  period: string;
  created_at?: string | null;
  updated_at?: string | null;
};
export type StudentReminderDto = {
  id: number;
  title: string;
  description: string | null;
  remind_at: string | null;
  channel: string;
  related_type: "assignment" | "goal" | "exam" | "milestone" | null;
  related_id: number | null;
  sent_at: string | null;
  calendar_event_id: number | null;
  created_at?: string | null;
  updated_at?: string | null;
};
export type StudentExamDto = {
  id: number;
  title: string;
  description: string | null;
  exam_at: string | null;
  course_id: number | null;
  course_name: string | null;
  status: "upcoming" | "completed" | "cancelled";
  notes: string | null;
  created_at?: string | null;
  updated_at?: string | null;
};
export type StudentMilestoneDto = {
  id: number;
  title: string;
  achieved_at: string | null;
  source_type: "goal" | "assignment" | null;
  source_id: number | null;
  notes: string | null;
  auto_generated: boolean;
  created_at?: string | null;
};
export type StudentProgressDto = {
  upcoming_exams: {
    id: number;
    title: string;
    exam_at: string;
    course_id: number | null;
    days_until: number;
    prep_assignments_done: number;
    prep_assignments_total: number;
  }[];
  goal_summary: { total: number; completed: number; in_progress: number };
  goals: {
    id: number;
    title: string;
    progress: number;
    target: number;
    period: string;
    pct: number;
    completed: boolean;
  }[];
  recent_milestones: {
    id: number;
    title: string;
    achieved_at: string | null;
    auto_generated: boolean;
  }[];
};
export type AssistantPreferencesDto = {
  personal_context_enabled: boolean;
  reminders_enabled: boolean;
  wellbeing_suggestions_enabled: boolean;
  wellbeing_consented_at: string | null;
  wellbeing_platform_enabled: boolean;
  personal_context_platform_enabled: boolean;
  wellbeing_active: boolean;
};
export type AssistantSuggestionDto = {
  type: string;
  label?: string;
  href?: string;
  book_href?: string | null;
  filters?: Record<string, string>;
  note?: string;
};

export const studentApi = {
  dashboard: () => apiRequest<DashboardDto>("/dashboard"),
  setWeeklyGoal: (targetMinutes: number) =>
    apiRequest<{ weekly_goal: WeeklyGoalDto }>("/me/weekly-goal", {
      method: "PUT",
      body: { target_minutes: targetMinutes },
    }),
  search: (q: string, signal?: AbortSignal) =>
    apiRequest<SearchResultsDto>(`/search?q=${encodeURIComponent(q)}`, { signal }),
  /** Continues `conversation_id` when given; otherwise the server opens a new saved chat. */
  assistantChat: (body: {
    message: string;
    conversation_id?: number | null;
    locale?: string;
    page?: string;
  }) =>
    apiRequest<{
      answer: string;
      conversation_id: number;
      title: string;
      suggestions?: AssistantSuggestionDto[];
    }>("/assistant/chat", {
      method: "POST",
      body,
    }),
  assistantConversations: () =>
    apiRequest<AssistantConversationSummary[]>("/assistant/conversations"),
  assistantConversation: async (id: number) =>
    toItem<AssistantConversationDto>(
      await apiRequest<unknown>(`/assistant/conversations/${id}`),
      "conversation",
    ),
  deleteAssistantConversation: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/conversations/${id}`, { method: "DELETE" }),

  // Batch 9 / G5 planner
  assignments: async () =>
    toList<StudentAssignmentDto>((await apiRequest<unknown>("/assistant/assignments")) as never),
  createAssignment: async (body: {
    title: string;
    due_at?: string | null;
    course_id?: number | null;
    status?: string;
    notes?: string | null;
  }) =>
    toItem<StudentAssignmentDto>(
      await apiRequest<unknown>("/assistant/assignments", { method: "POST", body }),
      "assignment",
    ),
  updateAssignment: async (
    id: number,
    body: Partial<{
      title: string;
      due_at: string | null;
      course_id: number | null;
      status: string;
      notes: string | null;
    }>,
  ) =>
    toItem<StudentAssignmentDto>(
      await apiRequest<unknown>(`/assistant/assignments/${id}`, { method: "PUT", body }),
      "assignment",
    ),
  deleteAssignment: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/assignments/${id}`, { method: "DELETE" }),

  goals: async () =>
    toList<StudentGoalDto>((await apiRequest<unknown>("/assistant/goals")) as never),
  createGoal: async (body: {
    title: string;
    target?: number;
    progress?: number;
    period?: string;
  }) =>
    toItem<StudentGoalDto>(
      await apiRequest<unknown>("/assistant/goals", { method: "POST", body }),
      "goal",
    ),
  updateGoal: async (
    id: number,
    body: Partial<{ title: string; target: number; progress: number; period: string }>,
  ) =>
    toItem<StudentGoalDto>(
      await apiRequest<unknown>(`/assistant/goals/${id}`, { method: "PUT", body }),
      "goal",
    ),
  deleteGoal: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/goals/${id}`, { method: "DELETE" }),

  reminders: async (pendingOnly = false) =>
    toList<StudentReminderDto>(
      (await apiRequest<unknown>(
        `/assistant/reminders${pendingOnly ? "?pending_only=1" : ""}`,
      )) as never,
    ),
  createReminder: async (body: {
    title: string;
    description?: string | null;
    remind_at: string;
    related_type?: "assignment" | "goal" | "exam" | "milestone" | null;
    related_id?: number | null;
    add_to_calendar?: boolean;
  }) =>
    toItem<StudentReminderDto>(
      await apiRequest<unknown>("/assistant/reminders", { method: "POST", body }),
      "reminder",
    ),
  updateReminder: async (
    id: number,
    body: Partial<{
      title: string;
      description: string | null;
      remind_at: string;
      related_type: "assignment" | "goal" | "exam" | "milestone" | null;
      related_id: number | null;
      add_to_calendar: boolean;
    }>,
  ) =>
    toItem<StudentReminderDto>(
      await apiRequest<unknown>(`/assistant/reminders/${id}`, { method: "PUT", body }),
      "reminder",
    ),
  deleteReminder: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/reminders/${id}`, { method: "DELETE" }),

  exams: async (upcomingOnly = false) =>
    toList<StudentExamDto>(
      (await apiRequest<unknown>(
        `/assistant/exams${upcomingOnly ? "?upcoming_only=1" : ""}`,
      )) as never,
    ),
  createExam: async (body: {
    title: string;
    description?: string | null;
    exam_at: string;
    course_id?: number | null;
    status?: string;
    notes?: string | null;
  }) =>
    toItem<StudentExamDto>(
      await apiRequest<unknown>("/assistant/exams", { method: "POST", body }),
      "exam",
    ),
  updateExam: async (
    id: number,
    body: Partial<{
      title: string;
      description: string | null;
      exam_at: string;
      course_id: number | null;
      status: string;
      notes: string | null;
    }>,
  ) =>
    toItem<StudentExamDto>(
      await apiRequest<unknown>(`/assistant/exams/${id}`, { method: "PUT", body }),
      "exam",
    ),
  deleteExam: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/exams/${id}`, { method: "DELETE" }),

  milestones: async () =>
    toList<StudentMilestoneDto>((await apiRequest<unknown>("/assistant/milestones")) as never),
  createMilestone: async (body: {
    title: string;
    achieved_at?: string | null;
    notes?: string | null;
  }) =>
    toItem<StudentMilestoneDto>(
      await apiRequest<unknown>("/assistant/milestones", { method: "POST", body }),
      "milestone",
    ),
  deleteMilestone: (id: number) =>
    apiRequest<{ message: string }>(`/assistant/milestones/${id}`, { method: "DELETE" }),

  progress: async () =>
    (await apiRequest<StudentProgressDto>("/assistant/progress")) as StudentProgressDto,

  assistantPreferences: async () =>
    toItem<AssistantPreferencesDto>(
      await apiRequest<unknown>("/assistant/preferences"),
      "preferences",
    ),
  updateAssistantPreferences: async (body: {
    personal_context_enabled?: boolean;
    reminders_enabled?: boolean;
    wellbeing_suggestions_enabled?: boolean;
  }) =>
    toItem<AssistantPreferencesDto>(
      await apiRequest<unknown>("/assistant/preferences", { method: "PUT", body }),
      "preferences",
    ),
  wellbeingConsent: async (consented: boolean) =>
    toItem<AssistantPreferencesDto>(
      await apiRequest<unknown>("/assistant/preferences/wellbeing-consent", {
        method: "POST",
        body: { consented },
      }),
      "preferences",
    ),
  reportProblem: (body: FormData) =>
    apiRequest<{ message: string; report: { id: string | number; status: string } }>(
      "/support/reports",
      { method: "POST", body },
    ),
  courses: () => apiRequest<CourseDto[] | Paginated<CourseDto>>("/courses"),
  createCourse: async (name: string) =>
    toItem<CourseDto>(
      await apiRequest<unknown>("/courses", { method: "POST", body: { name } }),
      "course",
    ),
  updateCourse: async (id: string | number, body: { name?: string; color?: string }) =>
    toItem<CourseDto>(
      await apiRequest<unknown>(`/courses/${id}`, { method: "PUT", body }),
      "course",
    ),
  deleteCourse: (id: string | number) => apiRequest(`/courses/${id}`, { method: "DELETE" }),
  summaries: (query = "") => apiRequest<SummaryDto[] | Paginated<SummaryDto>>(`/summaries${query}`),
  summary: async (id: string | number) =>
    toItem<SummaryDto>(await apiRequest<unknown>(`/summaries/${id}`), "summary"),
  updateSummary: (
    id: string | number,
    body: { title?: string; content_markdown?: string; content_html?: string },
  ) => apiRequest<SummaryDto>(`/summaries/${id}`, { method: "PUT", body }),
  deleteSummary: (id: string | number) => apiRequest(`/summaries/${id}`, { method: "DELETE" }),
  moveSummary: (
    id: string | number,
    body: { course_id?: string | number; folder_id?: string | number },
  ) => apiRequest(`/summaries/${id}/move`, { method: "POST", body }),
  shareSummary: (id: string | number) =>
    apiRequest<{ share_url: string }>(`/summaries/${id}/share`, { method: "POST" }),
  folders: () => apiRequest<FolderDto[] | Paginated<FolderDto>>("/folders"),
  folder: async (id: string | number) =>
    toItem<FolderDto>(await apiRequest<unknown>(`/folders/${id}`), "folder"),
  folderItems: async (id: string | number) => {
    const payload = await apiRequest<unknown>(`/folders/${id}/items`);
    return toList<FolderItemDto>(payload as never);
  },
  createFolder: async (name: string) =>
    toItem<FolderDto>(
      await apiRequest<unknown>("/folders", { method: "POST", body: { name } }),
      "folder",
    ),
  updateFolder: (id: string | number, body: { name?: string; color?: string }) =>
    apiRequest<FolderDto>(`/folders/${id}`, { method: "PUT", body }),
  deleteFolder: (id: string | number) => apiRequest(`/folders/${id}`, { method: "DELETE" }),
  addFolderItem: async (
    id: string | number,
    body: { text: string; source?: string; summary_id?: string | number },
  ) => {
    try {
      return toItem<FolderItemDto>(
        await apiRequest<unknown>(`/folders/${id}/items`, { method: "POST", body }),
        "item",
        "folder_item",
      );
    } catch (cause) {
      // Backend may not expose /folders/{id}/items yet — fall back to the summary move endpoint.
      if (
        cause instanceof ApiError &&
        (cause.status === 404 || cause.status === 405) &&
        body.summary_id !== undefined
      ) {
        await apiRequest(`/summaries/${body.summary_id}/move`, {
          method: "POST",
          body: { folder_id: id },
        });
        return {
          id: `local-${Date.now()}`,
          text: body.text,
          source: body.source,
          summary_id: body.summary_id,
        } satisfies FolderItemDto;
      }
      throw cause;
    }
  },
  deleteFolderItem: (id: string | number) =>
    apiRequest(`/folder-items/${id}`, { method: "DELETE" }),
  books: () => apiRequest<BookDto[] | Paginated<BookDto>>("/books"),
  uploadBook: async (body: FormData) =>
    toItem<BookDto>(await apiRequest<unknown>("/books", { method: "POST", body }), "book"),
  /** Edits book metadata only; fields left out are kept. The file cannot be replaced. */
  updateBook: async (
    id: string | number,
    body: {
      title?: string;
      author?: string | null;
      language?: string | null;
      course_id?: string | number | null;
    },
  ) =>
    toItem<BookDto>(await apiRequest<unknown>(`/books/${id}`, { method: "PATCH", body }), "book"),
  deleteBook: (id: string | number) => apiRequest(`/books/${id}`, { method: "DELETE" }),
  downloadBook: (id: string | number) =>
    apiRequest<{ download_url: string }>(`/books/${id}/download`),
  bookSummaries: (id: string | number) => apiRequest<SummaryDto[]>(`/books/${id}/summaries`),
  uploadLecture: (body: FormData) =>
    apiRequest<{ lecture: LectureDto } | LectureDto>("/lectures", { method: "POST", body }),
  lecture: async (id: string | number) =>
    toItem<LectureDto>(await apiRequest<unknown>(`/lectures/${id}`), "lecture"),
  lectures: () => apiRequest<LectureDto[] | Paginated<LectureDto>>("/lectures"),
  /** Puts a lecture that never finished back in the processing queue. */
  retryLecture: (id: string | number) =>
    apiRequest<{ lecture: LectureDto; status: string }>(`/lectures/${id}/retry`, {
      method: "POST",
    }),
  /** Archives a recording: it leaves every list, but the server keeps the row and the audio. */
  deleteLecture: (id: string | number) =>
    apiRequest<{ message: string }>(`/lectures/${id}`, { method: "DELETE" }),
  decks: (lectureId?: string | number) =>
    apiRequest<DeckDto[] | Paginated<DeckDto>>(
      `/decks${lectureId ? `?lecture_id=${encodeURIComponent(String(lectureId))}` : ""}`,
    ),
  deck: async (id: string | number) =>
    toItem<DeckDto>(await apiRequest<unknown>(`/decks/${id}`), "deck"),
  addCard: async (deckId: string | number, body: { front: string; back: string }) =>
    toItem<FlashcardDto>(
      await apiRequest<unknown>(`/decks/${deckId}/cards`, { method: "POST", body }),
      "card",
      "flashcard",
    ),
  updateCard: (id: string | number, body: { front?: string; back?: string }) =>
    apiRequest<FlashcardDto>(`/cards/${id}`, { method: "PUT", body }),
  deleteCard: (id: string | number) => apiRequest(`/cards/${id}`, { method: "DELETE" }),
  quizzes: () => apiRequest<QuizDto[] | Paginated<QuizDto>>("/quizzes"),
  quiz: async (id: string | number) =>
    toItem<QuizDto>(await apiRequest<unknown>(`/quizzes/${id}`), "quiz"),
  createQuiz: async (body: {
    summary_id?: string | number;
    folder_id?: string | number;
    title?: string;
  }) => toItem<QuizDto>(await apiRequest<unknown>("/quizzes", { method: "POST", body }), "quiz"),
  submitQuiz: (id: string | number, answers: number[]) =>
    apiRequest(`/quizzes/${id}/attempts`, { method: "POST", body: { answers } }),
  glossary: (params: { summaryId?: string | number; q?: string } = {}) => {
    const search = new URLSearchParams();
    if (params.summaryId !== undefined) search.set("summary_id", String(params.summaryId));
    if (params.q) search.set("q", params.q);
    const query = search.toString();
    return apiRequest<GlossaryTermDto[] | Paginated<GlossaryTermDto>>(
      `/glossary${query ? `?${query}` : ""}`,
    );
  },
  addGlossaryTerm: async (body: {
    term: string;
    definition: string;
    summary_id?: string | number;
  }) =>
    toItem<GlossaryTermDto>(
      await apiRequest<unknown>("/glossary", { method: "POST", body }),
      "term",
      "glossary_term",
    ),
  updateGlossaryTerm: async (id: string | number, body: { term?: string; definition?: string }) =>
    toItem<GlossaryTermDto>(
      await apiRequest<unknown>(`/glossary/${id}`, { method: "PUT", body }),
      "term",
      "glossary_term",
    ),
  deleteGlossaryTerm: (id: string | number) => apiRequest(`/glossary/${id}`, { method: "DELETE" }),
  generateGlossary: async (summaryId: string | number, count?: number) =>
    toList<GlossaryTermDto>(
      (await apiRequest<unknown>("/glossary/generate", {
        method: "POST",
        body: { summary_id: summaryId, ...(count ? { count } : {}) },
      })) as never,
    ),
  askAi: (body: {
    question?: string;
    summary_id?: string | number;
    selection?: string;
    thread_id?: number | null;
    action?: "ask" | "rewrite" | "graph" | "edit";
    instruction?: string;
    source?: "material" | "general";
    base_updated_at?: string;
  }) =>
    apiRequest<{
      answer?: string;
      action?: string;
      source?: "material" | "general";
      not_in_material?: boolean;
      edit?: {
        applied: boolean;
        target: "title" | "body";
        reason?: string;
        before?: string;
        after?: string;
        history_id?: number;
        updated_at?: string | null;
      };
      proposal?: RewriteProposal | GraphProposal | null;
      summary_id?: number | null;
      history_id?: number | null;
      thread_id?: number | null;
    }>("/ask", { method: "POST", body }),
  /** Past "Ask AI" exchanges on one summary, newest first. */
  aiHistory: async (summaryId: string | number) =>
    toList<AiHistoryEntryDto>(
      (await apiRequest<unknown>(`/summaries/${summaryId}/ai-history`)) as never,
    ),
  undoAiEdit: (summaryId: string | number, id: number) =>
    apiRequest<{ title: string }>(`/summaries/${summaryId}/ai-history/${id}/undo`, {
      method: "POST",
    }),
  deleteAiHistory: (summaryId: string | number, id: number) =>
    apiRequest<{ message: string }>(`/summaries/${summaryId}/ai-history/${id}`, {
      method: "DELETE",
    }),
  plans: () => apiRequest<PlanDto[]>("/plans", { auth: false }),
  checkout: (planId: string | number) =>
    apiRequest<{ order_id: string | number; checkout_url: string }>("/checkout", {
      method: "POST",
      body: { plan_id: planId },
    }),
  confirmCheckout: (orderId: string | number) =>
    apiRequest(`/checkout/${orderId}/confirm`, { method: "POST" }),

  // ---------------------------------------------------------------------------
  // CM-B4: Secure image upload for the rich-text summary editor
  // ---------------------------------------------------------------------------
  /**
   * Upload an image file and receive a public URL for embedding in the editor.
   * Returns `{ url: string }`.
   */
  uploadSummaryImage: async (summaryId: string | number, file: File): Promise<{ url: string }> => {
    const formData = new FormData();
    formData.append("image", file);
    const result = await apiRequest<{ url: string }>(`/summaries/${summaryId}/images`, {
      method: "POST",
      body: formData,
    });
    return result as { url: string };
  },

  // ---------------------------------------------------------------------------
  // CM-B5: Document-based summary generation (PDF, text, manual notes)
  // ---------------------------------------------------------------------------
  /**
   * Submit a PDF, text file, or manual rich-text body for AI summarisation.
   * Returns the same lecture DTO as the audio upload path.
   */
  uploadDocument: async (params: {
    sourceType: "pdf" | "text" | "manual";
    file?: File;
    body?: string;
    title?: string;
    language?: string;
    courseId?: string | number | null;
    courseName?: string;
    bookId?: string | number | null;
  }): Promise<LectureDto> => {
    const form = new FormData();
    form.append("source_type", params.sourceType);
    if (params.file) form.append("file", params.file);
    if (params.body !== undefined) form.append("body", params.body);
    if (params.title) form.append("title", params.title);
    if (params.language) form.append("language", params.language);
    if (params.courseId !== undefined && params.courseId !== null)
      form.append("course_id", String(params.courseId));
    if (params.courseName) form.append("course_name", params.courseName);
    if (params.bookId !== undefined && params.bookId !== null)
      form.append("book_id", String(params.bookId));
    const raw = await apiRequest<unknown>("/documents", { method: "POST", body: form });
    // Backend returns { lecture: LectureDto } matching the audio upload shape.
    if (raw && typeof raw === "object" && "lecture" in (raw as object))
      return (raw as { lecture: LectureDto }).lecture;
    return raw as LectureDto;
  },
};
