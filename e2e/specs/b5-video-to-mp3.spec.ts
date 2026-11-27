// e2e-phase: base
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import type { BrowserContext, Page } from "@playwright/test";
import { recordSections } from "../../frontend/src/lib/i18n/record";
import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";

/**
 * Feature #16: REAL browser video -> MP3 conversion (ffmpeg.wasm, not mocked).
 *
 * The converter downloads its ~30 MB core from cdn.jsdelivr.net the first time, so these tests need
 * internet access and are skipped when the CDN cannot be reached. The test video is generated in the
 * browser itself (canvas + a 440 Hz tone recorded with MediaRecorder), so a genuine WebM with an
 * audio track goes through the real conversion. Nothing is uploaded to the API; no AI is called.
 */
const R = recordSections.en.record;
const CORE = "https://cdn.jsdelivr.net/npm/@ffmpeg/core@0.12.10/dist/esm/ffmpeg-core.js";

test.describe.configure({ mode: "serial" });
test.setTimeout(300_000);

let cdnUp = false;
test.beforeAll(async () => {
  try {
    cdnUp = (await fetch(CORE, { method: "HEAD", signal: AbortSignal.timeout(15_000) })).ok;
  } catch {
    cdnUp = false;
  }
});
test.beforeEach(() => test.skip(!cdnUp, "needs internet access to cdn.jsdelivr.net (ffmpeg core)"));

const tmpFiles: string[] = [];
function tmp(name: string, data: Buffer | null, size = 0) {
  const file = path.join(os.tmpdir(), `talimi-v2m-${process.pid}-${name}`);
  if (data) fs.writeFileSync(file, data);
  else fs.closeSync(fs.openSync(file, "w")), fs.truncateSync(file, size);
  tmpFiles.push(file);
  return file;
}
test.afterAll(() => tmpFiles.forEach((f) => fs.rmSync(f, { force: true })));

/** Records a real WebM in a scratch page: moving canvas, optionally with a 440 Hz tone. */
async function makeWebm(context: BrowserContext, audio: boolean, ms: number) {
  const page = await context.newPage();
  await page.goto("about:blank");
  await page.mouse.click(5, 5); // user activation so the AudioContext may start
  const base64 = await page.evaluate(
    async ({ audio, ms }) => {
      const canvas = document.createElement("canvas");
      canvas.width = 160;
      canvas.height = 120;
      const ctx2d = canvas.getContext("2d")!;
      const stream = canvas.captureStream(15);
      if (audio) {
        const ac = new AudioContext();
        await ac.resume();
        const osc = ac.createOscillator();
        osc.frequency.value = 440;
        const dest = ac.createMediaStreamDestination();
        osc.connect(dest);
        osc.start();
        dest.stream.getAudioTracks().forEach((t) => stream.addTrack(t));
      }
      const rec = new MediaRecorder(stream, {
        mimeType: audio ? "video/webm;codecs=vp8,opus" : "video/webm;codecs=vp8",
      });
      const chunks: Blob[] = [];
      rec.ondataavailable = (e) => chunks.push(e.data);
      const stopped = new Promise((r) => (rec.onstop = r));
      let i = 0;
      const timer = setInterval(() => {
        ctx2d.fillStyle = `hsl(${(i++ * 25) % 360},80%,50%)`;
        ctx2d.fillRect(0, 0, 160, 120);
      }, 60);
      rec.start(250);
      await new Promise((r) => setTimeout(r, ms));
      rec.stop();
      await stopped;
      clearInterval(timer);
      const bytes = new Uint8Array(await new Blob(chunks).arrayBuffer());
      let bin = "";
      for (let i = 0; i < bytes.length; i += 0x8000)
        bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
      return btoa(bin);
    },
    { audio, ms },
  );
  await page.close();
  return Buffer.from(base64, "base64");
}

/** 8 kHz 8-bit mono WAV of a tone: a long, real audio stream for the cancel-while-converting test. */
function longTone(seconds: number) {
  const rate = 8000;
  const data = Buffer.alloc(rate * seconds);
  for (let i = 0; i < data.length; i++) data[i] = 128 + Math.round(60 * Math.sin((2 * Math.PI * 440 * i) / rate));
  const h = Buffer.alloc(44);
  h.write("RIFF", 0);
  h.writeUInt32LE(36 + data.length, 4);
  h.write("WAVEfmt ", 8);
  h.writeUInt32LE(16, 16);
  h.writeUInt16LE(1, 20);
  h.writeUInt16LE(1, 22);
  h.writeUInt32LE(rate, 24);
  h.writeUInt32LE(rate, 28);
  h.writeUInt16LE(1, 32);
  h.writeUInt16LE(8, 34);
  h.write("data", 36);
  h.writeUInt32LE(data.length, 40);
  return Buffer.concat([h, data]);
}

