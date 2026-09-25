import { auth, defineMcp } from "@lovable.dev/mcp-js";
import echoTool from "./tools/echo";
import getCurrentUserTool from "./tools/get-current-user";

const projectRef = import.meta.env["VITE_SUPABASE_PROJECT_ID"] ?? "project-ref-unset";

export default defineMcp({
  name: "talilmi-ai-learning",
  title: "Talilmi AI Learning",
  version: "0.1.0",
  instructions:
    "Tools for Talimi — an AI lecture summary and study platform for students. Use these tools to inspect the connected account and verify connectivity. Data-modifying tools will be added as the backend integration expands.",
  auth: auth.oauth.issuer({
    issuer: `https://${projectRef}.supabase.co/auth/v1`,
    acceptedAudiences: "authenticated",
  }),
  tools: [echoTool, getCurrentUserTool],
});
