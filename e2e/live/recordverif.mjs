import { rec } from "./lib.mjs";
rec("L-VERIF-1", "Verification", "Student verification: proof upload accepted as pending; wrong types refused; status shown", "PARTIAL",
  "Run 2026-11-27: proof PDF submitted -> 201, status pending in GET /student/verification; an .exe as proof -> 422. Admin approval, rejection and resubmission could not be exercised: no administrator QA login (s07-admin.mjs covers it).");
