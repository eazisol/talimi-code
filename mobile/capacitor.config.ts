import type { CapacitorConfig } from "@capacitor/cli";

/**
 * Default (unchanged / safe): the app loads the beta site over HTTPS only.
 *
 * Testing only: `TALIMI_CAP_ENV=staging npx cap sync android` points a build at the staging
 * stack instead (https://staging.talimi.co + https://api-staging.talimi.co). That build is not
 * allowed to navigate to beta.talimi.co or api.talimi.co. Any other value (or none) keeps the
 * default above, so normal and release builds never change.
 *
 * cleartext stays false for both modes. Do not set android:usesCleartextTraffic or point
 * staging builds at production/beta API hosts.
 */
const staging = process.env.TALIMI_CAP_ENV === "staging";

const config: CapacitorConfig = {
  appId: "co.talimi.mobile",
  appName: "Talimi",
  webDir: "www",
  backgroundColor: "#f7f8f5",
  loggingBehavior: "debug",
  server: {
    url: staging
      ? "https://staging.talimi.co/login?talimi_app=1"
      : "https://beta.talimi.co/login?talimi_app=1",
    cleartext: false,
    allowNavigation: staging
      ? ["staging.talimi.co", "api-staging.talimi.co"]
      : ["beta.talimi.co", "api.talimi.co"],
  },
  ios: {
    contentInset: "automatic",
    preferredContentMode: "mobile",
  },
  android: {
    backgroundColor: "#f7f8f5",
  },
};

export default config;
