import { useEffect, useState, useSyncExternalStore } from "react";
import { apiRequest, toList, type Paginated } from "@/lib/api";

export type Major = {
  id: string;
  name: string;
};

export type College = {
  id: string;
  name: string;
  country: string;
  majorIds: string[];
  nameAr?: string;
  nameHe?: string;
};

type RemoteMajor = { id: string | number; name: string };
type RemoteCollege = {
  id: string | number;
  name: string;
  country?: string | null;
  majorIds?: Array<string | number>;
  major_ids?: Array<string | number>;
  majors?: RemoteMajor[];
  name_ar?: string | null;
  name_he?: string | null;
};
type NamedMajors = { majors: RemoteMajor[] };
type NamedColleges = { colleges: RemoteCollege[] };

const MAJORS_KEY = "talimi.majors.v1";
const COLLEGES_KEY = "talimi.colleges.v1";

const DEFAULT_MAJORS: Major[] = [
  { id: "maj-cs", name: "Computer Science" },
  { id: "maj-bio", name: "Biology" },
  { id: "maj-phys", name: "Physics" },
  { id: "maj-chem", name: "Chemistry" },
  { id: "maj-law", name: "Law" },
  { id: "maj-med", name: "Medicine" },
  { id: "maj-eco", name: "Economics" },
  { id: "maj-psy", name: "Psychology" },
  { id: "maj-eng", name: "Engineering" },
  { id: "maj-ds", name: "Data Science" },
];

const DEFAULT_COLLEGES: College[] = [
  {
    id: "col-tau",
    name: "Tel Aviv University",
    country: "Israel",
    majorIds: ["maj-cs", "maj-bio", "maj-med", "maj-law"],
  },
  {
    id: "col-huji",
    name: "Hebrew University of Jerusalem",
    country: "Israel",
    majorIds: ["maj-phys", "maj-chem", "maj-law", "maj-eco"],
  },
  {
    id: "col-technion",
    name: "Technion",
    country: "Israel",
    majorIds: ["maj-cs", "maj-eng", "maj-ds", "maj-phys"],
  },
  {
    id: "col-mit",
    name: "MIT",
    country: "USA",
    majorIds: ["maj-cs", "maj-eng", "maj-phys", "maj-ds"],
  },
  {
    id: "col-stanford",
    name: "Stanford",
    country: "USA",
    majorIds: ["maj-cs", "maj-psy", "maj-eco", "maj-med"],
  },
  {
    id: "col-oxford",
    name: "Oxford",
    country: "UK",
    majorIds: ["maj-phys", "maj-law", "maj-eco", "maj-med"],
  },
  {
    id: "col-eth",
    name: "ETH Zürich",
    country: "Switzerland",
    majorIds: ["maj-chem", "maj-ds", "maj-eng"],
  },
];

function readList<T>(key: string, fallback: T[]): T[] {
  if (typeof window === "undefined") return fallback;
  try {
    const raw = window.localStorage.getItem(key);
    if (!raw) return fallback;
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? (parsed as T[]) : fallback;
  } catch {
    return fallback;
  }
}

function writeList<T>(key: string, list: T[]) {
  if (typeof window === "undefined") return;
  window.localStorage.setItem(key, JSON.stringify(list));
  window.dispatchEvent(new CustomEvent("talimi:education"));
}

export const YEAR_OPTIONS = [
  "1st year",
  "2nd year",
  "3rd year",
  "4th year",
  "5th year",
  "6th year",
  "Graduate",
  "PhD",
];

function subscribe(cb: () => void) {
  if (typeof window === "undefined") return () => {};
  const handler = () => cb();
  window.addEventListener("talimi:education", handler);
  window.addEventListener("storage", handler);
  return () => {
    window.removeEventListener("talimi:education", handler);
    window.removeEventListener("storage", handler);
  };
}

export function useEducation() {
  // Hydrate after mount to avoid SSR mismatch.
  const [hydrated, setHydrated] = useState(false);
  useEffect(() => setHydrated(true), []);

  const majors = useSyncExternalStore(
    subscribe,
    () => (hydrated ? readList<Major>(MAJORS_KEY, DEFAULT_MAJORS) : DEFAULT_MAJORS),
    () => DEFAULT_MAJORS,
  );
  const colleges = useSyncExternalStore(
    subscribe,
    () => (hydrated ? readList<College>(COLLEGES_KEY, DEFAULT_COLLEGES) : DEFAULT_COLLEGES),
    () => DEFAULT_COLLEGES,
  );
  const [remoteMajors, setRemoteMajors] = useState<Major[] | null>(null);
  const [remoteColleges, setRemoteColleges] = useState<College[] | null>(null);
  // true once the server lists have arrived (or failed): until then the built-in fallback lists are shown.
  const [settled, setSettled] = useState(false);

  useEffect(() => {
    let active = true;
    Promise.all([
      apiRequest<RemoteMajor[] | Paginated<RemoteMajor> | { data: RemoteMajor[] } | NamedMajors>(
        "/majors",
        { auth: false },
      ),
      apiRequest<
        RemoteCollege[] | Paginated<RemoteCollege> | { data: RemoteCollege[] } | NamedColleges
      >("/colleges", { auth: false }),
    ])
      .then(([nextMajors, nextColleges]) => {
        if (!active) return;
        setRemoteMajors(
          toList(nextMajors).map((major) => ({
            id: String(major.id),
            name: major.name,
          })),
        );
        setRemoteColleges(
          toList(nextColleges).map((college) => ({
            id: String(college.id),
            name: college.name,
            country: college.country ?? "",
            nameAr: college.name_ar ?? undefined,
            nameHe: college.name_he ?? undefined,
            majorIds: (
              college.majorIds ??
              college.major_ids ??
              college.majors?.map((major) => major.id) ??
              []
            ).map(String),
          })),
        );
      })
      .catch(() => {
        /* static reference data remains available before backend deployment */
      })
      .finally(() => {
        if (active) setSettled(true);
      });
    return () => {
      active = false;
    };
  }, []);

  return {
    majors: remoteMajors ?? majors,
    colleges: remoteColleges ?? colleges,
    settled,
    saveMajors: (next: Major[]) => writeList(MAJORS_KEY, next),
    saveColleges: (next: College[]) => writeList(COLLEGES_KEY, next),
  };
}

export function newId(prefix: string) {
  return `${prefix}-${Math.random().toString(36).slice(2, 8)}`;
}
