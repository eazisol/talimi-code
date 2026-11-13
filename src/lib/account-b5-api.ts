import { useEffect, useState } from "react";
import { API_BASE_URL, ApiError, apiRequest, getAuthToken } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { currentLang } from "@/lib/i18n-lang";
import { tx } from "@/lib/i18n-app";
import { accountB5 } from "@/lib/i18n/account-b5";

export type StudentVerificationDto = {
  id: number;
  status: "pending" | "approved" | "rejected";
  rejection_reason: string | null;
  submitted_at: string | null;
  reviewed_at: string | null;
};

export const accountB5Api = {
  verification: () => apiRequest<StudentVerificationDto | null>("/student/verification"),
  submitVerification: (file: File) => {
    const body = new FormData();
    body.append("proof", file);
    return apiRequest<StudentVerificationDto>("/student/verification", { method: "POST", body });
  },
};

export const AVATAR_TYPES = ["image/png", "image/jpeg", "image/webp"];
export const AVATAR_MAX_BYTES = 2 * 1024 * 1024;
export const PROOF_TYPES = ["application/pdf", "image/png", "image/jpeg", "image/webp"];
export const PROOF_MAX_BYTES = 10 * 1024 * 1024;

/**
 * Message for a failed credential request. The shared API client labels EVERY 429 as the AI
 * "question generator is cooling down", which is wrong on the login / reset forms.
 */
export function credentialErrorMessage(cause: unknown, fallback: string) {
  if (cause instanceof ApiError) {
    if (cause.status === 429) {
      const seconds = cause.retryAfter ?? 60;
      return accountB5[currentLang()].tooManyAttempts.replace("{seconds}", String(seconds));
    }
    return tx(cause.message);
  }
  return fallback;
}

/**
 * The avatar endpoint needs the bearer token, so an <img src> cannot load it. Fetch it as a blob
 * and expose an object URL (null while loading, when absent, or on error).
 */
export function useAvatarObjectUrl(avatarUrl: string | null | undefined, preview?: File | null) {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    let revoked: string | null = null;
    let cancelled = false;
    if (preview) {
      revoked = URL.createObjectURL(preview);
      setUrl(revoked);
      return () => {
        if (revoked) URL.revokeObjectURL(revoked);
      };
    }
    setUrl(null);
    const token = getAuthToken();
    if (!avatarUrl || !token) return;
    const target = avatarUrl.startsWith("http") ? avatarUrl : `${API_BASE_URL}/profile/avatar`;
    fetch(target, { headers: { Authorization: `Bearer ${token}`, Accept: "image/*" } })
      .then((response) => (response.ok ? response.blob() : null))
      .then((blob) => {
        if (!blob || cancelled) return;
        revoked = URL.createObjectURL(blob);
        setUrl(revoked);
      })
      .catch(() => undefined);
    return () => {
      cancelled = true;
      if (revoked) URL.revokeObjectURL(revoked);
    };
  }, [avatarUrl, preview]);
  return url;
}

export function useAccountB5() {
  const { lang } = useI18n();
  return accountB5[lang];
}
