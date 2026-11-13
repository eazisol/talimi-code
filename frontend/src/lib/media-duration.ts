/**
 * Reads a media file's length in the browser without uploading it.
 *
 * Resolves to null when the browser cannot decode the container or the file
 * reports no finite duration (browser-recorded WebM often does). Callers treat
 * null as "unknown" and let the server measure it instead.
 */
export function readMediaDurationSeconds(file: File, timeoutMs = 15000): Promise<number | null> {
  if (typeof document === "undefined") return Promise.resolve(null);

  return new Promise((resolve) => {
    const element = document.createElement(isVideoFile(file) ? "video" : "audio");
    const url = URL.createObjectURL(file);
    let settled = false;

    const finish = (value: number | null) => {
      if (settled) return;
      settled = true;
      window.clearTimeout(timer);
      element.removeAttribute("src");
      element.load();
      URL.revokeObjectURL(url);
      resolve(value);
    };

    const timer = window.setTimeout(() => finish(null), timeoutMs);

    element.preload = "metadata";
    element.muted = true;
    element.onloadedmetadata = () => {
      const duration = element.duration;
      if (Number.isFinite(duration) && duration > 0) {
        finish(Math.ceil(duration));
        return;
      }
      // Some containers only report a length after a seek to the end.
      element.currentTime = Number.MAX_SAFE_INTEGER;
      element.ontimeupdate = () => {
        element.ontimeupdate = null;
        finish(
          Number.isFinite(element.duration) && element.duration > 0
            ? Math.ceil(element.duration)
            : null,
        );
      };
    };
    element.onerror = () => finish(null);
    element.src = url;
  });
}

/**
 * Video means a video MIME type, a video-only extension, or an mp4/webm the
 * browser did not label as audio (audio/webm recordings stay audio).
 */
export function isVideoFile(file: File) {
  if (file.type.startsWith("video/")) return true;
  if (file.type.startsWith("audio/")) return false;
  const extension = file.name.split(".").pop()?.toLowerCase() ?? "";
  return ["mov", "m4v", "mp4", "webm"].includes(extension);
}
