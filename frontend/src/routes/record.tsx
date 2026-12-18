import { useUploadAllowance } from "@/lib/upload-allowance";
import { useCallback, useEffect, useRef, useState } from "react";
import { createFileRoute, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Progress } from "@/components/ui/progress";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Switch } from "@/components/ui/switch";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import {
  Mic,
  Pause,
  Play,
  Square,
  Upload,
  FileAudio,
  Sparkles,
  Languages,
  Wand2,
  X,
  BookMarked,
  FileCheck2,
  GraduationCap,
  Plus,
  Layers,
  Zap,
  Film,
  Loader2,
  PenLine,
  FileText,
} from "lucide-react";
import { studentApi, type BookDto, type CourseDto } from "@/lib/student-api";
import { ApiError, toList } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { type OfflineLectureMetadata } from "@/lib/offline-recordings";
import {
  MAX_UPLOAD_BYTES,
  MAX_UPLOAD_LABEL,
  cancelUpload,
  dismissUpload,
  retryOfflineUploads,
  startLectureUpload,
  useUploadJobs,
} from "@/lib/upload-manager";
import { toast } from "sonner";
import { DocumentSummaryCard } from "@/components/app/DocumentSummaryCard";
import { fill, useAppT, type AppDict, tx } from "@/lib/i18n-app";
import { lectureFailureMessage } from "@/lib/i18n/lecture-errors-b5";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { isVideoFile, readMediaDurationSeconds } from "@/lib/media-duration";
import {
  ConvertedAudioTooLargeError,
  MAX_CONVERTED_AUDIO_LABEL,
  convertVideoToMp3,
  type ConversionProgress,
} from "@/lib/video-to-audio";

export const Route = createFileRoute("/record")({
  head: () => ({ meta: [{ title: "Record a lecture — Talimi" }] }),
  component: RecordPage,
});

function fmt(s: number) {
  const m = Math.floor(s / 60)
    .toString()
    .padStart(2, "0");
  const sec = (s % 60).toString().padStart(2, "0");
  return `${m}:${sec}`;
}

/** Stable internal values (compared and mapped by `languageCode`) with display labels. */
const languageOptions = (t: AppDict) => [
  { value: "Auto-detect", label: t.record.langAuto },
  { value: "English", label: t.record.langEnglish },
  { value: "Hebrew", label: t.record.langHebrew },
  { value: "Arabic", label: t.record.langArabic },
  { value: "French", label: t.record.langFrench },
  { value: "Spanish", label: t.record.langSpanish },
  { value: "Other", label: t.record.langOther },
];
const OTHER_LANGUAGE = "Other";

/** Free accounts may upload lectures up to this long; the server enforces the same cap. */
const FREE_PLAN_MAX_MINUTES = 120;
const recordingMimeTypes = [
  "audio/webm;codecs=opus",
  "audio/webm",
  "audio/mp4",
  "audio/ogg;codecs=opus",
];
function formatBytes(bytes: number): string {
  if (bytes === 0) return "0 B";
  const k = 1024;
  const sizes = ["B", "KB", "MB", "GB"];
  const i = Math.floor(Math.log(bytes) / Math.log(k));
  return `${parseFloat((bytes / k ** i).toFixed(1))} ${sizes[i]}`;
}

function languageCode(label: string, other = "") {
  if (label === OTHER_LANGUAGE) {
    return other.trim().replace(/\s+/g, " ").slice(0, 64) || "auto";
  }
  return (
    (
      {
        "Auto-detect": "auto",
        English: "en",
        Hebrew: "he",
        Arabic: "ar",
        French: "fr",
        Spanish: "es",
      } as Record<string, string>
    )[label] ?? "auto"
  );
}

function supportedRecordingMimeType() {
  if (typeof MediaRecorder === "undefined") return "";

  return recordingMimeTypes.find((type) => MediaRecorder.isTypeSupported(type)) ?? "";
}

const acceptedExtensions = ["mp3", "mp4", "mpeg", "mpga", "m4a", "wav", "webm", "aac", "ogg"];
const acceptedVideoExtensions = ["mp4", "webm", "mov", "m4v"];
const acceptedBookExtensions = ["pdf", "epub"];
const MAX_BOOK_UPLOAD_BYTES = 100 * 1024 * 1024;
const MAX_BOOK_UPLOAD_LABEL = "100 MB";

function hasAudioExtension(name: string) {
  const extension = name.split(".").pop()?.toLowerCase() ?? "";
  return acceptedExtensions.includes(extension) || acceptedVideoExtensions.includes(extension);
}

function conversionLabel(t: AppDict, progress: ConversionProgress) {
  if (progress.phase === "loading") return t.record.convLoading;
  if (progress.phase === "finishing") return t.record.convFinishing;
  return progress.percent === null
    ? t.record.convExtracting
    : fill(t.record.convExtractingPercent, { percent: progress.percent });
}

function hasBookExtension(name: string) {
  const extension = name.split(".").pop()?.toLowerCase() ?? "";
  return acceptedBookExtensions.includes(extension);
}

function titleFromFileName(name: string, fallback: string) {
  return name.replace(/\.[^.]+$/, "").trim() || fallback;
}

