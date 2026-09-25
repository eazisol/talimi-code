// @lovable.dev/vite-tanstack-config already includes the following — do NOT add them manually
// or the app will break with duplicate plugins:
//   - tanstackStart, viteReact, tailwindcss, tsConfigPaths, nitro (build-only using cloudflare as a default target),
//     componentTagger (dev-only), VITE_* env injection, @ path alias, React/TanStack dedupe,
//     error logger plugins, and sandbox detection (port/host/strictPort).
// You can pass additional config via defineConfig({ vite: { ... }, etc... }) if needed.
import { defineConfig } from "@lovable.dev/vite-tanstack-config";

/**
 * Lovable MCP is an editor/design integration, not required to run Talimi.
 * Enabling it by default breaks Windows `vite dev` / `vite build` because
 * @lovable.dev/mcp-js rejects mixed C:/ vs C:\ path forms.
 *
 * Opt in explicitly:
 *   ENABLE_LOVABLE_MCP=true npm run dev
 *   ENABLE_LOVABLE_MCP=true npm run build
 */
const enableLovableMcp =
  process.env.ENABLE_LOVABLE_MCP === "true" || process.env.ENABLE_LOVABLE_MCP === "1";

const lovableMcpPlugins = enableLovableMcp
  ? [await import("@lovable.dev/mcp-js/stacks/tanstack/vite").then((m) => m.mcpPlugin())]
  : [];

export default defineConfig({
  tanstackStart: {
    // Redirect TanStack Start's bundled server entry to src/server.ts (our SSR error wrapper).
    // nitro/vite builds from this
    server: { entry: "server" },
  },
  vite: {
    plugins: lovableMcpPlugins,
  },
});
