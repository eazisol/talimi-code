import path from "node:path";
import process from "node:process";
import { fileURLToPath } from "node:url";

const e2eDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");

function trimSlash(value: string) {
  return value.replace(/\/+$/, "");
}

/** Frontend (Vite) origin the browser opens. */
export const BASE_URL = trimSlash(process.env.E2E_BASE_URL ?? "http://localhost:8380");

/** Laravel API base, including the /api/v1 prefix. Must match the VITE_API_BASE_URL the frontend was started with. */
export const API_URL = trimSlash(process.env.E2E_API_URL ?? "http://127.0.0.1:8300/api/v1");

export const API_ORIGIN = new URL(API_URL).origin;

/** Laravel log that receives mail when MAIL_MAILER=log (used to read password-reset links). */
export const MAIL_LOG =
  process.env.E2E_MAIL_LOG ??
  path.resolve(e2eDir, "..", "backend", "storage", "logs", "laravel.log");

/** Where screenshots are written (gitignored). */
export const ARTIFACTS_DIR = path.resolve(e2eDir, "artifacts");

export const FIXTURES_DIR = path.resolve(e2eDir, "fixtures");

/** Password used for every generated account (test data only). */
export const DEFAULT_PASSWORD = "E2e-Passw0rd!";
