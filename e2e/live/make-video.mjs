// Builds a REAL video with speech (webm: VP8 + Opus) from a SAPI-generated WAV, using the browser's own MediaRecorder.
// No download, no external tool: Playwright's Chromium plays the WAV into a MediaStream and records it with a moving canvas.
import { readFileSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const pwDir = process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright";
const { chromium } = require(pwDir);

const wav = readFileSync(path.join(here, ".work", process.argv[2] ?? "lec4.wav"));
const browser = await chromium.launch({ headless: true, args: ["--autoplay-policy=no-user-gesture-required"] });
const page = await browser.newPage();
await page.setContent("<canvas id=c width=320 height=180></canvas>");
const b64 = await page.evaluate(async (wavB64) => {
  const bytes = Uint8Array.from(atob(wavB64), (c) => c.charCodeAt(0));
  const ctx = new AudioContext();
  const audio = await ctx.decodeAudioData(bytes.buffer);
  const dest = ctx.createMediaStreamDestination();
  const src = ctx.createBufferSource();
  src.buffer = audio;
  src.connect(dest);
  const canvas = document.getElementById("c");
  const g = canvas.getContext("2d");
  const stream = new MediaStream([...canvas.captureStream(15).getVideoTracks(), ...dest.stream.getAudioTracks()]);
  const rec = new MediaRecorder(stream, { mimeType: "video/webm;codecs=vp8,opus" });
  const chunks = [];
  rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
  const done = new Promise((r) => (rec.onstop = r));
  rec.start(500);
  src.start();
  let n = 0;
  const timer = setInterval(() => {
    g.fillStyle = `hsl(${(n * 6) % 360},60%,40%)`;
    g.fillRect(0, 0, 320, 180);
    g.fillStyle = "#fff";
    g.font = "20px sans-serif";
    g.fillText("Talimi QA lecture " + n, 20, 90);
    n++;
  }, 66);
  await new Promise((r) => setTimeout(r, audio.duration * 1000 + 600));
  clearInterval(timer);
  rec.stop();
  await done;
  const blob = new Blob(chunks, { type: "video/webm" });
  const buf = new Uint8Array(await blob.arrayBuffer());
  let s = "";
  for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode(...buf.subarray(i, i + 0x8000));
  return btoa(s);
}, wav.toString("base64"));
await browser.close();
const out = path.join(here, ".work", (process.argv[2] ?? "lec4.wav").replace(".wav", ".webm"));
writeFileSync(out, Buffer.from(b64, "base64"));
console.log("wrote", out, Buffer.from(b64, "base64").length, "bytes");
