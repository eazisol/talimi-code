import { defineTool } from "@lovable.dev/mcp-js";

export default defineTool({
  name: "get_current_user",
  title: "Get current user",
  description: "Return the signed-in user's identity from the OAuth token (id, email, and claims).",
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
  handler: (_input, ctx) => {
    if (!ctx.isAuthenticated()) {
      return { content: [{ type: "text", text: "Not authenticated" }], isError: true };
    }
    const profile = {
      id: ctx.getUserId(),
      email: ctx.getUserEmail(),
      client_id: ctx.getClientId(),
      claims: ctx.getClaims(),
    };
    return { content: [{ type: "text", text: JSON.stringify(profile, null, 2) }] };
  },
});
