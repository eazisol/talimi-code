/**
 * E2E-only Vite wrapper. Reuses the app's frontend/vite.config.ts unchanged and only moves
 * Vite's dependency cache out of frontend/node_modules/.vite, so parallel runs (or a worktree whose
 * node_modules is shared) never rewrite another checkout's cache.
 *
 *   cd frontend && node node_modules/vite/bin/vite.js dev --config ../e2e/vite.e2e.config.ts --port 8380 --strictPort
 *
 * It must be started with frontend/ as the working directory (Vite's project root).
 */
import os from "node:os";
import path from "node:path";
import type { ConfigEnv, UserConfig } from "vite";
import baseConfig from "../frontend/vite.config.ts";

// Outside the repo so neither git nor `eslint` ever sees the pre-bundled deps.
const cacheDir =
  process.env.E2E_VITE_CACHE_DIR ??
  path.join(os.tmpdir(), "talimi-e2e-vite-cache");

export default async (env: ConfigEnv): Promise<UserConfig> => {
  const base = (
    typeof baseConfig === "function" ? await baseConfig(env) : await baseConfig
  ) as UserConfig;
  return { ...base, cacheDir };
};
