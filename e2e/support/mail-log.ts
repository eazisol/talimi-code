import { existsSync, readFileSync, statSync } from "node:fs";
import { MAIL_LOG } from "./env";

/** Byte offset of the end of the mail log, so a test only reads mail sent after this point. */
export function mailLogOffset(): number {
  return existsSync(MAIL_LOG) ? statSync(MAIL_LOG).size : 0;
}

function decodeQuotedPrintable(text: string) {
  return text
    .replace(/=\r?\n/g, "")
    .replace(/=([0-9A-F]{2})/g, (_, hex: string) => String.fromCharCode(parseInt(hex, 16)));
}

function decodeHtmlEntities(text: string) {
  return text.replace(/&amp;/g, "&").replace(/&#0?38;/g, "&");
}

/**
 * Finds the newest /reset-password link for `email` written to the Laravel log
 * (MAIL_MAILER=log) after `fromOffset`. Returns null if none is there yet.
 */
export function findResetLink(email: string, fromOffset: number): string | null {
  if (!existsSync(MAIL_LOG)) return null;
  const raw = readFileSync(MAIL_LOG).subarray(fromOffset).toString("utf8");
  // Laravel's log mailer normally writes the message as-is; only fall back to
  // quoted-printable decoding when that finds nothing (decoding unconditionally
  // would corrupt tokens such as "token=08...").
  return (
    linksFor(decodeHtmlEntities(raw), email) ??
    linksFor(decodeHtmlEntities(decodeQuotedPrintable(raw)), email)
  );
}

function linksFor(text: string, email: string): string | null {
  const links = text.match(/https?:\/\/[^\s"'<>()\]]+\/reset-password\?[^\s"'<>()\]]+/g) ?? [];
  const forEmail = links.filter((link) => {
    try {
      const params = new URL(link).searchParams;
      return (
        params.get("email")?.toLowerCase() === email.toLowerCase() &&
        /^[0-9a-f]{64}$/i.test(params.get("token") ?? "")
      );
    } catch {
      return false;
    }
  });
  return forEmail.at(-1) ?? null;
}