/** A student on /record with a hook that keeps every audio/mpeg blob the page turns into an object URL. */
async function openRecordPage(page: Page, request: Parameters<typeof registerUser>[0]) {
  await page.addInitScript(() => {
    const w = window as unknown as { __mp3: Blob[] };
    w.__mp3 = [];
    const orig = URL.createObjectURL.bind(URL);
    URL.createObjectURL = (obj: Blob | MediaSource) => {
      if (obj instanceof Blob && obj.type === "audio/mpeg") w.__mp3.push(obj);
      return orig(obj);
    };
  });
  const user = await registerUser(request, "V2M");
  await signInWithToken(page, user.token);
  await gotoApp(page, "/record");
  return page.locator('input[type="file"]').first();
}

const toast = (page: Page, text: string | RegExp) =>
  page.locator("[data-sonner-toast]").filter({ hasText: text });

test("a real WebM video is converted to a playable MP3 (ffmpeg.wasm, no mock)", async ({
  page,
  request,
  context,
}) => {
  const webm = await makeWebm(context, true, 3000);
  expect(webm.length).toBeGreaterThan(2000);
  const input = await openRecordPage(page, request);

  await input.setInputFiles({ name: "lecture-video.webm", mimeType: "video/webm", buffer: webm });
  await expect(page.getByText(R.convLoading)).toBeVisible(); // the converter is loading/running
  await expect(page.getByText("lecture-video.mp3")).toBeVisible({ timeout: 240_000 });
  await expect(page.getByText(R.convLoading)).toHaveCount(0);
  await expect(page.getByRole("button", { name: R.cancel })).toHaveCount(0);
  await expect(toast(page, /Audio extracted from lecture-video\.webm/)).toBeVisible();

  const result = await page.evaluate(async () => {
    const blobs = (window as unknown as { __mp3: Blob[] }).__mp3;
    const blob = blobs[blobs.length - 1];
    const buffer = await blob.arrayBuffer();
    const head = Array.from(new Uint8Array(buffer.slice(0, 3)));
    const decoded = await new AudioContext().decodeAudioData(buffer.slice(0)); // real MP3 decode
    const samples = decoded.getChannelData(0);
    let sum = 0;
    for (let i = 0; i < samples.length; i++) sum += samples[i] * samples[i];
    const audio = new Audio(URL.createObjectURL(blob));
    await new Promise<void>((resolve, reject) => {
      audio.onloadedmetadata = () => resolve();
      audio.onerror = () => reject(new Error("audio element cannot load the MP3"));
    });
    return {
      type: blob.type,
      size: blob.size,
      head,
      seconds: decoded.duration,
      rms: Math.sqrt(sum / samples.length),
      rate: decoded.sampleRate,
      channels: decoded.numberOfChannels,
    };
  });
  // MP3 frame sync (0xFF 0xE0+) or an ID3 tag, mono, a few seconds long, with real (non-silent) audio.
  expect(result.type).toBe("audio/mpeg");
  expect(result.size).toBeGreaterThan(1000);
  expect(result.head[0] === 0x49 || result.head[0] === 0xff).toBe(true);
  expect(result.channels).toBe(1);
  expect(result.seconds).toBeGreaterThan(1.5);
  expect(result.seconds).toBeLessThan(6);
  expect(result.rms).toBeGreaterThan(0.01);
  // The converted file is what gets uploaded, so it must be under the 65 MB cap (it is tiny here).
  expect(result.size).toBeLessThan(65 * 1024 * 1024);
  // The submit button is usable once the MP3 is ready.
  await expect(page.getByRole("button", { name: R.transcribeSummarize })).toBeEnabled();
});

test("size validation: a file over the 150 MB upload limit is rejected before any conversion", async ({
  page,
  request,
}) => {
  const input = await openRecordPage(page, request);
  const big = tmp("big.mp4", null, 150 * 1024 * 1024 + 1);
  await input.setInputFiles(big);
  await expect(toast(page, /exceeds the .* limit/)).toBeVisible();
  await expect(page.getByText(R.convLoading)).toHaveCount(0);
  await expect(page.getByText(/ready to process/)).toHaveCount(0);
});

