// ---- Report reasons (reports themselves are persisted through POST /forum/reports) ----

export type ReportReason =
  "spam" | "harassment" | "hate" | "misinformation" | "inappropriate" | "other";

export const REPORT_REASONS: { id: ReportReason; label: string }[] = [
  { id: "spam", label: "Spam or misleading" },
  { id: "harassment", label: "Harassment or bullying" },
  { id: "hate", label: "Hate speech" },
  { id: "misinformation", label: "Misinformation" },
  { id: "inappropriate", label: "Inappropriate content" },
  { id: "other", label: "Other" },
];
