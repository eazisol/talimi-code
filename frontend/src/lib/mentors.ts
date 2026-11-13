import { MessageSquare, Video, type LucideIcon } from "lucide-react";

export type ServiceType = {
  id: "chat" | "zoom";
  label: string;
  description: string;
  icon: LucideIcon;
};

export const SERVICE_TYPES: ServiceType[] = [
  {
    id: "chat",
    label: "Chat",
    description: "A short written question or quick clarification.",
    icon: MessageSquare,
  },
  { id: "zoom", label: "Zoom call", description: "A live 1-on-1 video consultation.", icon: Video },
];

export type Mentor = {
  id: string;
  name: string;
  initials: string;
  color: string;
  profession: string;
  field: string; // Major / field of study
  university: string;
  degree: string;
  rating: number;
  reviews: number;
  chatPrice: number; // per question
  zoomPrice: number; // per 30 min
  tags: string[];
  bio: string;
  experience: string;
  languages: string[];
  availableWeekdays: number[];
  slots: string[];
  /** IANA zone the mentor's slot times are expressed in (API mentors only). */
  timezone?: string;
};

export const MENTORS: Mentor[] = [
  {
    id: "sarah-chen",
    name: "Dr. Sarah Chen",
    initials: "SC",
    color: "bg-chart-1",
    profession: "Mentor",
    field: "Computer Science",
    university: "MIT",
    degree: "PhD",
    rating: 4.9,
    reviews: 128,
    chatPrice: 8,
    zoomPrice: 25,
    tags: ["Machine Learning", "Algorithms"],
    bio: "Researcher and educator helping students master algorithms and machine learning from the ground up.",
    experience: "8 years teaching · 500+ sessions",
    languages: ["English", "Mandarin"],
    availableWeekdays: [1, 2, 3, 4],
    slots: ["09:00", "10:30", "13:00", "15:30"],
  },
  {
    id: "david-levi",
    name: "Prof. David Levi",
    initials: "DL",
    color: "bg-chart-3",
    profession: "Medical tutor",
    field: "Medicine",
    university: "Tel Aviv University",
    degree: "MD",
    rating: 4.8,
    reviews: 94,
    chatPrice: 12,
    zoomPrice: 40,
    tags: ["Pharmacology", "Anatomy"],
    bio: "Physician and lecturer specialising in pharmacology and anatomy exam preparation.",
    experience: "12 years clinical · 300+ sessions",
    languages: ["Hebrew", "English"],
    availableWeekdays: [0, 2, 4],
    slots: ["11:00", "14:00", "16:00"],
  },
  {
    id: "emma-rodriguez",
    name: "Dr. Emma Rodriguez",
    initials: "ER",
    color: "bg-chart-2",
    profession: "Psychologist",
    field: "Psychology",
    university: "Stanford",
    degree: "PhD",
    rating: 5.0,
    reviews: 76,
    chatPrice: 10,
    zoomPrice: 30,
    tags: ["Cognitive Psych", "Research"],
    bio: "Clinical psychologist guiding students through cognitive psychology and research methods.",
    experience: "10 years practice · 400+ sessions",
    languages: ["English", "Spanish"],
    availableWeekdays: [1, 3, 5],
    slots: ["08:30", "10:00", "12:30", "17:00"],
  },
  {
    id: "yusuf-karim",
    name: "Yusuf Karim",
    initials: "YK",
    color: "bg-chart-4",
    profession: "Mentor",
    field: "Physics",
    university: "Oxford",
    degree: "MSc",
    rating: 4.7,
    reviews: 52,
    chatPrice: 6,
    zoomPrice: 20,
    tags: ["Quantum", "Mechanics"],
    bio: "Physics graduate making quantum mechanics and classical mechanics finally click.",
    experience: "5 years tutoring · 200+ sessions",
    languages: ["English", "Arabic"],
    availableWeekdays: [2, 4, 6],
    slots: ["09:30", "13:30", "15:00"],
  },
  {
    id: "mia-johnson",
    name: "Mia Johnson",
    initials: "MJ",
    color: "bg-chart-5",
    profession: "Lawyer",
    field: "Law",
    university: "Harvard",
    degree: "JD",
    rating: 4.9,
    reviews: 61,
    chatPrice: 15,
    zoomPrice: 35,
    tags: ["Constitutional Law"],
    bio: "Attorney and mentor helping law students navigate constitutional law and case analysis.",
    experience: "9 years practice · 250+ sessions",
    languages: ["English"],
    availableWeekdays: [1, 2, 3],
    slots: ["10:00", "14:30"],
  },
  {
    id: "aisha-noor",
    name: "Aisha Noor",
    initials: "AN",
    color: "bg-chart-1",
    profession: "Data science tutor",
    field: "Data Science",
    university: "ETH Zürich",
    degree: "MSc",
    rating: 4.8,
    reviews: 43,
    chatPrice: 7,
    zoomPrice: 28,
    tags: ["Statistics", "Python"],
    bio: "Data scientist teaching statistics and Python with practical, project-based sessions.",
    experience: "6 years industry · 180+ sessions",
    languages: ["English", "Arabic"],
    availableWeekdays: [0, 3, 5],
    slots: ["09:00", "11:30", "16:30"],
  },
];

export function mentorById(id: string) {
  return MENTORS.find((m) => m.id === id);
}

export const MAJORS = ["All majors", ...Array.from(new Set(MENTORS.map((m) => m.field)))];
export const UNIVERSITIES = [
  "All universities",
  ...Array.from(new Set(MENTORS.map((m) => m.university))),
];
export const DEGREES = ["All degrees", ...Array.from(new Set(MENTORS.map((m) => m.degree)))];
