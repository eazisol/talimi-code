import {
  API_BASE_URL,
  ApiError,
  apiRequest,
  getAuthToken,
  toItem,
  toList,
  type Paginated,
} from "@/lib/api";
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
  chat_price_cents?: number;
  zoom_price_cents?: number;
  timezone?: string | null;
  /** Only sent to the applicant and to admins. */
  rejection_reason?: string | null;
  has_certificate?: boolean;
  /** Admin-only. */
  email?: string;
  provider_plan_active?: boolean;
  availability?: {
    id: number;
    weekday: number;
    start_time: string;
    end_time: string;
    slot_minutes: number;
  }[];
};

export type MentorSlotDay = { date: string; weekday: number; slots: string[] };

export type MentorFilterOptions = {
  fields: string[];
  universities: string[];
  degrees: string[];
  languages?: string[];
};

export type MentorPage = { mentors: MentorDto[]; page: number; lastPage: number; total: number };

export type MentorQuery = {
  q?: string;
  field?: string;
  university?: string;
  degree?: string;
  max_price?: number;
  min_rating?: number;
  language?: string;
  /** Only mentors with published weekly availability. */
  available?: boolean;
  page?: number;
  per_page?: number;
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
    timezone: dto.timezone || undefined,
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
  /** One page of the public directory with its pagination meta. */
  listPage: async (query: MentorQuery = {}): Promise<MentorPage> => {
    const response = await fetch(`${API_BASE_URL}/mentors${qs(query)}`, {
      headers: { Accept: "application/json" },
    });
    if (!response.ok) throw new ApiError("Could not load providers.", response.status);
    const body = (await response.json()) as Paginated<MentorDto>;
    return {
      mentors: body.data ?? [],
      page: body.current_page ?? 1,
      lastPage: body.last_page ?? 1,
      total: body.total ?? (body.data ?? []).length,
    };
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
  // apiRequest() unwraps `data`, which would drop the sibling `exceptions` list.
  myAvailability: async () => {
    const token = getAuthToken();
    const response = await fetch(`${API_BASE_URL}/mentor/availability`, {
      headers: {
        Accept: "application/json",
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
    });
    if (!response.ok) throw new ApiError("Could not load availability", response.status);
    return (await response.json()) as {
      data: AvailabilityRule[];
      exceptions: AvailabilityException[];
    };
  },
  saveAvailability: (
    rules: { weekday: number; start_time: string; end_time: string; slot_minutes?: number }[],
  ) => apiRequest("/mentor/availability", { method: "PUT", body: { rules } }),
  addAvailabilityException: (body: {
    date: string;
    end_date?: string | null;
    is_blocked?: boolean;
    start_time?: string | null;
    end_time?: string | null;
    note?: string | null;
  }) =>
    apiRequest<AvailabilityException | AvailabilityException[]>("/mentor/availability/exceptions", {
      method: "POST",
      body,
    }),
  removeAvailabilityException: (id: number) =>
    apiRequest(`/mentor/availability/exceptions/${id}`, { method: "DELETE" }),

  // Admin verification queue
  adminMentors: async (status?: string) => {
    const payload = await apiRequest<MentorDto[] | Paginated<MentorDto>>(
      `/admin/mentors?per_page=100${status ? `&status=${status}` : ""}`,
    );
    return toList<MentorDto>(payload as never);
  },
  /** The certificate sits on a private disk: fetch it with the bearer token and return an object URL. */
  adminCertificateUrl: async (profileId: number) => {
    const token = getAuthToken();
    const response = await fetch(`${API_BASE_URL}/admin/mentors/${profileId}/certificate`, {
      headers: token ? { Authorization: `Bearer ${token}` } : undefined,
    });
    if (!response.ok) throw new ApiError("Could not load the certificate.", response.status);
    return URL.createObjectURL(await response.blob());
  },
  approveMentor: (
    id: number,
    review?: { checklist?: string[]; note?: string; activate_plan?: boolean },
  ) => apiRequest(`/admin/mentors/${id}/approve`, { method: "POST", body: review ?? {} }),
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
