/**
 * E2E-only Vite wrapper. Reuses the app's vite.config.ts unchanged and only moves
 * Vite's dependency cache out of node_modules/.vite, so a worktree whose
 * node_modules is a junction to another checkout never rewrites that checkout's cache.
 *
 *   node node_modules/vite/bin/vite.js dev --config e2e/vite.e2e.config.ts --port 8380 --strictPort
 */
import os from "node:os";
import path from "node:path";
import { mergeConfig, type ConfigEnv, type UserConfig } from "vite";
import baseConfig from "../vite.config.ts";

// Outside the repo so neither git nor `eslint e2e` ever sees the pre-bundled deps.
const cacheDir = process.env.E2E_VITE_CACHE_DIR ?? path.join(os.tmpdir(), "talimi-e2e-vite-cache");

export default async (env: ConfigEnv): Promise<UserConfig> => {
  const base = typeof baseConfig === "function" ? await baseConfig(env) : await baseConfig;
  return mergeConfig(base as UserConfig, { cacheDir });
};
