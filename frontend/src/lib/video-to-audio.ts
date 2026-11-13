/**
 * Browser-side video → MP3 extraction with ffmpeg.wasm.
 *
 * The library and its ~30MB core are loaded on demand, only when a student
 * actually picks a video, so the normal upload path pays nothing for it. The
 * single-threaded core is used so no cross-origin-isolation headers are needed.
 */

export const MAX_CONVERTED_AUDIO_BYTES = 65 * 1024 * 1024;
export const MAX_CONVERTED_AUDIO_LABEL = "65 MB";

const CORE_VERSION = "0.12.10";
const CORE_BASE = `https://cdn.jsdelivr.net/npm/@ffmpeg/core@${CORE_VERSION}/dist/esm`;

// Mono speech at 48 kbps keeps a two-hour lecture around 43 MB, under the cap.
const AUDIO_ARGS = ["-vn", "-ac", "1", "-ar", "24000", "-c:a", "libmp3lame", "-b:a", "48k"];

export type ConversionProgress = {
  phase: "loading" | "converting" | "finishing";
  /** 0-100 within the current phase, when known. */
  percent: number | null;
};

type FFmpegInstance = InstanceType<typeof import("@ffmpeg/ffmpeg").FFmpeg>;

let instancePromise: Promise<FFmpegInstance> | null = null;

async function loadFfmpeg(
  onProgress: (progress: ConversionProgress) => void,
): Promise<FFmpegInstance> {
  if (!instancePromise) {
    instancePromise = (async () => {
      const [{ FFmpeg }, { toBlobURL }] = await Promise.all([
        import("@ffmpeg/ffmpeg"),
        import("@ffmpeg/util"),
      ]);
      const ffmpeg = new FFmpeg();
      await ffmpeg.load({
        coreURL: await toBlobURL(`${CORE_BASE}/ffmpeg-core.js`, "text/javascript"),
        wasmURL: await toBlobURL(`${CORE_BASE}/ffmpeg-core.wasm`, "application/wasm"),
      });
      return ffmpeg;
    })().catch((cause) => {
      instancePromise = null;
      throw cause;
    });
  }
  onProgress({ phase: "loading", percent: null });
  return instancePromise;
}

export class ConvertedAudioTooLargeError extends Error {
  constructor(public readonly bytes: number) {
    super(
      `The extracted audio is ${(bytes / 1024 / 1024).toFixed(0)} MB, over the ${MAX_CONVERTED_AUDIO_LABEL} limit. Please upload a shorter recording.`,
    );
    this.name = "ConvertedAudioTooLargeError";
  }
}

/** Extracts the audio track of a video file as MP3. Throws when it ends up over the cap. */
export async function convertVideoToMp3(
  file: File,
  onProgress: (progress: ConversionProgress) => void,
  signal?: AbortSignal,
): Promise<File> {
  const ffmpeg = await loadFfmpeg(onProgress);
  const { fetchFile } = await import("@ffmpeg/util");

  const extension = file.name.split(".").pop()?.toLowerCase() || "mp4";
  const inputName = `input.${extension}`;
  const outputName = "output.mp3";

  const handleProgress = ({ progress }: { progress: number }) => {
    onProgress({
      phase: "converting",
      percent: Math.max(0, Math.min(100, Math.round(progress * 100))),
    });
  };
  ffmpeg.on("progress", handleProgress);

  const abort = () => ffmpeg.terminate();
  signal?.addEventListener("abort", abort, { once: true });

  try {
    onProgress({ phase: "converting", percent: 0 });
    await ffmpeg.writeFile(inputName, await fetchFile(file));
    const code = await ffmpeg.exec(["-i", inputName, ...AUDIO_ARGS, outputName]);
    if (signal?.aborted) throw new DOMException("Conversion cancelled", "AbortError");
    if (code !== 0) throw new Error("Could not extract audio from this video.");

    onProgress({ phase: "finishing", percent: null });
    const data = await ffmpeg.readFile(outputName);
    // slice() copies into a plain ArrayBuffer, which File accepts (the wasm heap may be shared).
    const bytes = (
      data instanceof Uint8Array ? data : new TextEncoder().encode(String(data))
    ).slice();
    if (bytes.byteLength === 0) throw new Error("The video has no audio track.");
    if (bytes.byteLength > MAX_CONVERTED_AUDIO_BYTES)
      throw new ConvertedAudioTooLargeError(bytes.byteLength);

    const baseName = file.name.replace(/\.[^.]+$/, "") || "lecture";
    return new File([bytes], `${baseName}.mp3`, { type: "audio/mpeg", lastModified: Date.now() });
  } finally {
    ffmpeg.off("progress", handleProgress);
    signal?.removeEventListener("abort", abort);
    if (signal?.aborted) {
      // terminate() discards the worker; the next conversion loads a fresh one.
      instancePromise = null;
    } else {
      await Promise.allSettled([ffmpeg.deleteFile(inputName), ffmpeg.deleteFile(outputName)]);
    }
  }
}
