// @lovable.dev/vite-tanstack-config bundles the build wiring for TanStack Start, so do NOT add
// these manually or the app will break with duplicate plugins:
//   - tanstackStart, viteReact, tailwindcss, tsConfigPaths, nitro (build-only), VITE_* env
//     injection, the @ path alias and React/TanStack dedupe.
// Pass additional config via defineConfig({ vite: { ... }, etc... }) if needed.
//
// The Nitro deployment target is chosen at build time: Vercel is auto-detected (`VERCEL=1`),
// `NITRO_PRESET=node-server` gives a self-hosted Node server (`npm run build:node`), and the
// fallback preset is cloudflare-module.
import { defineConfig } from "@lovable.dev/vite-tanstack-config";

export default defineConfig({
  tanstackStart: {
    // Redirect TanStack Start's bundled server entry to src/server.ts (our SSR error wrapper).
    // nitro/vite builds from this
    server: { entry: "server" },
  },
});
