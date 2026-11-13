import { apiRequest, toList } from "@/lib/api";

export type ApiMajor = { id: string; name: string };
export type ApiCollege = { id: string; name: string; country: string; majorIds: string[] };

type RawMajor = { id: string | number; name: string };
type RawCollege = {
  id: string | number;
  name: string;
  country?: string | null;
  major_ids?: Array<string | number>;
  majors?: RawMajor[];
};

const toMajor = (m: RawMajor): ApiMajor => ({ id: String(m.id), name: m.name });

const toCollege = (c: RawCollege): ApiCollege => ({
  id: String(c.id),
  name: c.name,
  country: c.country ?? "",
  majorIds: (c.major_ids ?? c.majors?.map((m) => m.id) ?? []).map(String),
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

type CollegeInput = { name: string; country: string; majorIds: string[] };

const body = (input: CollegeInput) => ({
  name: input.name,
  country: input.country || null,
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
