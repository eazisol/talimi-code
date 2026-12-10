import { apiRequest, toList } from "@/lib/api";

export type ApiMajor = { id: string; name: string };
export type ApiCollege = {
  id: string;
  name: string;
  country: string;
  majorIds: string[];
  nameAr: string;
  nameHe: string;
  type: string;
  isActive: boolean;
  sortOrder: number;
  namesReviewed: boolean;
};

type RawMajor = { id: string | number; name: string };
type RawCollege = {
  id: string | number;
  name: string;
  country?: string | null;
  major_ids?: Array<string | number>;
  majors?: RawMajor[];
  name_ar?: string | null;
  name_he?: string | null;
  type?: string;
  is_active?: boolean;
  sort_order?: number;
  names_reviewed?: boolean;
};

const toMajor = (m: RawMajor): ApiMajor => ({ id: String(m.id), name: m.name });

const toCollege = (c: RawCollege): ApiCollege => ({
  id: String(c.id),
  name: c.name,
  country: c.country ?? "",
  majorIds: (c.major_ids ?? c.majors?.map((m) => m.id) ?? []).map(String),
  nameAr: c.name_ar ?? "",
  nameHe: c.name_he ?? "",
  type: c.type ?? "university",
  isActive: c.is_active ?? true,
  sortOrder: c.sort_order ?? 0,
  namesReviewed: c.names_reviewed ?? false,
});

/* --------------------------------- Majors -------------------------------- */

export async function fetchAdminMajors() {
  const payload = await apiRequest<RawMajor[]>("/admin/majors");
  return toList<RawMajor>(payload as never).map(toMajor);
}

export async function createMajor(name: string) {
  return toMajor(await apiRequest<RawMajor>("/admin/majors", { method: "POST", body: { name } }));
}

export async function updateMajor(id: string, name: string) {
  return toMajor(
    await apiRequest<RawMajor>(`/admin/majors/${id}`, { method: "PUT", body: { name } }),
  );
}

export function deleteMajor(id: string) {
  return apiRequest(`/admin/majors/${id}`, { method: "DELETE" });
}

/* -------------------------------- Colleges -------------------------------- */

export async function fetchAdminColleges() {
  const payload = await apiRequest<RawCollege[]>("/admin/colleges");
  return toList<RawCollege>(payload as never).map(toCollege);
}

type CollegeInput = {
  name: string;
  country: string;
  majorIds: string[];
  nameAr?: string;
  nameHe?: string;
  type?: string;
  isActive?: boolean;
  sortOrder?: number;
};

const body = (input: CollegeInput) => ({
  name: input.name,
  country: input.country || null,
  name_ar: input.nameAr || null,
  name_he: input.nameHe || null,
  type: input.type ?? "university",
  is_active: input.isActive ?? true,
  sort_order: input.sortOrder ?? 0,
  major_ids: input.majorIds.map((id) => Number(id)).filter((n) => Number.isFinite(n)),
});

export async function createCollege(input: CollegeInput) {
  return toCollege(
    await apiRequest<RawCollege>("/admin/colleges", { method: "POST", body: body(input) }),
  );
}

export async function updateCollege(id: string, input: CollegeInput) {
  return toCollege(
    await apiRequest<RawCollege>(`/admin/colleges/${id}`, { method: "PUT", body: body(input) }),
  );
}

export function deleteCollege(id: string) {
  return apiRequest(`/admin/colleges/${id}`, { method: "DELETE" });
}
