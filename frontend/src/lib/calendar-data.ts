import { Video, MessageSquare } from "lucide-react";

export type CalSession = {
  id: string;
  mentor: string;
  topic: string;
  type: "zoom" | "chat";
  color: string;
  day: number; // 0-4 (Mon-Fri)
  startHour: number;
  duration: number;
};

export const WEEK_DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri"];
export const WEEK_DATES = ["Jul 6", "Jul 7", "Jul 8", "Jul 9", "Jul 10"];
export const HOURS = [9, 10, 11, 12, 13, 14, 15, 16, 17];

export const CAL_SESSIONS: CalSession[] = [
  {
    id: "c1",
    mentor: "Dr. Sarah Lin",
    topic: "Quantum Mechanics",
    type: "zoom",
    color: "bg-chart-1",
    day: 0,
    startHour: 10,
    duration: 1,
  },
  {
    id: "c2",
    mentor: "James Carter",
    topic: "Constitutional Law",
    type: "zoom",
    color: "bg-chart-4",
    day: 1,
    startHour: 13,
    duration: 1,
  },
  {
    id: "c3",
    mentor: "Aisha Rahman",
    topic: "Hypothesis testing",
    type: "chat",
    color: "bg-chart-2",
    day: 2,
    startHour: 11,
    duration: 1,
  },
  {
    id: "c4",
    mentor: "Dr. Sarah Lin",
    topic: "Ch. 4 review",
    type: "zoom",
    color: "bg-chart-1",
    day: 3,
    startHour: 15,
    duration: 1,
  },
  {
    id: "c5",
    mentor: "Leo Martins",
    topic: "Algorithms crash course",
    type: "zoom",
    color: "bg-chart-3",
    day: 4,
    startHour: 9,
    duration: 2,
  },
];

export function fmtHour(h: number) {
  const period = h >= 12 ? "PM" : "AM";
  const hr = h > 12 ? h - 12 : h;
  return `${hr} ${period}`;
}

export const sessionIcon = { zoom: Video, chat: MessageSquare };
