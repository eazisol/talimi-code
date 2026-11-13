export type PlatformReview = {
  id: string;
  student: string;
  studentInitials: string;
  color: string;
  mentor: string;
  field: string;
  rating: number;
  text: string;
  date: string;
  status: "Published" | "Pending" | "Flagged";
};

export type SessionFeedback = {
  id: string;
  student: string;
  studentInitials: string;
  color: string;
  mentor: string;
  topic: string;
  type: "chat" | "zoom";
  rating: number;
  recommend: boolean;
  comment: string;
  date: string;
};

export const SESSION_FEEDBACKS: SessionFeedback[] = [
  {
    id: "f-1",
    student: "Yusuf Karim",
    studentInitials: "YK",
    color: "bg-chart-4",
    mentor: "Dr. Sarah Chen",
    topic: "Cognitive load & study habits",
    type: "zoom",
    rating: 5,
    recommend: true,
    comment: "Loved the practical tips, I'm already using them.",
    date: "2026-07-10",
  },
  {
    id: "f-2",
    student: "Aisha Noor",
    studentInitials: "AN",
    color: "bg-chart-1",
    mentor: "Yusuf Karim",
    topic: "Quantum Mechanics — Ch. 4",
    type: "zoom",
    rating: 4,
    recommend: true,
    comment: "Clear walkthrough, could use more examples.",
    date: "2026-07-08",
  },
  {
    id: "f-3",
    student: "Mia Johnson",
    studentInitials: "MJ",
    color: "bg-chart-5",
    mentor: "Aisha Noor",
    topic: "Hypothesis testing quick help",
    type: "chat",
    rating: 5,
    recommend: true,
    comment: "Quick and to the point. Very helpful over chat.",
    date: "2026-07-06",
  },
  {
    id: "f-4",
    student: "Liam Park",
    studentInitials: "LP",
    color: "bg-chart-2",
    mentor: "Mia Johnson",
    topic: "Constitutional Law review",
    type: "zoom",
    rating: 3,
    recommend: false,
    comment: "Knowledgeable but connection kept dropping.",
    date: "2026-07-05",
  },
  {
    id: "f-5",
    student: "Noa Ben",
    studentInitials: "NB",
    color: "bg-chart-3",
    mentor: "Liam Park",
    topic: "Algorithms crash course",
    type: "zoom",
    rating: 5,
    recommend: true,
    comment: "Made algorithms finally make sense!",
    date: "2026-07-04",
  },
  {
    id: "f-6",
    student: "Hana Suzuki",
    studentInitials: "HS",
    color: "bg-chart-1",
    mentor: "Dr. Sarah Chen",
    topic: "Exam anxiety strategies",
    type: "chat",
    rating: 4,
    recommend: true,
    comment: "Reassuring and practical advice.",
    date: "2026-07-03",
  },
];
