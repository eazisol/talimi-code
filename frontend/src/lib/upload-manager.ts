import { useSyncExternalStore } from "react";
import { ApiError, apiRequest } from "@/lib/api";
import { studentApi, type LectureDto } from "@/lib/student-api";
import { announceStudentDataChange } from "@/lib/student-refresh";
import {
  deleteOfflineLectureUpload,
  listOfflineLectureUploads,
  saveOfflineLectureUpload,
  type OfflineLectureMetadata,
  type OfflineLectureUpload,
} from "@/lib/offline-recordings";

/**
 * Background lecture uploads.
 *
 * Jobs live in this module rather than in a component, so leaving /record — or moving
 * anywhere else in the app — never interrupts a transfer. Large files go up in parts:
 * one 150MB request would be rejected by PHP/proxy body limits and would lose
 * everything on a dropped connection, while a failed part is simply re-sent.
 */

export const MAX_UPLOAD_BYTES = 150 * 1024 * 1024;
export const MAX_UPLOAD_LABEL = "150 MB";

const DEFAULT_CHUNK_SIZE = 5 * 1024 * 1024;
const CHUNK_ATTEMPTS = 4;

export type UploadStatus =
  "uploading" | "processing" | "ready" | "failed" | "cancelled" | "saved-offline";

export type UploadJob = {
  id: string;
  fileName: string;
  size: number;
  status: UploadStatus;
  /** While `uploading`: the reference book goes up first, then the recording. */
  stage: "book" | "lecture";
  /** Bytes accepted by the server so far. */
  uploadedBytes: number;
  /** 0-100 for the transfer itself. */
  uploadPercent: number;
  /** 0-100 for server-side transcription and summarising. */
  processingPercent: number;
  hint: string;
  error?: string;
  /** Stable API failure code (lectures.failure_code) for a translated message. */
  errorCode?: string;
  lectureId?: string | number;
  summaryId?: string | number;
  /** Queued far longer than normal — the worker probably hasn't picked it up. */
  stalled: boolean;
  metadata: OfflineLectureMetadata;
  durationSeconds: number;
  createdAt: number;
};

type Listener = (jobs: UploadJob[]) => void;

const jobs = new Map<string, UploadJob>();
const controllers = new Map<string, AbortController>();
const listeners = new Set<Listener>();

let snapshot: UploadJob[] = [];
let sessionRefresher: (() => Promise<unknown>) | null = null;
let retryingOfflineUploads = false;
let unloadGuardAttached = false;

/** Lets the auth provider hand us a way to refresh quota after an upload lands. */
export function setUploadSessionRefresher(refresh: (() => Promise<unknown>) | null) {
  sessionRefresher = refresh;
}

