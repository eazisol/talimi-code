const MOBILE_APP_STORAGE_KEY = "talimi.mobileApp";

type CapacitorWindow = Window & {
  Capacitor?: {
    getPlatform?: () => string;
    isNativePlatform?: () => boolean;
  };
};

function hasStoredMobileAppMarker() {
  try {
    return window.localStorage.getItem(MOBILE_APP_STORAGE_KEY) === "1";
  } catch {
    return false;
  }
}

export function isTalimiMobileApp() {
  if (typeof window === "undefined") return false;
  if (new URLSearchParams(window.location.search).get("talimi_app") === "1") return true;
  const capacitor = (window as CapacitorWindow).Capacitor;
  if (typeof capacitor?.isNativePlatform === "function" && capacitor.isNativePlatform())
    return true;
  if (typeof capacitor?.getPlatform === "function" && capacitor.getPlatform() !== "web")
    return true;
  return hasStoredMobileAppMarker();
}

export function rememberTalimiMobileApp() {
  if (typeof window === "undefined") return;
  try {
    window.localStorage.setItem(MOBILE_APP_STORAGE_KEY, "1");
  } catch {
    // Storage can be unavailable in restricted webviews; Capacitor detection still covers native.
  }
}
