import { Atom, BookOpen, Brain, FlaskConical, Scale, Sigma, type LucideIcon } from "lucide-react";

export type Group = {
  id: string;
  name: string;
  description: string;
  privacy: "public" | "private";
  members: number;
  posts: number;
  field: string;
  university?: string;
  cover: string; // gradient class
  icon: LucideIcon;
  tags: string[];
};

export const GROUPS: Group[] = [
  {
    id: "biology-tau",
    name: "Biology @ Tel Aviv University",
    description: "A study group for biology students at TAU — share notes, lab tips and exam prep.",
    privacy: "public",
    members: 348,
    posts: 1284,
    field: "Biology",
    university: "Tel Aviv University",
    cover: "bg-gradient-to-br from-chart-1 to-chart-2",
    icon: FlaskConical,
    tags: ["#Biology", "#TAU", "#LabPrep"],
  },
  {
    id: "cs-algorithms",
    name: "CS Algorithms Circle",
    description: "Weekly problem sets, competitive programming and interview prep.",
    privacy: "public",
    members: 812,
    posts: 2410,
    field: "Computer Science",
    cover: "bg-gradient-to-br from-chart-3 to-chart-4",
    icon: Sigma,
    tags: ["#Algorithms", "#LeetCode", "#Interviews"],
  },
  {
    id: "premed-support",
    name: "Pre-Med Support",
    description: "Private space for pre-med students to swap MCAT resources and share progress.",
    privacy: "private",
    members: 214,
    posts: 892,
    field: "Medicine",
    cover: "bg-gradient-to-br from-chart-2 to-chart-5",
    icon: Brain,
    tags: ["#PreMed", "#MCAT", "#Anatomy"],
  },
  {
    id: "law-outlines",
    name: "Law Outlines Exchange",
    description: "Share and discuss outlines across constitutional, criminal and contract law.",
    privacy: "public",
    members: 156,
    posts: 421,
    field: "Law",
    cover: "bg-gradient-to-br from-chart-4 to-chart-1",
    icon: Scale,
    tags: ["#Law", "#Outlines"],
  },
  {
    id: "physics-oxford",
    name: "Physics @ Oxford",
    description: "Oxford physics students — problem sheets, tute prep and past-paper walkthroughs.",
    privacy: "private",
    members: 92,
    posts: 318,
    field: "Physics",
    university: "Oxford",
    cover: "bg-gradient-to-br from-chart-5 to-chart-3",
    icon: Atom,
    tags: ["#Physics", "#Oxford"],
  },
  {
    id: "study-tips",
    name: "Study Tips & Productivity",
    description: "General productivity, spaced repetition, note-taking systems and study routines.",
    privacy: "public",
    members: 1420,
    posts: 3812,
    field: "General",
    cover: "bg-gradient-to-br from-chart-1 to-chart-4",
    icon: BookOpen,
    tags: ["#Productivity", "#Notes"],
  },
];

export function groupById(id: string) {
  return GROUPS.find((g) => g.id === id);
}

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
