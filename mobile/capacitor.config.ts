import type { CapacitorConfig } from "@capacitor/cli";

const config: CapacitorConfig = {
  appId: "co.talimi.mobile",
  appName: "Talimi",
  webDir: "www",
  backgroundColor: "#f7f8f5",
  loggingBehavior: "debug",
  server: {
    url: "https://beta.talimi.co/login?talimi_app=1",
    cleartext: false,
    allowNavigation: ["beta.talimi.co", "api.talimi.co"],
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
