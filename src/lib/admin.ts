export type AdminPerson = {
  id: string;
  name: string;
  email: string;
  phone: string;
  initials: string;
  color: string;
  joined: string; // ISO date
  active: boolean;
  role: "student" | "mentor" | "admin";
  // student / mentor
  subscription?: "Free" | "Pro" | "Premium";
  field?: string;
  university?: string;
  // mentor
  rating?: number;
  sessions?: number;
  // admin
  permission?: "Super admin" | "Moderator" | "Support";
  location?: string;
  approvalStatus?: "Pending" | "Approved" | "Rejected";
  // Monthly lecture/summary allowance. `remaining: null` means unlimited.
  uploadsUsed?: number;
  uploadsLimit?: number;
  uploadsRemaining?: number | null;
};



export type Order = {
  id: string;
  buyer: string;
  item: string;
  type: "Subscription" | "Chat" | "Zoom call" | "Tutoring";
  amount: number;
  status: "Paid" | "Refunded" | "Pending";
  date: string;
};

export type AdminSummary = {
  id: string;
  title: string;
  student: string;
  course: string;
  field: string;
  words: number;
  status: "Published" | "Draft" | "Flagged";
  date: string;
  flagReason?: string;
  recordingUrl?: string;
  transcript?: string;
  summary?: string;
};

export type Article = {
  id: string;
  title: string;
  author: string;
  category: string;
  status: "Published" | "Draft" | "Scheduled";
  date: string;
  excerpt: string;
};

export type ForumThread = {
  id: string;
  title: string;
  author: string;
  category: string;
  replies: number;
  status: "Open" | "Reported" | "Locked";
  lastActivity: string;
};

