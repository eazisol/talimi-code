export type SessionType = "chat" | "zoom";
export type SessionStatus = "Upcoming" | "Completed" | "Cancelled" | "Pending";

export type MentorSession = {
  id: string;
  student: string;
  initials: string;
  color: string;
  topic: string;
  type: SessionType;
  status: SessionStatus;
  date: string; // ISO
  time: string;
  duration: string;
  amount: number;
};

export const MENTOR_SESSIONS: MentorSession[] = [
  {
    id: "se-1",
    student: "Yusuf Karim",
    initials: "YK",
    color: "bg-chart-4",
    topic: "Quantum Mechanics — Ch. 4",
    type: "zoom",
    status: "Upcoming",
    date: "2026-07-09",
    time: "3:00 PM",
    duration: "30 min",
    amount: 25,
  },
  {
    id: "se-2",
    student: "Mia Johnson",
    initials: "MJ",
    color: "bg-chart-5",
    topic: "Constitutional Law review",
    type: "zoom",
    status: "Upcoming",
    date: "2026-07-09",
    time: "5:30 PM",
    duration: "45 min",
    amount: 30,
  },
  {
    id: "se-3",
    student: "Aisha Noor",
    initials: "AN",
    color: "bg-chart-1",
    topic: "Quick question: hypothesis testing",
    type: "chat",
    status: "Pending",
    date: "2026-07-09",
    time: "—",
    duration: "Chat",
    amount: 8,
  },
  {
    id: "se-4",
    student: "Liam Park",
    initials: "LP",
    color: "bg-chart-2",
    topic: "Algorithms crash course",
    type: "zoom",
    status: "Completed",
    date: "2026-07-06",
    time: "2:00 PM",
    duration: "60 min",
    amount: 40,
  },
  {
    id: "se-5",
    student: "Noa Ben",
    initials: "NB",
    color: "bg-chart-3",
    topic: "Organic chemistry — quick question",
    type: "chat",
    status: "Completed",
    date: "2026-07-05",
    time: "—",
    duration: "Chat",
    amount: 8,
  },
  {
    id: "se-6",
    student: "Hana Suzuki",
    initials: "HS",
    color: "bg-chart-1",
    topic: "Reaction mechanisms",
    type: "zoom",
    status: "Cancelled",
    date: "2026-07-03",
    time: "11:00 AM",
    duration: "30 min",
    amount: 25,
  },
];

export type MentorStudent = {
  id: string;
  name: string;
  initials: string;
  color: string;
  field: string;
  university: string;
  sessions: number;
  lastSession: string;
  progress: number;
  status: "Active" | "Paused";
};

export const MENTOR_STUDENTS: MentorStudent[] = [
  {
    id: "st-1",
    name: "Yusuf Karim",
    initials: "YK",
    color: "bg-chart-4",
    field: "Physics",
    university: "Oxford",
    sessions: 12,
    lastSession: "2 days ago",
    progress: 78,
    status: "Active",
  },
  {
    id: "st-2",
    name: "Mia Johnson",
    initials: "MJ",
    color: "bg-chart-5",
    field: "Law",
    university: "Harvard",
    sessions: 8,
    lastSession: "Yesterday",
    progress: 64,
    status: "Active",
  },
  {
    id: "st-3",
    name: "Aisha Noor",
    initials: "AN",
    color: "bg-chart-1",
    field: "Data Science",
    university: "ETH Zürich",
    sessions: 5,
    lastSession: "1 week ago",
    progress: 42,
    status: "Paused",
  },
  {
    id: "st-4",
    name: "Liam Park",
    initials: "LP",
    color: "bg-chart-2",
    field: "Computer Science",
    university: "NUS",
    sessions: 15,
    lastSession: "3 days ago",
    progress: 91,
    status: "Active",
  },
  {
    id: "st-5",
    name: "Noa Ben",
    initials: "NB",
    color: "bg-chart-3",
    field: "Chemistry",
    university: "Technion",
    sessions: 3,
    lastSession: "5 days ago",
    progress: 30,
    status: "Active",
  },
];

export type MentorReview = {
  id: string;
  student: string;
  initials: string;
  color: string;
  rating: number;
  text: string;
  date: string;
  status: "Pending" | "Approved" | "Archived";
};

export const MENTOR_REVIEWS: MentorReview[] = [
  {
    id: "rv-1",
    student: "Yusuf K.",
    initials: "YK",
    color: "bg-chart-4",
    rating: 5,
    text: "Explained a tough topic so clearly. Best mentor I've had!",
    date: "2026-07-07",
    status: "Approved",
  },
  {
    id: "rv-2",
    student: "Mia J.",
    initials: "MJ",
    color: "bg-chart-5",
    rating: 5,
    text: "Super patient and always well prepared for sessions.",
    date: "2026-07-06",
    status: "Approved",
  },
  {
    id: "rv-3",
    student: "Aisha N.",
    initials: "AN",
    color: "bg-chart-1",
    rating: 4,
    text: "Really helpful, though I wish sessions were a bit longer.",
    date: "2026-07-05",
    status: "Pending",
  },
  {
    id: "rv-4",
    student: "Liam P.",
    initials: "LP",
    color: "bg-chart-2",
    rating: 5,
    text: "Made algorithms finally click for me. Highly recommend.",
    date: "2026-07-03",
    status: "Pending",
  },
  {
    id: "rv-5",
    student: "Noa B.",
    initials: "NB",
    color: "bg-chart-3",
    rating: 3,
    text: "Good but was a few minutes late to our call.",
    date: "2026-06-29",
    status: "Archived",
  },
];

export type EarningRow = {
  id: string;
  student: string;
  service: string;
  type: SessionType;
  amount: number;
  fee: number;
  net: number;
  date: string;
  status: "Paid" | "Pending";
};
