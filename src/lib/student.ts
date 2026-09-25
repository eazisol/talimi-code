import { Sparkles, Rocket, Crown, type LucideIcon } from "lucide-react";

export type StudentLevel = {
  id: 1 | 2 | 3;
  name: string;
  tagline: string;
  icon: LucideIcon;
  color: string;
  perks: string[];
  canTutor: boolean;
};

export const LEVELS: StudentLevel[] = [
  {
    id: 1,
    name: "Rising Scholar",
    tagline: "You've started your journey",
    icon: Sparkles,
    color: "bg-chart-2",
    perks: ["Record & summarize lectures", "Basic study tools", "Community access"],
    canTutor: false,
  },
  {
    id: 2,
    name: "Trailblazer",
    tagline: "You're building real momentum",
    icon: Rocket,
    color: "bg-chart-1",
    perks: [
      "Everything in Rising Scholar",
      "AI question generation",
      "Priority mentor booking",
      "Reference book library",
    ],
    canTutor: false,
  },
  {
    id: 3,
    name: "Advanced Student",
    tagline: "A master of your craft — now teach others",
    icon: Crown,
    color: "bg-gradient-brand",
    perks: [
      "Everything in Trailblazer",
      "Offer tutoring to other students",
      "Advanced editor & folders",
      "Verified profile badge",
    ],
    canTutor: true,
  },
];

export function levelById(id: number) {
  return LEVELS.find((l) => l.id === id) ?? LEVELS[0];
}

export type Book = {
  id: string;
  title: string;
  author: string;
  course: string;
  pages: number;
  uploaded: string;
  color: string;
};

export const BOOKS: Book[] = [
  {
    id: "campbell-biology",
    title: "Campbell Biology",
    author: "Reece et al.",
    course: "Biology 101",
    pages: 1488,
    uploaded: "12 May 2026",
    color: "bg-chart-2",
  },
  {
    id: "clrs",
    title: "Introduction to Algorithms",
    author: "Cormen et al.",
    course: "CS 210",
    pages: 1312,
    uploaded: "08 May 2026",
    color: "bg-chart-1",
  },
  {
    id: "organic-chem",
    title: "Organic Chemistry",
    author: "Clayden",
    course: "Chem 120",
    pages: 1234,
    uploaded: "02 May 2026",
    color: "bg-chart-3",
  },
  {
    id: "stewart-calc",
    title: "Calculus: Early Transcendentals",
    author: "Stewart",
    course: "Calculus II",
    pages: 1368,
    uploaded: "28 Apr 2026",
    color: "bg-chart-4",
  },
];

export type Folder = {
  id: string;
  name: string;
  color: string;
  items: { id: string; text: string; source: string }[];
};

export const FOLDERS: Folder[] = [
  {
    id: "exam-prep",
    name: "Exam Prep",
    color: "bg-chart-1",
    items: [
      {
        id: "i1",
        text: "Homeostasis keeps internal conditions stable despite external change.",
        source: "Introduction to Biology",
      },
      {
        id: "i2",
        text: "There are two major cell types: prokaryotic and eukaryotic.",
        source: "Introduction to Biology",
      },
    ],
  },
  {
    id: "key-definitions",
    name: "Key Definitions",
    color: "bg-chart-3",
    items: [
      {
        id: "i3",
        text: "Metabolism — all chemical reactions that sustain life.",
        source: "Introduction to Biology",
      },
    ],
  },
  { id: "to-review", name: "To Review", color: "bg-chart-4", items: [] },
];
