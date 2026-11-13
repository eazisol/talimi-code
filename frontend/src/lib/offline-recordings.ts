export type OfflineLectureMetadata = {
  courseId: string;
  lectureNo: number;
  language: string;
  useCourseContext: boolean;
  title?: string;
  bookId?: string;
  /** Length as measured in the browser; the server re-measures and enforces plan caps. */
  durationSeconds?: number;
};

export type OfflineLectureUpload = {
  id: string;
  fileName: string;
  mimeType: string;
  size: number;
  durationSeconds: number;
  createdAt: string;
  metadata: OfflineLectureMetadata;
  blob: Blob;
  /** A reference book chosen with the recording, not yet uploaded. */
  referenceBook?: { blob: Blob; fileName: string; mimeType: string };
};

const DB_NAME = "talimi-offline-recordings";
const DB_VERSION = 1;
const STORE_NAME = "lecture_uploads";

function ensureIndexedDb() {
  if (typeof indexedDB === "undefined") {
    throw new Error("Offline recording storage is not available in this browser.");
  }
}

function openDatabase(): Promise<IDBDatabase> {
  ensureIndexedDb();

  return new Promise((resolve, reject) => {
    const request = indexedDB.open(DB_NAME, DB_VERSION);

    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        db.createObjectStore(STORE_NAME, { keyPath: "id" });
      }
    };

    request.onsuccess = () => resolve(request.result);
    request.onerror = () =>
      reject(request.error ?? new Error("Could not open offline recording storage."));
  });
}

async function withStore<T>(
  mode: IDBTransactionMode,
  callback: (store: IDBObjectStore) => IDBRequest<T> | void,
): Promise<T | undefined> {
  const db = await openDatabase();

  return new Promise((resolve, reject) => {
    const transaction = db.transaction(STORE_NAME, mode);
    const store = transaction.objectStore(STORE_NAME);
    const request = callback(store);
    let result: T | undefined;

    if (request) {
      request.onsuccess = () => {
        result = request.result;
      };
      request.onerror = () =>
        reject(request.error ?? new Error("Offline recording storage request failed."));
    }

    transaction.oncomplete = () => {
      db.close();
      resolve(result);
    };
    transaction.onerror = () => {
      db.close();
      reject(transaction.error ?? new Error("Offline recording storage transaction failed."));
    };
    transaction.onabort = () => {
      db.close();
      reject(transaction.error ?? new Error("Offline recording storage transaction was aborted."));
    };
  });
}

export async function saveOfflineLectureUpload(upload: OfflineLectureUpload): Promise<void> {
  await withStore("readwrite", (store) => store.put(upload));
}

export async function deleteOfflineLectureUpload(id: string): Promise<void> {
  await withStore("readwrite", (store) => store.delete(id));
}

export async function listOfflineLectureUploads(): Promise<OfflineLectureUpload[]> {
  const uploads = await withStore<OfflineLectureUpload[]>("readonly", (store) => store.getAll());

  return (uploads ?? []).sort(
    (a, b) => new Date(a.createdAt).getTime() - new Date(b.createdAt).getTime(),
  );
}