function createId() {
  return typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function isOffline() {
  return typeof navigator !== "undefined" && navigator.onLine === false;
}

function publish() {
  snapshot = [...jobs.values()].sort((a, b) => a.createdAt - b.createdAt);
  listeners.forEach((listener) => listener(snapshot));
}

function patch(id: string, changes: Partial<UploadJob>) {
  const job = jobs.get(id);
  if (!job) return;
  jobs.set(id, { ...job, ...changes });
  publish();
}

export function getUploadJobs() {
  return snapshot;
}

export function subscribeToUploads(listener: Listener) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

const NO_JOBS: UploadJob[] = [];

/** Subscribes a component to the module-level queue without owning it. */
export function useUploadJobs() {
  return useSyncExternalStore(subscribeToUploads, getUploadJobs, () => NO_JOBS);
}

/** True while something is still being transferred and would be lost on a page reload. */
export function hasActiveTransfer() {
  return snapshot.some((job) => job.status === "uploading");
}

export function dismissUpload(id: string) {
  jobs.delete(id);
  controllers.delete(id);
  publish();
}

export function cancelUpload(id: string) {
  controllers.get(id)?.abort();
  controllers.delete(id);
  patch(id, { status: "cancelled", hint: "Upload cancelled." });
}

/** Warn before a reload throws away an in-flight transfer. Route changes are unaffected. */
function attachUnloadGuard() {
  if (unloadGuardAttached || typeof window === "undefined") return;
  unloadGuardAttached = true;
  window.addEventListener("beforeunload", (event) => {
    if (!hasActiveTransfer()) return;
    event.preventDefault();
    event.returnValue = "";
  });
}

function buildLectureFields(metadata: OfflineLectureMetadata) {
  const fields: Record<string, string> = {
    course_id: metadata.courseId,
    lecture_no: String(metadata.lectureNo),
    language: metadata.language,
    use_course_context: metadata.useCourseContext ? "1" : "0",
  };
  if (metadata.title) fields.title = metadata.title;
  if (metadata.bookId) fields.book_id = metadata.bookId;
  if (metadata.durationSeconds && metadata.durationSeconds > 0) {
    fields.duration_seconds = String(Math.ceil(metadata.durationSeconds));
  }
  return fields;
}

function toLecture(response: { lecture: LectureDto } | LectureDto): LectureDto {
  return response && typeof response === "object" && "lecture" in response
    ? response.lecture
    : (response as LectureDto);
}

type ChunkedSession = { upload_id: string; chunk_size: number; total_chunks: number };

/** Uploads the file part by part, reporting bytes as each part is accepted. */
async function uploadInChunks(
  file: File,
  metadata: OfflineLectureMetadata,
  signal: AbortSignal,
  onBytes: (bytes: number) => void,
): Promise<LectureDto> {
  const session = await apiRequest<ChunkedSession>("/lectures/uploads", {
    method: "POST",
    signal,
    body: { file_name: file.name, size: file.size, mime: file.type || "audio/webm" },
  });

  try {
    return await sendParts(file, metadata, signal, onBytes, session);
  } catch (cause) {
    // A cancelled transfer should not leave its staged parts on the server until the
    // hourly sweeper reaches them. Best effort: the sweeper remains the safety net.
    if (signal.aborted) {
      void apiRequest(`/lectures/uploads/${session.upload_id}`, { method: "DELETE" }).catch(
        () => undefined,
      );
    }
    throw cause;
  }
}

async function sendParts(
  file: File,
  metadata: OfflineLectureMetadata,
  signal: AbortSignal,
  onBytes: (bytes: number) => void,
  session: ChunkedSession,
): Promise<LectureDto> {
  const chunkSize = session.chunk_size > 0 ? session.chunk_size : DEFAULT_CHUNK_SIZE;
  const totalChunks = session.total_chunks || Math.ceil(file.size / chunkSize);

  for (let index = 0; index < totalChunks; index++) {
    const start = index * chunkSize;
    const blob = file.slice(start, Math.min(start + chunkSize, file.size));

    const form = new FormData();
    form.set("index", String(index));
    form.set("chunk", blob, `${file.name}.part${index}`);

    // A single flaky part shouldn't cost the whole upload.
    for (let attempt = 1; ; attempt++) {
      try {
        await apiRequest(`/lectures/uploads/${session.upload_id}/chunks`, {
          method: "POST",
          signal,
          body: form,
        });
        break;
      } catch (cause) {
        const retriable =
          cause instanceof ApiError &&
          (cause.status === 0 || cause.status === 429 || cause.status >= 500);
        if (signal.aborted || !retriable || attempt >= CHUNK_ATTEMPTS) throw cause;
        await new Promise((resolve) => setTimeout(resolve, Math.min(2000 * attempt, 8000)));
      }
    }

    onBytes(Math.min(start + chunkSize, file.size));
  }

  const completed = await apiRequest<{ lecture: LectureDto } | LectureDto>(
    `/lectures/uploads/${session.upload_id}/complete`,
    { method: "POST", signal, body: buildLectureFields(metadata) },
  );

  return toLecture(completed);
}

/** Single-request upload — used for small files and as a fallback on older API builds. */
async function uploadWhole(file: File, metadata: OfflineLectureMetadata): Promise<LectureDto> {
  const form = new FormData();
  form.set("audio", file);
  Object.entries(buildLectureFields(metadata)).forEach(([key, value]) => form.set(key, value));

  return toLecture(await studentApi.uploadLecture(form));
}

/**
 * Everything goes through the chunked path, whatever the size.
 *
 * The server sizes the parts to fit its own PHP limits, so no upload depends on a
 * generous `post_max_size` — a stock php.ini rejects an 8MB single POST just as
 * readily as a 5MB one. Small files simply end up as a single part.
 */
async function transfer(
  file: File,
  metadata: OfflineLectureMetadata,
  signal: AbortSignal,
  onBytes: (bytes: number) => void,
): Promise<LectureDto> {
  try {
    return await uploadInChunks(file, metadata, signal, onBytes);
  } catch (cause) {
    // An API that predates the chunked endpoints still accepts the whole file.
    if (cause instanceof ApiError && (cause.status === 404 || cause.status === 405)) {
      const lecture = await uploadWhole(file, metadata);
      onBytes(file.size);
      return lecture;
    }
    throw cause;
  }
}

const PROCESSING_PERCENT: Record<string, number> = {
  queued: 20,
  transcribing: 45,
  summarizing: 75,
  ready: 100,
  failed: 100,
};

/** Follows a lecture through transcription so the result still arrives if the page changed. */
async function trackProcessing(id: string, lectureId: string | number) {
  const startedAt = Date.now();
  let delay = 4000;

  for (;;) {
    const job = jobs.get(id);
    if (!job || job.status !== "processing") return;

    try {
      const lecture = await studentApi.lecture(lectureId);

      if (lecture.status === "ready" && lecture.summary_id) {
        patch(id, {
          status: "ready",
          processingPercent: 100,
          hint: "Your summary is ready.",
          summaryId: lecture.summary_id,
          stalled: false,
        });
        // The new summary — and the course it was filed under — must show up on
        // the Summaries screen without a manual reload.
        announceStudentDataChange("summaries", "courses");
        return;
      }

      if (lecture.status === "failed") {
        patch(id, {
          status: "failed",
          hint: lecture.progress_hint || "Processing failed.",
          error:
            lecture.failure_reason ||
            lecture.progress_hint ||
            "Talimi could not process this file.",
          errorCode: lecture.failure_code,
          stalled: false,
        });
        return;
      }

      const waitingForProviderRetry =
        lecture.status === "queued" && Boolean(lecture.failure_reason);

      patch(id, {
        processingPercent: PROCESSING_PERCENT[lecture.status] ?? 10,
        hint: lecture.progress_hint || `Status: ${lecture.status}`,
        stalled:
          lecture.status === "queued" &&
          !waitingForProviderRetry &&
          Date.now() - startedAt > 90_000,
      });
      delay = Math.min(delay * 1.4, 20_000);
    } catch (cause) {
      const status = cause instanceof ApiError ? cause.status : undefined;
      if (status === 429) {
        // Rate limited: back off quietly rather than surfacing an error.
        delay = Math.min(Math.max(delay, 10_000) * 1.5, 30_000);
        patch(id, { hint: "Still working — checking again in a moment…" });
      } else if (status === 401 || status === 404) {
        patch(id, {
          status: "failed",
          error: "We lost track of this lecture. Check your summaries.",
        });
        return;
      } else {
        delay = Math.min(delay * 1.4, 20_000);
      }
    }

    await new Promise((resolve) => setTimeout(resolve, delay));
  }
}

async function queueOffline(job: UploadJob, file: File, referenceBook?: File) {
  const upload: OfflineLectureUpload = {
    id: job.id,
    fileName: file.name,
    mimeType: file.type || "audio/webm",
    size: file.size,
    durationSeconds: job.durationSeconds,
    createdAt: new Date(job.createdAt).toISOString(),
    metadata: job.metadata,
    blob: file,
    referenceBook: referenceBook
      ? { blob: referenceBook, fileName: referenceBook.name, mimeType: referenceBook.type }
      : undefined,
  };

  await saveOfflineLectureUpload(upload);
  patch(job.id, {
    status: "saved-offline",
    hint: "Saved on this device. Talimi will upload it when you're back online.",
  });
}

/**
 * Sends the reference book and points the job's metadata at it. Runs before the
 * recording so the book is in "My books" within seconds, long before the
 * summary exists — and so the lecture is created already linked to it.
 */
async function uploadReferenceBook(id: string, book: File, metadata: OfflineLectureMetadata) {
  patch(id, { stage: "book", hint: "Uploading your reference book…" });

  const form = new FormData();
  form.set("title", book.name.replace(/\.[^.]+$/, "").trim() || "Reference book");
  form.set("file", book);
  if (metadata.courseId) form.set("course_id", metadata.courseId);

  const created = await studentApi.uploadBook(form);
  announceStudentDataChange("books");

  const withBook = { ...metadata, bookId: String(created.id) };
  patch(id, { stage: "lecture", metadata: withBook, hint: "Uploading your lecture…" });

  return withBook;
}

async function run(id: string, file: File, referenceBook?: File) {
  const controller = new AbortController();
  controllers.set(id, controller);

  const job = jobs.get(id);
  if (!job) return;

  if (isOffline()) {
    try {
      await queueOffline(job, file, referenceBook);
    } catch (cause) {
      patch(id, {
        status: "failed",
        error: cause instanceof Error ? cause.message : "Could not save the recording offline.",
      });
    }
    return;
  }

  try {
    let metadata = job.metadata;

    // A book chosen with the recording goes first. If it was already linked
    // (an offline retry after the book made it up), this is skipped.
    if (referenceBook && !metadata.bookId) {
      metadata = await uploadReferenceBook(id, referenceBook, metadata);
      if (controller.signal.aborted) throw new DOMException("cancelled", "AbortError");
    }

    const lecture = await transfer(file, metadata, controller.signal, (bytes) =>
      patch(id, {
        uploadedBytes: bytes,
        uploadPercent: Math.min(100, Math.round((bytes / Math.max(1, file.size)) * 100)),
      }),
    );

    patch(id, {
      status: "processing",
      uploadPercent: 100,
      uploadedBytes: file.size,
      lectureId: lecture.id,
      processingPercent: PROCESSING_PERCENT[lecture.status] ?? 10,
      hint: lecture.progress_hint || "Your lecture is queued.",
    });

    void sessionRefresher?.();
    void trackProcessing(id, lecture.id);
  } catch (cause) {
    if (controller.signal.aborted) {
      patch(id, { status: "cancelled", hint: "Upload cancelled." });
      return;
    }

    // Lost connection mid-transfer: keep the audio rather than making them record again.
    if (cause instanceof ApiError && cause.status === 0) {
      try {
        const current = jobs.get(id) ?? job;
        // Once the book is linked it must not be sent twice on the retry.
        await queueOffline(current, file, current.metadata.bookId ? undefined : referenceBook);
        return;
      } catch {
        patch(id, {
          status: "failed",
          error: "Upload failed, and Talimi could not save this recording offline.",
        });
        return;
      }
    }

    const current = jobs.get(id);
    const bookFailed = current?.stage === "book";
    patch(id, {
      status: "failed",
      error:
        cause instanceof ApiError
          ? bookFailed
            ? `Reference book upload failed: ${cause.message}`
            : cause.message
          : bookFailed
            ? "The reference book could not be uploaded. Please try again."
            : "Upload failed. Please try again.",
    });
  } finally {
    controllers.delete(id);
  }
}

/** Starts an upload and returns its job id. Resolves immediately; the transfer runs on. */
export function startLectureUpload({
  file,
  metadata,
  durationSeconds = 0,
  referenceBook,
}: {
  file: File;
  metadata: OfflineLectureMetadata;
  durationSeconds?: number;
  /** A new reference book to upload first; omit when `metadata.bookId` points at an existing one. */
  referenceBook?: File;
}): string {
  attachUnloadGuard();

  if (durationSeconds > 0 && !metadata.durationSeconds) {
    metadata = { ...metadata, durationSeconds };
  }

  const id = createId();
  jobs.set(id, {
    id,
    fileName: file.name,
    size: file.size,
    status: "uploading",
    stage: referenceBook && !metadata.bookId ? "book" : "lecture",
    uploadedBytes: 0,
    uploadPercent: 0,
    processingPercent: 0,
    hint:
      referenceBook && !metadata.bookId
        ? "Uploading your reference book…"
        : "Uploading your lecture…",
    stalled: false,
    metadata,
    durationSeconds,
    createdAt: Date.now(),
  });
  publish();

  void run(id, file, referenceBook);

  return id;
}

function fileFromOfflineUpload(upload: OfflineLectureUpload) {
  return new File([upload.blob], upload.fileName, {
    type: upload.mimeType || upload.blob.type || "audio/webm",
    lastModified: new Date(upload.createdAt).getTime(),
  });
}

/** Pushes anything stashed while offline. Safe to call repeatedly. */
export async function retryOfflineUploads() {
  if (retryingOfflineUploads || isOffline()) return;
  retryingOfflineUploads = true;

  try {
    const pending = await listOfflineLectureUploads();

    for (const upload of pending) {
      // Drop the stored copy first: startLectureUpload re-saves it if we're offline again.
      await deleteOfflineLectureUpload(upload.id);
      jobs.delete(upload.id);
      startLectureUpload({
        file: fileFromOfflineUpload(upload),
        metadata: upload.metadata,
        durationSeconds: upload.durationSeconds,
        referenceBook: upload.referenceBook
          ? new File([upload.referenceBook.blob], upload.referenceBook.fileName, {
              type: upload.referenceBook.mimeType,
            })
          : undefined,
      });
    }
  } catch {
    // IndexedDB is unavailable in some private-browsing modes; live uploads still work.
  } finally {
    retryingOfflineUploads = false;
  }
}

if (typeof window !== "undefined") {
  window.addEventListener("online", () => void retryOfflineUploads());
}
