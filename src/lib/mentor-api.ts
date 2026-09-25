import { apiRequest, toItem, toList, type Paginated } from "@/lib/api";
import { type Mentor } from "@/lib/mentors";

export type MentorDto = {
  id: string;
  profile_id?: number;
  user_id?: number;
  name: string;
  initials?: string;
  avatar_url?: string | null;
  profession?: string | null;
  field?: string | null;
  university?: string | null;
  degree?: string | null;
  bio?: string | null;
  experience?: string | null;
  languages?: string[];
  tags?: string[];
  chat_price?: number;
  zoom_price?: number;
  rating?: number;
  reviews?: number;
  verification_status?: "pending" | "approved" | "rejected";
  is_listed?: boolean;
  availability?: {
    id: number;
    weekday: number;
    start_time: string;
    end_time: string;
    slot_minutes: number;
  }[];
};

export type MentorSlotDay = { date: string; weekday: number; slots: string[] };

export type MentorFilterOptions = { fields: string[]; universities: string[]; degrees: string[] };

export type MentorQuery = {
  q?: string;
  field?: string;
  university?: string;
  degree?: string;
  max_price?: number;
  min_rating?: number;
  sort?: "rating" | "price" | "newest";
};

function qs(query: MentorQuery) {
  const params = new URLSearchParams();
  Object.entries(query).forEach(([k, v]) => {
    if (v !== undefined && v !== "" && v !== null) params.set(k, String(v));
  });
  const s = params.toString();
  return s ? `?${s}` : "";
}

const PALETTE = ["bg-chart-1", "bg-chart-2", "bg-chart-3", "bg-chart-4", "bg-chart-5"];

function initialsOf(name: string) {
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? "")
    .join("");
}

/** Map an API mentor onto the shape the existing UI renders. */
export function toMentor(dto: MentorDto, index = 0): Mentor {
  const weekdays = Array.from(new Set((dto.availability ?? []).map((a) => a.weekday)));
  const slots = Array.from(new Set((dto.availability ?? []).map((a) => a.start_time))).sort();
  return {
    id: dto.id,
    name: dto.name,
    initials: dto.initials || initialsOf(dto.name || ""),
    color: PALETTE[index % PALETTE.length],
    profession: dto.profession || "Mentor",
    field: dto.field || "",
    university: dto.university || "",
    degree: dto.degree || "",
    rating: dto.rating ?? 0,
    reviews: dto.reviews ?? 0,
    chatPrice: dto.chat_price ?? 0,
    zoomPrice: dto.zoom_price ?? 0,
    tags: dto.tags ?? [],
    bio: dto.bio || "",
    experience: dto.experience || "",
    languages: dto.languages ?? [],
    availableWeekdays: weekdays.length ? weekdays : [1, 2, 3, 4],
    slots: slots.length ? slots : ["09:00", "11:00", "14:00"],
  };
}

export type AvailabilityRule = {
  id: number;
  weekday: number;
  start_time: string;
  end_time: string;
  slot_minutes: number;
};
export type AvailabilityException = {
  id: number;
  date: string;
  is_blocked: boolean;
  start_time: string | null;
  end_time: string | null;
  note: string | null;
};

export const mentorApi = {
  list: async (query: MentorQuery = {}) => {
    const payload = await apiRequest<MentorDto[] | Paginated<MentorDto>>(`/mentors${qs(query)}`, {
      auth: false,
    });
    return toList<MentorDto>(payload as never);
  },
  filters: () => apiRequest<MentorFilterOptions>("/mentors/filters", { auth: false }),
  get: async (slug: string) =>
    toItem<MentorDto>(await apiRequest<unknown>(`/mentors/${slug}`, { auth: false }), "mentor"),
  slots: async (slug: string, days = 14) => {
    const payload = await apiRequest<MentorSlotDay[] | { data: MentorSlotDay[] }>(
      `/mentors/${slug}/slots?days=${days}`,
      { auth: false },
    );
    return toList<MentorSlotDay>(payload as never);
  },

  // Mentor's own profile
  myProfile: async () => toItem<MentorDto>(await apiRequest<unknown>("/mentor/profile"), "mentor"),
  updateMyProfile: async (body: Record<string, unknown>) =>
    toItem<MentorDto>(
      await apiRequest<unknown>("/mentor/profile", { method: "PUT", body }),
      "mentor",
    ),
  uploadCertificate: (body: FormData) =>
    apiRequest<MentorDto>("/mentor/profile/certificate", { method: "POST", body }),
  myAvailability: () =>
    apiRequest<{
      data: AvailabilityRule[];
      exceptions: AvailabilityException[];
    }>("/mentor/availability"),
  saveAvailability: (
    rules: { weekday: number; start_time: string; end_time: string; slot_minutes?: number }[],
  ) => apiRequest("/mentor/availability", { method: "PUT", body: { rules } }),
  addAvailabilityException: (body: {
    date: string;
    is_blocked?: boolean;
    start_time?: string | null;
    end_time?: string | null;
    note?: string | null;
  }) =>
    apiRequest<{ data: AvailabilityException }>("/mentor/availability/exceptions", {
      method: "POST",
      body,
    }),
  removeAvailabilityException: (id: number) =>
    apiRequest(`/mentor/availability/exceptions/${id}`, { method: "DELETE" }),

  // Admin verification queue
  adminMentors: async (status?: string) => {
    const payload = await apiRequest<MentorDto[] | Paginated<MentorDto>>(
      `/admin/mentors${status ? `?status=${status}` : ""}`,
    );
    return toList<MentorDto>(payload as never);
  },
  approveMentor: (id: number) => apiRequest(`/admin/mentors/${id}/approve`, { method: "POST" }),
  rejectMentor: (id: number, reason: string) =>
    apiRequest(`/admin/mentors/${id}/reject`, { method: "POST", body: { reason } }),
};

/** Live mentors from the API; an empty list when the request fails. */
export async function loadMentors(
  query: MentorQuery = {},
): Promise<{ mentors: Mentor[]; live: boolean }> {
  try {
    const dtos = await mentorApi.list(query);
    if (dtos.length) return { mentors: dtos.map(toMentor), live: true };
    return { mentors: [], live: true };
  } catch {
    return { mentors: [], live: false };
  }
}

export async function loadMentor(slug: string): Promise<Mentor | undefined> {
  try {
    const dto = await mentorApi.get(slug);
    if (dto?.id) return toMentor(dto);
  } catch {
    /* no live record available */
  }
  return undefined;
}