function extensionForMimeType(mimeType: string) {
  if (mimeType.includes("mp4")) return "m4a";
  if (mimeType.includes("ogg")) return "ogg";
  if (mimeType.includes("wav")) return "wav";
  return "webm";
}

type Course = { id: string; name: string; lectures: number };
function RecordPage() {
  const navigate = useNavigate();
  const { t } = useAppT();
  const auth = useAuth();
  const allowance = useUploadAllowance(auth.me?.usage);
  const uploads = useUploadJobs();
  const [recording, setRecording] = useState(false);
  const [paused, setPaused] = useState(false);
  const [seconds, setSeconds] = useState(0);
  const [lang, setLang] = useState("Auto-detect");
  const [otherLang, setOtherLang] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [fileDuration, setFileDuration] = useState<number | null>(null);
  const [dragging, setDragging] = useState(false);
  const [bookDragging, setBookDragging] = useState(false);
  const [conversion, setConversion] = useState<ConversionProgress | null>(null);
  const conversionAbort = useRef<AbortController | null>(null);
  const [activeJobId, setActiveJobId] = useState<string | null>(null);

  const [courses, setCourses] = useState<Course[]>([]);
  const [courseId, setCourseId] = useState<string>("");
  const activeCourse = courses.find((c) => c.id === courseId);
  const [lectureNo, setLectureNo] = useState<number>(1);
  const [useContext, setUseContext] = useState(true);
  const [newCourseOpen, setNewCourseOpen] = useState(false);
  const [newCourseName, setNewCourseName] = useState("");

  const [useBook, setUseBook] = useState(true);
  const [bookMode, setBookMode] = useState<"existing" | "new">("existing");
  const [bookId, setBookId] = useState("");
  const [newBookFile, setNewBookFile] = useState<File | null>(null);
  const [apiBooks, setApiBooks] = useState<BookDto[]>([]);
  const [title, setTitle] = useState("");
  const timer = useRef<ReturnType<typeof setInterval> | null>(null);
  const mediaRecorder = useRef<MediaRecorder | null>(null);
  const mediaStream = useRef<MediaStream | null>(null);
  const recordedChunks = useRef<Blob[]>([]);
  const recordedMimeType = useRef("audio/webm");

  // The upload itself is owned by the background manager, so this page only mirrors it.
  const activeJob = uploads.find((job) => job.id === activeJobId) ?? null;
  const showProgressScreen =
    activeJob !== null && (activeJob.status === "uploading" || activeJob.status === "processing");

  const loadCoursesAndBooks = useCallback(
    () =>
      Promise.all([studentApi.courses(), studentApi.books()])
        .then(([courseData, bookData]) => {
          const nextCourses = toList(courseData);
          const nextBooks = toList(bookData);
          setApiBooks(nextBooks);
          const mapped = nextCourses.map((course) => ({
            id: String(course.id),
            name: course.name,
            lectures: course.lectures_count ?? 0,
          }));
          setCourses(mapped);
          // Keep the current choice when it still exists; otherwise fall back to the first.
          setCourseId((current) =>
            mapped.some((course) => course.id === current) ? current : (mapped[0]?.id ?? ""),
          );
          setBookId((current) =>
            nextBooks.some((book) => String(book.id) === current)
              ? current
              : nextBooks[0]
                ? String(nextBooks[0].id)
                : "",
          );
        })
        .catch((cause) =>
          toast.error(cause instanceof ApiError ? tx(cause.message) : t.record.loadFailed),
        ),
    [t],
  );

  useEffect(() => {
    void loadCoursesAndBooks();
  }, [loadCoursesAndBooks]);
  // Courses and books created on other screens (or in another tab) appear here on return.
  useStudentDataRefresh(["courses", "books"], loadCoursesAndBooks);

  useEffect(() => () => conversionAbort.current?.abort(), []);

  // A running video conversion lives only in this tab, so a reload would discard it.
  const converting = conversion !== null;
  useEffect(() => {
    if (!converting) return;
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [converting]);

  useEffect(() => {
    setLectureNo((activeCourse?.lectures ?? 0) + 1);
  }, [courseId, activeCourse?.lectures]);

  useEffect(() => {
    if (recording && !paused) {
      timer.current = setInterval(() => setSeconds((s) => s + 1), 1000);
    } else if (timer.current) {
      clearInterval(timer.current);
    }
    return () => {
      if (timer.current) clearInterval(timer.current);
    };
  }, [recording, paused]);

  useEffect(() => {
    return () => {
      if (mediaRecorder.current && mediaRecorder.current.state !== "inactive") {
        mediaRecorder.current.stop();
      }
      mediaStream.current?.getTracks().forEach((track) => track.stop());
    };
  }, []);

  const lectureMetadata = useCallback(
    (referenceBookId = bookId): OfflineLectureMetadata => ({
      courseId,
      lectureNo,
      language: languageCode(lang, otherLang),
      useCourseContext: useContext,
      title: title.trim() || undefined,
      bookId: useBook && referenceBookId ? referenceBookId : undefined,
    }),
    [bookId, courseId, lang, otherLang, lectureNo, title, useBook, useContext],
  );

  // Surface the outcome of the tracked upload, wherever it finished.
  useEffect(() => {
    if (!activeJob) return;

    if (activeJob.status === "ready" && activeJob.summaryId) {
      const summaryId = String(activeJob.summaryId);
      dismissUpload(activeJob.id);
      setActiveJobId(null);
      setFile(null);
      void navigate({ to: "/summaries/$id", params: { id: summaryId } });
      return;
    }

    if (activeJob.status === "failed") {
      toast.error(
        lectureFailureMessage(t, activeJob.errorCode) ??
          tx(activeJob.error) ??
          t.record.uploadFailed,
      );
      dismissUpload(activeJob.id);
      setActiveJobId(null);
      return;
    }

    if (activeJob.status === "saved-offline") {
      toast.success(t.record.savedOffline);
      dismissUpload(activeJob.id);
      setActiveJobId(null);
      setFile(null);
    }
  }, [activeJob, navigate, t]);

  useEffect(() => {
    void retryOfflineUploads();
  }, []);

  /** Videos never leave the browser: only the extracted MP3 is uploaded. */
  const convertVideo = useCallback(
    async (video: File) => {
      conversionAbort.current?.abort();
      const controller = new AbortController();
      conversionAbort.current = controller;
      setFile(null);
      setFileDuration(null);
      setConversion({ phase: "loading", percent: null });

      try {
        const audio = await convertVideoToMp3(video, setConversion, controller.signal);
        if (controller.signal.aborted) return;
        setFile(audio);
        void readMediaDurationSeconds(audio).then(setFileDuration);
        toast.success(
          fill(t.record.audioExtracted, { name: video.name, size: formatBytes(audio.size) }),
        );
      } catch (cause) {
        if (controller.signal.aborted) return;
        if (cause instanceof ConvertedAudioTooLargeError) {
          toast.error(tx(cause.message));
        } else {
          toast.error(
            cause instanceof Error && cause.message ? tx(cause.message) : t.record.extractFailed,
          );
        }
      } finally {
        if (conversionAbort.current === controller) {
          conversionAbort.current = null;
          setConversion(null);
        }
      }
    },
    [t],
  );

  /** Accepts a picked or dropped file after the type and size checks. */
  const acceptFile = useCallback(
    (selected: File | null | undefined) => {
      if (!selected) return false;

      // A drop bypasses the file input's `accept` filter, so re-check the type here.
      if (!hasAudioExtension(selected.name)) {
        toast.error(
          fill(t.record.notAudio, { name: selected.name, formats: acceptedExtensions.join(", ") }),
        );
        return false;
      }

      if (selected.size > MAX_UPLOAD_BYTES) {
        toast.error(
          fill(t.record.tooLarge, { size: formatBytes(selected.size), limit: MAX_UPLOAD_LABEL }),
        );
        return false;
      }

      if (isVideoFile(selected)) {
        void convertVideo(selected);
        return true;
      }

      setFile(selected);
      setFileDuration(null);
      void readMediaDurationSeconds(selected).then(setFileDuration);
      return true;
    },
    [t, convertVideo],
  );

  function cancelConversion() {
    conversionAbort.current?.abort();
    conversionAbort.current = null;
    setConversion(null);
    toast(t.record.conversionCancelled);
  }

  const acceptBookFile = useCallback(
    (selected: File | null | undefined) => {
      if (!selected) return false;

      if (!hasBookExtension(selected.name)) {
        toast.error(fill(t.record.notBook, { name: selected.name }));
        return false;
      }

      if (selected.size > MAX_BOOK_UPLOAD_BYTES) {
        toast.error(
          fill(t.record.bookTooLarge, {
            size: formatBytes(selected.size),
            limit: MAX_BOOK_UPLOAD_LABEL,
          }),
        );
        return false;
      }

      setNewBookFile(selected);
      return true;
    },
    [t],
  );

  const isFreePlan = !auth.me?.plan || auth.me.plan.code === "free";

  async function startProcessing(inputFile = file, knownDurationSeconds?: number) {
    if (!inputFile) {
      toast.error(t.record.chooseAudioFirst);
      return;
    }
    if (conversion) {
      toast.error(t.record.waitExtraction);
      return;
    }
    if (inputFile.size > MAX_UPLOAD_BYTES) {
      toast.error(
        fill(t.record.tooLarge, { size: formatBytes(inputFile.size), limit: MAX_UPLOAD_LABEL }),
      );
      return;
    }
    if (!courseId || courseId === "undefined") {
      toast.error(t.record.selectCourseFirst);
      return;
    }
    if (useBook && bookMode === "new" && !newBookFile) {
      toast.error(t.record.chooseBookFirst);
      return;
    }

    // Measure here, before any bytes leave the device, so a free account learns about
    // the cap immediately. The server measures again, so this is not the only check.
    const durationSeconds =
      knownDurationSeconds ??
      (inputFile === file && fileDuration !== null
        ? fileDuration
        : ((await readMediaDurationSeconds(inputFile)) ?? 0));

    if (isFreePlan && durationSeconds > FREE_PLAN_MAX_MINUTES * 60) {
      toast.error(
        fill(t.record.tooLong, {
          minutes: Math.ceil(durationSeconds / 60),
          max: FREE_PLAN_MAX_MINUTES,
        }),
        {
          duration: 10000,
          action: { label: t.record.upgrade, onClick: () => void navigate({ to: "/pricing" }) },
        },
      );
      return;
    }

    if (lang === OTHER_LANGUAGE && !otherLang.trim()) {
      toast.error(t.record.typeLanguage);
      return;
    }

    // Everything the form holds is captured right here, then handed to the
    // background manager: it uploads a new reference book first, then the
    // recording, and keeps going if this page unmounts or the device goes
    // offline. Nothing waits on the network before the job exists.
    const newBook = useBook && bookMode === "new" ? newBookFile : null;
    setRecording(false);
    setActiveJobId(
      startLectureUpload({
        file: inputFile,
        metadata: lectureMetadata(newBook ? "" : bookId),
        durationSeconds,
        referenceBook: newBook ?? undefined,
      }),
    );

    // The job owns the book file now; the form is ready for the next recording.
    if (newBook) {
      setNewBookFile(null);
      setBookMode("existing");
    }
  }

  async function startBrowserRecording() {
    if (
      typeof navigator === "undefined" ||
      !navigator.mediaDevices?.getUserMedia ||
      typeof MediaRecorder === "undefined"
    ) {
      toast.error(t.record.recordingUnavailable);
      return;
    }

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const mimeType = supportedRecordingMimeType();
      const recorder = new MediaRecorder(stream, mimeType ? { mimeType } : undefined);

      mediaStream.current = stream;
      mediaRecorder.current = recorder;
      recordedChunks.current = [];
      recordedMimeType.current = recorder.mimeType || mimeType || "audio/webm";

      recorder.ondataavailable = (event) => {
        if (event.data.size > 0) recordedChunks.current.push(event.data);
      };

      recorder.start(1000);
      setFile(null);
      setSeconds(0);
      setRecording(true);
      setPaused(false);
    } catch (cause) {
      const message =
        cause instanceof DOMException && cause.name === "NotAllowedError"
          ? t.record.micBlocked
          : cause instanceof Error
            ? tx(cause.message)
            : t.record.startFailed;
      toast.error(message);
    }
  }

  function toggleRecordingPause() {
    const recorder = mediaRecorder.current;

    if (!recorder) {
      setPaused((p) => !p);
      return;
    }

    if (recorder.state === "recording") {
      recorder.pause();
      setPaused(true);
    } else if (recorder.state === "paused") {
      recorder.resume();
      setPaused(false);
    }
  }

  function stopBrowserRecording(): Promise<File | null> {
    const recorder = mediaRecorder.current;

    if (!recorder || recorder.state === "inactive") {
      return Promise.resolve(null);
    }

    return new Promise((resolve, reject) => {
      recorder.addEventListener(
        "stop",
        () => {
          const mimeType = recordedMimeType.current || "audio/webm";
          const blob = new Blob(recordedChunks.current, { type: mimeType });
          const fileName = `talimi-recording-${new Date().toISOString().replace(/[:.]/g, "-")}.${extensionForMimeType(mimeType)}`;
          const recordedFile = new File([blob], fileName, { type: mimeType });

          mediaStream.current?.getTracks().forEach((track) => track.stop());
          mediaRecorder.current = null;
          mediaStream.current = null;
          recordedChunks.current = [];
          setRecording(false);
          setPaused(false);

          resolve(recordedFile);
        },
        { once: true },
      );

      recorder.addEventListener(
        "error",
        () => {
          reject(new Error(t.record.recordingFailed));
        },
        { once: true },
      );

      recorder.stop();
    });
  }

  async function stopRecordingAndSummarize() {
    const durationSeconds = seconds;
    const recordedFile = await stopBrowserRecording();
    if (recordedFile) {
      setFile(recordedFile);
      void startProcessing(recordedFile, durationSeconds);
    }
  }

  async function addCourse() {
    const name = newCourseName.trim();
    if (!name) return;
    try {
      const created = await studentApi.createCourse(name);
      const next = {
        id: String(created.id),
        name: created.name,
        lectures: created.lectures_count ?? 0,
      };
      setCourses((courses) => [...courses, next]);
      setCourseId(next.id);
      setNewCourseName("");
      setNewCourseOpen(false);
      announceStudentDataChange("courses");
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.record.createCourseFailed);
    }
  }

  if (showProgressScreen && activeJob) {
    const transferring = activeJob.status === "uploading";
    const percent = transferring ? activeJob.uploadPercent : activeJob.processingPercent;

    return (
      <AppShell title={t.record.pageTitle} activeLabel="Recordings">
        <div className="mx-auto grid min-h-[60vh] max-w-lg place-items-center text-center">
          <Card className="w-full border-border/70 p-8 shadow-card">
            <div className="mx-auto grid h-16 w-16 place-items-center rounded-2xl bg-gradient-brand text-primary-foreground shadow-glow">
              <Sparkles className="h-7 w-7 animate-pulse" />
            </div>
            <h2 className="mt-5 font-display text-xl font-bold">
              {transferring
                ? activeJob.stage === "book"
                  ? t.record.uploadingReference
                  : t.record.uploadingTitle
                : t.record.workingTitle}
            </h2>
            <p className="mt-1 text-sm text-muted-foreground">
              {transferring && activeJob.stage === "book"
                ? t.record.bookGoesFirst
                : transferring
                  ? fill(t.record.sentOf, {
                      sent: formatBytes(activeJob.uploadedBytes),
                      total: formatBytes(activeJob.size),
                    })
                  : useContext && activeCourse
                    ? fill(
                        activeCourse.lectures === 1
                          ? t.record.hintWithContextOne
                          : t.record.hintWithContextMany,
                        {
                          hint: tx(activeJob.hint),
                          count: activeCourse.lectures,
                          course: activeCourse.name,
                        },
                      )
                    : fill(t.record.hintPlain, { hint: tx(activeJob.hint) })}
            </p>
            <Progress value={percent} className="mt-6" />
            <p className="mt-2 text-xs text-muted-foreground">
              {fill(t.record.percentComplete, { percent })}
            </p>
            <p className="mt-4 text-xs text-muted-foreground">{t.record.keepUsing}</p>
            <div className="mt-4 flex justify-center gap-2">
              <Button variant="outline" size="sm" onClick={() => setActiveJobId(null)}>
                {t.record.keepWorking}
              </Button>
              {transferring && (
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => {
                    cancelUpload(activeJob.id);
                    dismissUpload(activeJob.id);
                    setActiveJobId(null);
                  }}
                >
                  {t.record.cancelUpload}
                </Button>
              )}
            </div>
            {activeJob.stalled && (
              <div className="mt-5 rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-start">
                <p className="text-sm font-semibold text-destructive">{t.record.stalledTitle}</p>
                <p className="mt-1 text-xs text-muted-foreground">{t.record.stalledBody}</p>
                <div className="mt-3 flex gap-2">
                  <Button variant="outline" size="sm" onClick={() => setActiveJobId(null)}>
                    {t.record.backToUpload}
                  </Button>
                  <Button
                    variant="brand"
                    size="sm"
                    onClick={() => void navigate({ to: "/summaries" })}
                  >
                    {t.record.goToSummaries}
                  </Button>
                </div>
              </div>
            )}
          </Card>
        </div>
      </AppShell>
    );
  }

  const quotaUsed = auth.me?.usage?.uploads_used ?? 0;
  const quotaTotal = auth.me?.usage?.uploads_limit;
  // A negative limit means unlimited (the API sends -1 for such plans).
  const quotaLimited = quotaTotal !== null && quotaTotal !== undefined && quotaTotal >= 0;
  const quotaLeft = quotaLimited
    ? Math.max(0, (quotaTotal as number) - quotaUsed)
    : Number.POSITIVE_INFINITY;
  const quotaPct = quotaLimited && quotaTotal ? Math.min(100, (quotaUsed / quotaTotal) * 100) : 0;

  return (
    <AppShell title={t.record.pageTitle} activeLabel="Recordings">
      <div className="mx-auto max-w-3xl">
        <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
          <div>
            <h2 className="font-display text-2xl font-bold">{t.record.heading}</h2>
            <p className="mt-1 text-muted-foreground">{t.record.subheading}</p>
          </div>
          <Card className="min-w-[220px] border-border/70 p-3 shadow-soft">
            <div className="flex items-center gap-2 text-xs font-medium text-muted-foreground">
              <Zap className="h-3.5 w-3.5 text-primary" />{" "}
              {allowance.available && allowance.weekly ? allowance.heading : t.record.freePlanMonth}
            </div>
            <div className="mt-1 flex items-baseline gap-1.5">
              <span className="font-display text-lg font-bold">{quotaUsed}</span>
              <span className="text-xs text-muted-foreground">
                {fill(t.record.uploadsOf, {
                  limit: quotaLimited ? quotaTotal : t.record.unlimited,
                })}
              </span>
            </div>
            <Progress value={quotaPct} className="mt-2 h-1.5" />
            <p className="mt-1.5 text-xs text-muted-foreground">
              {Number.isFinite(quotaLeft)
                ? quotaLeft > 0
                  ? allowance.available && allowance.weekly
                    ? `${allowance.remainingText ?? ""}${allowance.renewsText ? ` · ${allowance.renewsText}` : ""}`
                    : fill(t.record.leftResets, { count: quotaLeft })
                  : allowance.available && allowance.exhaustedText
                    ? allowance.exhaustedText
                    : t.record.limitReached
                : t.record.unlimitedUploads}
            </p>
          </Card>
        </div>

        <Tabs defaultValue="upload">
          <TabsList className="grid w-full max-w-lg grid-cols-3">
            <TabsTrigger value="record">
              <Mic className="h-4 w-4" /> {t.record.tabRecord}
            </TabsTrigger>
            <TabsTrigger value="upload">
              <Upload className="h-4 w-4" /> {t.record.tabUpload}
            </TabsTrigger>
            <TabsTrigger value="document" data-testid="tab-document">
              <FileText className="h-4 w-4" /> {t.documentSummary.tab}
            </TabsTrigger>
          </TabsList>

          <TabsContent value="document" className="mt-6">
            <DocumentSummaryCard courseId={courseId} />
          </TabsContent>

          <TabsContent value="record" className="mt-6">
            <Card className="border-border/70 p-8 text-center shadow-card">
              <div className="relative mx-auto grid h-40 w-40 place-items-center">
                {recording && !paused && (
                  <span className="absolute inset-0 animate-ping rounded-full bg-primary/20" />
                )}
                <div
                  className={`grid h-32 w-32 place-items-center rounded-full transition-all ${recording ? "bg-gradient-cta text-primary-foreground shadow-glow" : "bg-secondary text-primary"}`}
                >
                  <Mic className="h-12 w-12" />
                </div>
              </div>
              <p className="mt-6 font-display text-4xl font-bold tabular-nums">{fmt(seconds)}</p>
              <Badge variant={recording ? "default" : "secondary"} className="mt-2">
                {recording ? (paused ? t.record.paused : t.record.recording) : t.record.ready}
              </Badge>

              <div className="mt-8 flex items-center justify-center gap-3">
                {!recording ? (
                  <Button
                    variant="hero"
                    size="lg"
                    onClick={() => void startBrowserRecording()}
                    disabled={quotaLeft === 0}
                  >
                    <Play className="h-5 w-5" /> {t.record.startRecording}
                  </Button>
                ) : (
                  <>
                    <Button variant="outline" size="lg" onClick={toggleRecordingPause}>
                      {paused ? (
                        <>
                          <Play className="h-5 w-5" /> {t.record.resume}
                        </>
                      ) : (
                        <>
                          <Pause className="h-5 w-5" /> {t.record.pause}
                        </>
                      )}
                    </Button>
                    <Button
                      variant="brand"
                      size="lg"
                      onClick={() => void stopRecordingAndSummarize()}
                    >
                      <Square className="h-4 w-4" /> {t.record.stopSummarize}
                    </Button>
                  </>
                )}
              </div>
            </Card>
          </TabsContent>

          <TabsContent value="upload" className="mt-6">
            <Card className="border-border/70 p-6 shadow-card">
              {conversion ? (
                <div className="flex flex-col items-center gap-3 rounded-2xl border-2 border-dashed border-primary/40 bg-secondary/40 p-10 text-center">
                  <div className="grid h-14 w-14 place-items-center rounded-2xl bg-secondary text-primary">
                    <Film className="h-6 w-6" />
                  </div>
                  <p className="font-semibold">{conversionLabel(t, conversion)}</p>
                  <p className="max-w-sm text-sm text-muted-foreground">
                    {fill(t.record.videoStays, { limit: MAX_CONVERTED_AUDIO_LABEL })}
                  </p>
                  {conversion.percent !== null ? (
                    <Progress value={conversion.percent} className="mt-1 w-full max-w-xs" />
                  ) : (
                    <Loader2 className="h-5 w-5 animate-spin text-primary" />
                  )}
                  <Button variant="ghost" size="sm" onClick={cancelConversion}>
                    {t.record.cancel}
                  </Button>
                </div>
              ) : !file ? (
                <label
                  onDragEnter={(e) => {
                    e.preventDefault();
                    setDragging(true);
                  }}
                  onDragOver={(e) => {
                    // Without cancelling both events the browser just opens the file itself.
                    e.preventDefault();
                    e.dataTransfer.dropEffect = "copy";
                    setDragging(true);
                  }}
                  onDragLeave={(e) => {
                    if (e.currentTarget.contains(e.relatedTarget as Node | null)) return;
                    setDragging(false);
                  }}
                  onDrop={(e) => {
                    e.preventDefault();
                    setDragging(false);
                    acceptFile(e.dataTransfer.files?.[0]);
                  }}
                  className={`flex cursor-pointer flex-col items-center gap-3 rounded-2xl border-2 border-dashed p-12 text-center transition-colors ${
                    dragging
                      ? "border-primary bg-secondary/60"
                      : "border-border hover:border-primary hover:bg-secondary/40"
                  }`}
                >
                  <div className="grid h-14 w-14 place-items-center rounded-2xl bg-secondary text-primary">
                    <Upload className="h-6 w-6" />
                  </div>
                  <p className="font-semibold">
                    {dragging ? t.record.dropToAdd : t.record.dropOrBrowse}
                  </p>
                  <p className="text-sm text-muted-foreground">
                    {fill(t.record.formats, { limit: "" })
                      .split(/(MP3, MP4, MPEG, MPGA, M4A, WAV, WEBM|)/)
                      .map((part, i) =>
                        part === "" ? (
                          <bdi key={i} dir="ltr">
                            {MAX_UPLOAD_LABEL}
                          </bdi>
                        ) : part.startsWith("MP3,") ? (
                          <bdi key={i} dir="ltr">
                            {part}
                          </bdi>
                        ) : (
                          part
                        ),
                      )}
                  </p>
                  <p className="text-xs text-muted-foreground">
                    {t.record.videosConverted}
                    {isFreePlan
                      ? ` ${fill(t.record.freePlanMinutes, { minutes: FREE_PLAN_MAX_MINUTES })}`
                      : ""}
                  </p>
                  <p className="text-xs text-muted-foreground">{t.record.largeFiles}</p>
                  <input
                    type="file"
                    accept="audio/mpeg,audio/wav,audio/mp4,audio/webm,video/mp4,video/webm,video/quicktime,.mp3,.mp4,.mpeg,.mpga,.m4a,.wav,.webm,.mov,.m4v"
                    className="hidden"
                    onChange={(e) => {
                      if (!acceptFile(e.target.files?.[0])) e.target.value = "";
                    }}
                  />
                </label>
              ) : (
                <div className="flex items-center gap-4 rounded-xl bg-secondary/50 p-4">
                  <div className="grid h-11 w-11 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
                    <FileAudio className="h-5 w-5" />
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-semibold">{file.name}</p>
                    <p className="text-sm text-muted-foreground">
                      {fileDuration
                        ? fill(t.record.fileReadyDuration, {
                            size: formatBytes(file.size),
                            minutes: Math.ceil(fileDuration / 60),
                          })
                        : fill(t.record.fileReady, { size: formatBytes(file.size) })}
                    </p>
                    {isFreePlan &&
                      fileDuration !== null &&
                      fileDuration > FREE_PLAN_MAX_MINUTES * 60 && (
                        <p className="mt-1 text-xs font-medium text-destructive">
                          {fill(t.record.longerThanFree, { minutes: FREE_PLAN_MAX_MINUTES })}
                        </p>
                      )}
                  </div>
                  <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t.record.removeFile}
                    onClick={() => {
                      setFile(null);
                      setFileDuration(null);
                    }}
                  >
                    <X className="h-4 w-4" />
                  </Button>
                </div>
              )}
              <Button
                variant="brand"
                size="lg"
                className="mt-6 w-full"
                disabled={
                  !file ||
                  conversion !== null ||
                  quotaLeft === 0 ||
                  (useBook && bookMode === "new" && !newBookFile)
                }
                onClick={() => void startProcessing()}
              >
                <Sparkles className="h-4 w-4" /> {t.record.transcribeSummarize}
              </Button>
            </Card>
          </TabsContent>
        </Tabs>

        {/* Course & lecture */}
        <Card className="mt-6 border-border/70 p-5 shadow-soft">
          <h3 className="flex items-center gap-1.5 font-bold">
            <GraduationCap className="h-4 w-4 text-primary" /> {t.record.courseLecture}
          </h3>
          <div className="mt-4 grid gap-4 sm:grid-cols-[1fr_auto_140px]">
            <div>
              <label className="mb-1.5 block text-sm font-medium">{t.record.course}</label>
              <div className="flex gap-2">
                <Select value={courseId} onValueChange={setCourseId}>
                  <SelectTrigger className="flex-1">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {courses.map((c) => (
                      <SelectItem key={c.id} value={String(c.id)}>
                        {fill(t.record.courseLectures, { name: c.name, count: c.lectures })}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <Dialog open={newCourseOpen} onOpenChange={setNewCourseOpen}>
                  <DialogTrigger asChild>
                    <Button
                      variant="outline"
                      size="icon"
                      title={t.record.newCourse}
                      aria-label={t.record.newCourse}
                    >
                      <Plus className="h-4 w-4" />
                    </Button>
                  </DialogTrigger>
                  <DialogContent>
                    <DialogHeader>
                      <DialogTitle>{t.record.createCourseTitle}</DialogTitle>
                    </DialogHeader>
                    <Input
                      autoFocus
                      placeholder={t.record.coursePlaceholder}
                      value={newCourseName}
                      onChange={(e) => setNewCourseName(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") void addCourse();
                      }}
                    />
                    <DialogFooter>
                      <Button variant="brand" onClick={() => void addCourse()}>
                        {t.record.createCourse}
                      </Button>
                    </DialogFooter>
                  </DialogContent>
                </Dialog>
              </div>
            </div>
            <div className="hidden self-end pb-2 text-muted-foreground sm:block">·</div>
            <div>
              <label className="mb-1.5 block text-sm font-medium">{t.record.lectureNo}</label>
              <Input
                type="number"
                min={1}
                value={lectureNo}
                onChange={(e) => setLectureNo(Math.max(1, Number(e.target.value) || 1))}
              />
            </div>
          </div>

          <div className="mt-4 flex items-start justify-between gap-3 rounded-xl border border-border/70 p-3">
            <div className="flex items-start gap-3">
              <div className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                <Layers className="h-4 w-4" />
              </div>
              <div>
                <p className="text-sm font-semibold">{t.record.useContext}</p>
                <p className="text-xs text-muted-foreground">
                  {activeCourse
                    ? fill(
                        activeCourse.lectures === 1 ? t.record.contextOne : t.record.contextMany,
                        { count: activeCourse.lectures, course: activeCourse.name },
                      )
                    : t.record.contextNone}
                </p>
              </div>
            </div>
            <Switch checked={useContext} onCheckedChange={setUseContext} />
          </div>
        </Card>

        {/* Options */}
        <Card className="mt-6 border-border/70 p-5 shadow-soft">
          <h3 className="font-bold">{t.record.summaryOptions}</h3>
          <div className="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 flex items-center gap-1.5 text-sm font-medium">
                <Languages className="h-4 w-4 text-muted-foreground" /> {t.record.summaryLanguage}
              </label>
              <div className="flex flex-wrap gap-2">
                {languageOptions(t).map((l) => (
                  <button
                    key={l.value}
                    type="button"
                    onClick={() => setLang(l.value)}
                    className={`rounded-full px-3 py-1 text-xs font-medium transition-colors ${lang === l.value ? "bg-primary text-primary-foreground" : "bg-secondary text-secondary-foreground hover:bg-secondary/70"}`}
                  >
                    {l.label}
                  </button>
                ))}
              </div>
              {lang === OTHER_LANGUAGE && (
                <div className="relative mt-2">
                  <PenLine className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input
                    autoFocus
                    className="ps-9"
                    maxLength={64}
                    value={otherLang}
                    onChange={(e) => setOtherLang(e.target.value)}
                    placeholder={t.record.otherLangPlaceholder}
                    aria-label={t.record.lectureLanguage}
                  />
                </div>
              )}
            </div>
            <div>
              <label className="mb-1.5 flex items-center gap-1.5 text-sm font-medium">
                <Wand2 className="h-4 w-4 text-muted-foreground" /> {t.record.lectureTitle}
              </label>
              <Input
                value={title}
                onChange={(e) => setTitle(e.target.value)}
                placeholder={t.record.titlePlaceholder}
              />
            </div>
          </div>

          <div className="mt-5 rounded-xl border border-border/70 p-4">
            <div className="flex items-center justify-between gap-3">
              <div className="flex items-start gap-3">
                <div className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                  <BookMarked className="h-4 w-4" />
                </div>
                <div>
                  <p className="text-sm font-semibold">{t.record.useBook}</p>
                  <p className="text-xs text-muted-foreground">{t.record.useBookBody}</p>
                </div>
              </div>
              <Switch checked={useBook} onCheckedChange={setUseBook} />
            </div>

            {useBook && (
              <div className="mt-4">
                <div className="mb-3 inline-flex rounded-lg bg-secondary p-1">
                  <button
                    onClick={() => setBookMode("existing")}
                    className={`rounded-md px-3 py-1.5 text-xs font-medium transition-colors ${bookMode === "existing" ? "bg-background shadow-soft" : "text-muted-foreground"}`}
                  >
                    {t.record.chooseExisting}
                  </button>
                  <button
                    onClick={() => setBookMode("new")}
                    className={`rounded-md px-3 py-1.5 text-xs font-medium transition-colors ${bookMode === "new" ? "bg-background shadow-soft" : "text-muted-foreground"}`}
                  >
                    {t.record.uploadNew}
                  </button>
                </div>

                {bookMode === "existing" ? (
                  <Select value={bookId} onValueChange={setBookId}>
                    <SelectTrigger>
                      <SelectValue placeholder={t.record.selectBook} />
                    </SelectTrigger>
                    <SelectContent>
                      {apiBooks.map((b) => (
                        <SelectItem key={b.id} value={String(b.id)}>
                          {b.title} —{" "}
                          {"course" in b && b.course
                            ? typeof b.course === "string"
                              ? b.course
                              : b.course.name
                            : t.record.general}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                ) : newBookFile ? (
                  <div className="flex items-center gap-3 rounded-lg bg-secondary/50 p-3">
                    <FileCheck2 className="h-5 w-5 text-success" />
                    <span className="min-w-0 flex-1 truncate text-sm font-medium">
                      {newBookFile.name}
                    </span>
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label={t.record.removeBook}
                      onClick={() => setNewBookFile(null)}
                    >
                      <X className="h-4 w-4" />
                    </Button>
                  </div>
                ) : (
                  <label
                    onDragEnter={(e) => {
                      e.preventDefault();
                      setBookDragging(true);
                    }}
                    onDragOver={(e) => {
                      e.preventDefault();
                      e.dataTransfer.dropEffect = "copy";
                      setBookDragging(true);
                    }}
                    onDragLeave={(e) => {
                      if (e.currentTarget.contains(e.relatedTarget as Node | null)) return;
                      setBookDragging(false);
                    }}
                    onDrop={(e) => {
                      e.preventDefault();
                      setBookDragging(false);
                      acceptBookFile(e.dataTransfer.files?.[0]);
                    }}
                    className={`flex cursor-pointer items-center gap-3 rounded-lg border-2 border-dashed p-4 text-sm transition-colors ${
                      bookDragging
                        ? "border-primary bg-secondary/60"
                        : "border-border hover:border-primary hover:bg-secondary/40"
                    }`}
                  >
                    <Upload className="h-5 w-5 text-primary" />
                    <span className="font-medium">
                      {bookDragging ? t.record.dropToAddBook : t.record.dropBook}
                    </span>
                    <input
                      type="file"
                      accept=".pdf,.epub"
                      className="hidden"
                      onChange={(e) => {
                        if (!acceptBookFile(e.target.files?.[0])) e.target.value = "";
                      }}
                    />
                  </label>
                )}
              </div>
            )}
          </div>
        </Card>
      </div>
    </AppShell>
  );
}
