import { API_BASE_URL, apiRequest } from "@/lib/api";
import { isTalimiMobileApp } from "@/lib/mobile-app";

export type GoogleAuthResult = {
  token: string;
  user: { role?: "student" | "mentor" | "admin" } & Record<string, unknown>;
  is_new: boolean;
  needs_onboarding: boolean;
};

/** What Google told us about someone who has no Talimi account yet. */
export type GoogleSignupPrefill = {
  code: string;
  email: string;
  name: string;
  avatar?: string | null;
};

/** Either a ready session (existing account) or a registration to complete. */
export type GoogleSignInOutcome =
  ({ kind: "session" } & GoogleAuthResult) | ({ kind: "signup" } & GoogleSignupPrefill);

export type DriveFile = {
  id: string;
  name: string;
  kind: "doc" | "sheet" | "slide" | "pdf" | "image" | "folder" | "file";
  mime: string | null;
  size: number | null;
  modified_at: string | null;
  owner: string;
  web_view_link: string | null;
};

const POPUP_FEATURES = "width=520,height=680,menubar=no,toolbar=no";

type PopupOutcome = { code?: string; connected?: string; signup?: string };

async function openNativeGoogleAuth(url: string): Promise<never> {
  try {
    const { Browser } = await import("@capacitor/browser");
    await Browser.open({ url, windowName: "_self" });
  } catch {
    window.location.assign(url);
  }

  return new Promise<never>(() => {});
}

export function exchangeGoogleCode(code: string): Promise<GoogleAuthResult> {
  return apiRequest<GoogleAuthResult>("/auth/google/exchange", {
    method: "POST",
    auth: false,
    body: { code },
  });
}

/** Attaches a parked Drive/Calendar Google grant to the signed-in user. */
export function confirmGoogleLink(
  code: string,
): Promise<{ connected: "drive" | "calendar"; message: string }> {
  return apiRequest<{ connected: "drive" | "calendar"; message: string }>(
    "/auth/google/confirm-link",
    {
      method: "POST",
      body: { code },
    },
  );
}

/** Name and email Google supplied for a pending registration. */
export async function fetchGoogleSignupPrefill(code: string): Promise<GoogleSignupPrefill> {
  const prefill = await apiRequest<{ email: string; name: string; avatar?: string | null }>(
    `/auth/google/signup?code=${encodeURIComponent(code)}`,
    { auth: false },
  );
  return { code, ...prefill };
}

/** Creates the account for a pending Google registration and returns a session. */
export function completeGoogleSignup(body: {
  code: string;
  name: string;
  role: "student" | "mentor";
  phone?: string;
  locale?: string;
  age_confirmed: boolean;
}): Promise<GoogleAuthResult> {
  return apiRequest<GoogleAuthResult>("/auth/google/signup", { method: "POST", auth: false, body });
}

function waitForPopup(popup: Window): Promise<PopupOutcome> {
  return new Promise((resolve, reject) => {
    const poll = window.setInterval(() => {
      if (!popup.closed) return;
      cleanup();
      reject(new Error("The Google window was closed before finishing."));
    }, 500);
    const cleanup = () => {
      window.removeEventListener("message", onMessage);
      window.clearInterval(poll);
    };
    const onMessage = (event: MessageEvent) => {
      if (event.origin !== window.location.origin) return;
      const data = event.data as {
        type?: string;
        code?: string;
        connected?: string;
        signup?: string;
        error?: string;
      } | null;
      if (!data || data.type !== "talimi:google-oauth") return;
      cleanup();
      popup.close();
      if (data.error) reject(new Error(data.error));
      else resolve({ code: data.code, connected: data.connected, signup: data.signup });
    };
    window.addEventListener("message", onMessage);
  });
}

/**
 * Opens Google sign-in in a popup. Resolves with a Talimi session for an existing
 * account, or with registration prefill when the Google account is new to Talimi.
 */
export async function signInWithGoogle(): Promise<GoogleSignInOutcome> {
  if (isTalimiMobileApp()) {
    return openNativeGoogleAuth(`${API_BASE_URL}/auth/google/redirect?follow=1&mobile=1`);
  }

  const popup = window.open(
    `${API_BASE_URL}/auth/google/redirect?follow=1`,
    "talimi-google",
    POPUP_FEATURES,
  );
  if (!popup) throw new Error("Popup blocked. Allow popups for Talimi and try again.");

  const { code, signup } = await waitForPopup(popup);
  if (signup) return { kind: "signup", ...(await fetchGoogleSignupPrefill(signup)) };
  if (!code) throw new Error("Google sign-in did not complete.");

  return { kind: "session", ...(await exchangeGoogleCode(code)) };
}

/** Asks the signed-in student to grant Google Drive access. */
export async function connectGoogleDrive(): Promise<void> {
  if (isTalimiMobileApp()) {
    const { authorization_url } = await apiRequest<{ authorization_url: string }>(
      "/auth/google/drive-url",
      {
        method: "POST",
        body: { mobile: true },
      },
    );
    return openNativeGoogleAuth(authorization_url);
  }

  const popup = window.open("", "talimi-google-drive", POPUP_FEATURES);
  if (!popup) throw new Error("Popup blocked. Allow popups for Talimi and try again.");

  try {
    const { authorization_url } = await apiRequest<{ authorization_url: string }>(
      "/auth/google/drive-url",
      {
        method: "POST",
      },
    );
    const finished = waitForPopup(popup);
    popup.location.href = authorization_url;
    await finished;
  } catch (error) {
    popup.close();
    throw error;
  }
}

