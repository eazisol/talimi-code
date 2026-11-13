/** Lets any part of the app open the assistant panel on a particular tab. */
export type AssistantMode = "guide" | "chat" | "report";

export const ASSISTANT_OPEN_EVENT = "talimi:assistant-open";

export function openAssistant(mode: AssistantMode) {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new CustomEvent(ASSISTANT_OPEN_EVENT, { detail: { mode } }));
  }
}
