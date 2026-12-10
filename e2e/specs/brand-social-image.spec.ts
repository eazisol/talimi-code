import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { test, expect } from "@playwright/test";

/**
 * Browserless guard for the social preview image (original requirement #51, branding).
 * The og:image / twitter:image must be Talimi's own brand file served from this site, never a third-party upload host,
 * and the file must exist. No server is needed.
 */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const rootRoute = fs.readFileSync(path.join(root, "frontend", "src", "routes", "__root.tsx"), "utf8");

test("og:image and twitter:image use the brand file of this site, not a third-party host", () => {
  expect(rootRoute).toContain('property: "og:image", content: SOCIAL_IMAGE');
  expect(rootRoute).toContain('name: "twitter:image", content: SOCIAL_IMAGE');
  expect(rootRoute).toContain("/brand/talimi-logo.png");
  expect(rootRoute).not.toMatch(/gpt-engineer|storage\.googleapis\.com|lovable/i);
  // the only origin that may prefix the image is the configurable site origin
  expect(rootRoute).toMatch(/SITE_ORIGIN\s*=\s*\(\(import\.meta\.env\.VITE_SITE_URL/);
});

test("the brand files the page head links to exist", () => {
  for (const file of ["brand/talimi-logo.png", "brand/apple-touch-icon.png", "favicon.png", "favicon.ico", "site.webmanifest"]) {
    expect(fs.existsSync(path.join(root, "frontend", "public", file)), file).toBe(true);
  }
});
