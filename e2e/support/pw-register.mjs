// Loaded with `node --import` in the runner and in every Playwright worker (via NODE_OPTIONS).
import { register } from "node:module";

register("./pw-resolve-hooks.mjs", import.meta.url);