/** Asks the signed-in user to grant Google Calendar access. */
export async function connectGoogleCalendar(): Promise<void> {
  if (isTalimiMobileApp()) {
    const { authorization_url } = await apiRequest<{ authorization_url: string }>(
      "/auth/google/calendar-url",
      {
        method: "POST",
        body: { mobile: true },
      },
    );
    return openNativeGoogleAuth(authorization_url);
  }

  const popup = window.open("", "talimi-google-calendar", POPUP_FEATURES);
  if (!popup) throw new Error("Popup blocked. Allow popups for Talimi and try again.");

  try {
    const { authorization_url } = await apiRequest<{ authorization_url: string }>(
      "/auth/google/calendar-url",
      {
        method: "POST",
      },
    );
    const finished = waitForPopup(popup);
    popup.location.href = authorization_url;
    await finished;
  } catch (error) {
    popup.close();
    throw error;
  }
}

export type CalendarStatus = {
  connected: boolean;
  email: string | null;
  last_synced_at: string | null;
  window: {
    months_behind: number;
    months_ahead: number;
    start: string;
    end: string;
  };
  synced_events: number;
  busy_blocks: number;
};

export type CalendarSyncResult = {
  message: string;
  /** `queued` means the run was time-boxed and the rest finishes in the background. */
  result: { pushed: number; removed: number; skipped: number; busy: number; queued: boolean };
  last_synced_at: string | null;
};

export type CalendarItem = {
  id: string;
  /** `event` is one the student added here; `session` a booking; `google` an imported busy time. */
  source: "session" | "google" | "event";
  title: string;
  starts_at: string;
  ends_at: string;
  is_all_day: boolean;
  status: string;
  session_type: "zoom" | "chat" | null;
  counterpart_name: string | null;
  /** Present on `event` rows only. */
  event_id?: number;
  location?: string | null;
  description?: string | null;
  synced_to_google?: boolean;
};

export type CalendarEventInput = {
  title: string;
  starts_at: string;
  ends_at: string;
  is_all_day?: boolean;
  location?: string | null;
  description?: string | null;
};

export type CalendarEventDto = {
  id: number;
  title: string;
  description: string | null;
  location: string | null;
  starts_at: string;
  ends_at: string;
  is_all_day: boolean;
  synced_to_google: boolean;
};

/** Writes report a `google_warning` when the row saved but the Google push did not. */
export type CalendarEventResult = { event: CalendarEventDto; google_warning?: string };

export const calendarApi = {
  status: () => apiRequest<CalendarStatus>("/calendar/status"),
  items: (start: string, end: string) => {
    const search = new URLSearchParams({ start, end });
    return apiRequest<CalendarItem[]>(`/calendar/items?${search.toString()}`);
  },
  sync: () => apiRequest<CalendarSyncResult>("/calendar/sync", { method: "POST" }),
  createEvent: (body: CalendarEventInput) =>
    apiRequest<CalendarEventResult>("/calendar/events", { method: "POST", body }),
  updateEvent: (id: number, body: CalendarEventInput) =>
    apiRequest<CalendarEventResult>(`/calendar/events/${id}`, { method: "PUT", body }),
  deleteEvent: (id: number) =>
    apiRequest<{ message: string; google_warning?: string }>(`/calendar/events/${id}`, {
      method: "DELETE",
    }),
  disconnect: () => apiRequest<{ message: string }>("/calendar/disconnect", { method: "DELETE" }),
};

export type DriveStatus = {
  connected: boolean;
  email: string | null;
  /** When false, POST /drive/import returns 503 DRIVE_IMPORT_DISABLED. */
  import_enabled: boolean;
};

export type DriveImportResult = {
  message: string;
  lecture: { id: number } & Record<string, unknown>;
};

export const driveApi = {
  status: () => apiRequest<DriveStatus>("/drive/status"),
  files: (search?: string) =>
    apiRequest<DriveFile[]>(`/drive/files${search ? `?search=${encodeURIComponent(search)}` : ""}`),
  /** One page of files plus the token for the next one (null on the last page). */
  page: (search?: string, pageToken?: string | null) => {
    const q = new URLSearchParams({ paged: "1" });
    if (search) q.set("search", search);
    if (pageToken) q.set("page_token", pageToken);
    return apiRequest<{ files: DriveFile[]; next_page_token: string | null }>(
      `/drive/files?${q.toString()}`,
    );
  },
  import: (fileId: string, extras?: { title?: string }) =>
    apiRequest<DriveImportResult>("/drive/import", {
      method: "POST",
      body: { file_id: fileId, ...extras },
    }),
  disconnect: () => apiRequest<{ message: string }>("/drive/disconnect", { method: "DELETE" }),
};