test("conversion errors: a corrupt video and a video without sound show an error and the page recovers", async ({
  page,
  request,
  context,
}) => {
  const input = await openRecordPage(page, request);

  await input.setInputFiles({
    name: "broken.mp4",
    mimeType: "video/mp4",
    buffer: Buffer.from("this is not a video, just text pretending to be an mp4 file ".repeat(50)),
  });
  await expect(toast(page, /Could not extract audio|no audio/i)).toBeVisible({ timeout: 240_000 });
  await expect(page.getByText(R.convLoading)).toHaveCount(0);
  await expect(page.getByText(/ready to process/)).toHaveCount(0);

  const silent = await makeWebm(context, false, 1500);
  await input.setInputFiles({ name: "silent.webm", mimeType: "video/webm", buffer: silent });
  await expect(toast(page, /Could not extract audio|no audio/i).last()).toBeVisible({
    timeout: 120_000,
  });
  await expect(page.getByText(/ready to process/)).toHaveCount(0);

  // After two failures the converter still works.
  const ok = await makeWebm(context, true, 2000);
  await input.setInputFiles({ name: "after-errors.webm", mimeType: "video/webm", buffer: ok });
  await expect(page.getByText("after-errors.mp3")).toBeVisible({ timeout: 120_000 });
});

test("cancel while the converter is still loading, then convert again", async ({
  page,
  request,
  context,
}) => {
  const webm = await makeWebm(context, true, 2000);
  // Hold the CDN download for 8 s so the "loading" phase is long enough to cancel in.
  await page.route(/cdn\.jsdelivr\.net\/npm\/@ffmpeg\/core/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue();
  });
  const input = await openRecordPage(page, request);
  // A long file, so a conversion that wrongly keeps running after the cancel would hog the converter.
  await input.setInputFiles({ name: "cancel-load.mp4", mimeType: "video/mp4", buffer: longTone(30 * 60) });
  await expect(page.getByText(R.convLoading)).toBeVisible();
  await page.getByRole("button", { name: R.cancel }).click();
  await expect(toast(page, R.conversionCancelled)).toBeVisible();
  await expect(page.getByText(R.convLoading)).toHaveCount(0);
  await page.waitForTimeout(12_000); // let the late core download finish: it must not produce a file
  await expect(page.getByText(/ready to process/)).toHaveCount(0);
  await expect(page.getByText("cancel-load.mp3")).toHaveCount(0);

  // the held request may still be pending: don't let its late continue() fail the test
  await page.unroute(/cdn\.jsdelivr\.net\/npm\/@ffmpeg\/core/, { behavior: "ignoreErrors" });
  await input.setInputFiles({ name: "again.webm", mimeType: "video/webm", buffer: webm });
  await expect(page.getByText("again.mp3")).toBeVisible({ timeout: 90_000 }); // not queued behind the cancelled job
});

test("cancel in the middle of a long conversion stops it, and the next conversion works", async ({
  page,
  request,
  context,
}) => {
  const input = await openRecordPage(page, request);
  // Warm the converter first so the cancel below really lands on the converting phase.
  const small = await makeWebm(context, true, 1500);
  await input.setInputFiles({ name: "warm.webm", mimeType: "video/webm", buffer: small });
  await expect(page.getByText("warm.mp3")).toBeVisible({ timeout: 240_000 });
  await page.getByRole("button", { name: R.removeFile }).click();

  // 30 minutes of real audio inside an .mp4-labelled file: long enough to be cancelled mid-way.
  await input.setInputFiles({
    name: "long.mp4",
    mimeType: "video/mp4",
    buffer: longTone(30 * 60),
  });
  await expect(page.getByText(/Extracting audio/)).toBeVisible({ timeout: 60_000 });
  await page.getByRole("button", { name: R.cancel }).click();
  await expect(toast(page, R.conversionCancelled)).toBeVisible();
  await expect(page.getByText(/Extracting audio|Finishing the MP3/)).toHaveCount(0);
  await page.waitForTimeout(3000);
  await expect(page.getByText("long.mp3")).toHaveCount(0);
  await expect(page.getByText(/ready to process/)).toHaveCount(0);

  // A fresh converter is loaded after the cancel and converts normally.
  await input.setInputFiles({ name: "next.webm", mimeType: "video/webm", buffer: small });
  await expect(page.getByText("next.mp3")).toBeVisible({ timeout: 240_000 });
});
