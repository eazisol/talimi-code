import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { API_BASE_URL, getAuthToken } from "@/lib/api";

declare global {
  interface Window {
    Pusher?: typeof Pusher;
  }
}

export type SocketStatus = "unavailable" | "connecting" | "subscribed" | "error" | "timeout";

let echo: Echo<"reverb"> | null = null;
let lastToken: string | null = null;

function envString(name: string) {
  const value = import.meta.env[name];
  return typeof value === "string" && value.trim() ? value.trim() : "";
}

function envPort(name: string, fallback: number) {
  const value = Number(envString(name));
  return Number.isFinite(value) && value > 0 ? value : fallback;
}

function apiOriginHost() {
  try {
    return new URL(API_BASE_URL).hostname;
  } catch {
    return "localhost";
  }
}

function normalizeHost(host: string) {
  if (!host) return apiOriginHost();

  try {
    return new URL(host).hostname;
  } catch {
    return (
      host
        .replace(/^wss?:\/\//, "")
        .replace(/^https?:\/\//, "")
        .split("/")[0]
        .split(":")[0] || apiOriginHost()
    );
  }
}

export function getRealtimeConnection() {
  if (typeof window === "undefined") return null;

  const token = getAuthToken();
  const key = envString("VITE_REVERB_APP_KEY");
  if (!token || !key) return null;

  if (echo && lastToken === token) return echo;

  echo?.disconnect();
  window.Pusher = Pusher;
  lastToken = token;

  const scheme = envString("VITE_REVERB_SCHEME") || (import.meta.env.DEV ? "http" : "https");
  const forceTLS = scheme === "https";

  echo = new Echo({
    broadcaster: "reverb",
    key,
    wsHost: normalizeHost(
      envString("VITE_REVERB_HOST") || (import.meta.env.DEV ? "127.0.0.1" : ""),
    ),
    wsPort: envPort("VITE_REVERB_PORT", forceTLS ? 443 : 8081),
    wssPort: envPort("VITE_REVERB_PORT", 443),
    forceTLS,
    // WebSocket only: xhr_polling must never count as realtime delivery (Admin Reverb functional test + chat).
    enabledTransports: ["ws", "wss"],
    authEndpoint: `${API_BASE_URL}/broadcasting/auth`,
    auth: {
      headers: {
        Accept: "application/json",
        Authorization: `Bearer ${token}`,
      },
    },
  });

  return echo;
}
