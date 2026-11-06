# Feature Re-Audit — New Course/Folder Appears in Summaries Filter

**Re-audit date:** 28 September 2026  
**Mode:** Deep independent verification (code + API + database + browser). No application source was modified.  
**Environment:** Local Windows — Laravel `127.0.0.1:8000`, Vite `localhost:8080`, SQLite, seeded student `demo@talimi.app`.

---

## 1. Requirement

**Original client wording:**  
“New course/folder appears in Summaries filter”

**Implied acceptance:** After creating a course (and/or folder), that entity must show up in the Summaries page filter/sidebar without requiring a browser restart or manual hard refresh (F5). The client sheet noted “Cache not invalidated.”

---

## 2. Original Client Status

| Field | Value |
|---|---|
| Status | Not Done |
| Completion | 0% |
| Note | Cache not invalidated |

---

## 3. Previous Audit Result

| Field | Value |
|---|---|
| Previous result | Complete (post-remediation recommendation / prior client-facing claim) |
| Previous reasoning | “A newly created course appears in the Summaries filter without restarting the browser.” Recommendation: update the old project status sheet; already implemented. |
| Note on original matrix | Historical `audit/03-feature-verification-matrix.md` row 14 was still **PARTIAL** with “UI not booted — refresh not clicked,” so the “Complete” claim was a later / remediation-layer conclusion, not the first matrix row text. |

This re-audit does **not** inherit that Complete label automatically.

---

## 4. Current Implementation Found

### Frontend

| Concern | Location |
|---|---|
| Courses page / create-rename-delete UI | `src/routes/courses.tsx` — `saveCourse()`, `removeCourse()`, `loadCourses()` |
| Record-screen create course | `src/routes/record.tsx` — `addCourse()` |
| Folders page / create folder UI | `src/routes/folders.tsx` — `addFolder()` |
| Summaries page + course/folder filter sidebar | `src/routes/summaries.index.tsx` — `reloadSummaries()`, `courseNames`, folder buttons |
| API client | `src/lib/student-api.ts` — `courses()`, `createCourse()`, `updateCourse()`, `deleteCourse()`, `folders()`, `createFolder()` |
| Cross-screen refresh bus | `src/lib/student-refresh.ts` — `announceStudentDataChange()`, `useStudentDataRefresh()` |
| Query keys (React Query) | **Not used for this feature.** Courses/folders/summaries lists are **local React `useState`**, not TanStack Query caches. |

### Backend

| Concern | Location |
|---|---|
| Routes | `backend/routes/api.php` — `GET/POST /courses`, `PUT/DELETE /courses/{id}`; `GET/POST /folders`, `PUT/DELETE /folders/{id}` |
| Controllers | `CourseController`, `FolderController` |
| Validation | `StoreCourseRequest` (`name` required; `color` optional); `StoreFolderRequest` |
| Models | `App\Models\Course`, `App\Models\Folder` (`user_id`, `name`, `color`) |
| Ownership | `$request->user()->courses()` / `->folders()` |

### Database

| Table | Role |
|---|---|
| `courses` | Student-owned courses; Summaries course filter loads from `GET /courses` (+ summary course names) |
| `folders` | Separate “highlight folders” entity; Summaries folder filter from `GET /folders` |
| Relations | Course has many lectures; Folder has many folder items |

### Cache / query system

Not React Query. Pattern:

1. Each screen keeps **local state**.
2. On mutation success, caller updates local state **and** calls `announceStudentDataChange("courses"|"folders"|…)`.
3. Mounted listeners (`useStudentDataRefresh`) refetch.
4. On route remount (normal SPA navigation back to Summaries), `useEffect` → `reloadSummaries()` always refetches `summaries` + `folders` + `courses`.

---

## 5. Complete Technical Flow

| Step | Detail | Result |
|---|---|---|
| User clicks Create Course | `courses.tsx` dialog → `saveCourse()` | **PASS** |
| Frontend form submits | `studentApi.createCourse(name)` → `POST /api/v1/courses` | **PASS** |
| Backend route/controller | `CourseController::store` + `StoreCourseRequest` | **PASS** |
| Database insert | `courses` row with `user_id` of logged-in student | **PASS** (verified via tinker / API) |
| API response | `201` `{ message, course }` | **PASS** (browser fetch log status 201) |
| Frontend mutation success | Appends to local `courses` state; `announceStudentDataChange("courses")` | **PASS** |
| Cache/state update | Custom event + local setState (not RQ invalidate) | **PASS** |
| Summaries filter data source | `reloadSummaries()` → `GET /courses` (+ folders/summaries); builds `courseNames` from courses ∪ summary.course names | **PASS** |
| Newly created course visible | Filter button `AUDIT COURSE FILTER TEST 0` after SPA return to Summaries | **PASS** |

Optional color follow-up PUT after create (`updateCourse(id, { color })`) returned **422** in this run because update validation still requires `name`. Course still persisted; color may remain default/null depending on path. **Does not block** filter visibility.

---

## 6. Cache Invalidation Analysis

### Answers to the key questions

1. **What cache/query key stores courses?**  
   No React Query key. In-memory React state: `courses` on Summaries (`summaries.index.tsx`) and separately on Courses (`courses.tsx`).

2. **What mutation creates the course?**  
   `studentApi.createCourse` from `CoursesPage.saveCourse` (also `record.tsx` `addCourse`).

3. **What happens after successful creation?**  
   - Local list append on Courses page.  
   - `announceStudentDataChange("courses")`.  
   - Any mounted screen watching `"courses"` runs its refresh (throttled ≥1s).  
   - Navigating to Summaries remounts the page and always refetches.

4. **Is the relevant course query invalidated?**  
   There is **no** `queryClient.invalidateQueries`. Refresh is via **custom event + remount refetch**.

5. **Is it updated manually?**  
   Yes on the creating screen (`setCourses([...])`). Summaries relies on refetch, not `setQueryData`.

6. **Does the Summaries filter use the exact same query/cache?**  
   Same API (`GET /courses`), **different** React state instances. Shared freshness depends on announce + remount/focus refresh.

7. **Could stale cached data still occur in any navigation path?**  
   - **Normal SPA create → navigate to Summaries:** No (proven).  
   - **Same-window announce while Summaries still mounted:** Designed to work; single-route UI normally unmounts Summaries when leaving.  
   - **Hard F5 / logout:** Not required.  
   - **Folder rename/delete in UI:** Folders page has **create** (+ item remove) but **no folder rename/delete UI**, so those paths are not product-complete even though API exists.  
   - **External tab without focus:** Focus/visibility listener eventually refetches when returning.

### Client note “Cache not invalidated”

**Current verdict: INCORRECT / OUTDATED for create (and for course rename/delete with SPA remount).**

Evidence shows the sheet note does not match current code: refresh signaling has existed since the initial committed client tree (`40d7cba` — `src/lib/student-refresh.ts` and Summaries `useStudentDataRefresh`).

Likely historical meaning of the sheet: an earlier design/status snapshot before this refresh bus (or before the feature was wired), not the September 2026 codebase under test.

---

## 7. Browser Test

### Pre-conditions

- Logged in as `demo@talimi.app`  
- Summaries working  
- Fetch instrumentation recorded API traffic  
- **No F5 / hard refresh** during the primary create acceptance path  

### Primary acceptance steps & results

1. Opened Summaries — filter listed existing courses (incl. prior API test course).  
2. SPA navigated to Courses (in-app menu).  
3. Created **`AUDIT COURSE FILTER TEST`** via New course dialog.  
4. Create API: **`POST /api/v1/courses` → 201**.  
5. DB: row `id=5`, `user_id=1`, name exact.  
6. **No manual browser refresh.**  
7. SPA navigated back to Summaries (bottom/nav link).  
8. Filter showed **`AUDIT COURSE FILTER TEST 0`**.

| Question | Answer |
|---|---|
| Did it appear? | **YES** |
| Was browser refresh required? | **NO** |
| Was page navigation required? | **YES** (Summaries → Courses → Summaries; acceptable) |
| Was a new GET courses request made? | **YES** (`GET /api/v1/courses` 200 on Summaries remount; also GET summaries/folders) |
| Was React Query cache invalidated? | **N/A** (not used) |
| Was existing cache updated manually? | **YES** on Courses page; Summaries **refetched** |
| How long before it appeared? | Visible as soon as Summaries finished reload (~2–4s network); no extra wait after load |
| Console errors? | None observed for this flow |
| Failed network? | Post-create color **PUT 422** (non-blocking for filter) |

### Same-page / SPA-cache conclusion

Requirement is satisfied by **normal in-app navigation + refetch**. Hard refresh is **not** required. Remount of Summaries is the primary proven path; announce bus covers still-mounted listeners.

---

## 8. API & Database Verification

| Check | Result |
|---|---|
| `POST /api/v1/courses` success | **PASS** (201) — UI + API |
| DB row exists / ownership | **PASS** — `user_id=1` (demo student) |
| `GET /api/v1/courses` includes new course | **PASS** |
| Summaries filter receives new record | **PASS** (UI buttons) |
| `POST /api/v1/folders` + GET folders | **PASS** — `AUDIT FOLDER FILTER TEST` |
| Folder in Summaries “Highlight folders” | **PASS** |

Failure class if it had failed: would have been frontend cache/navigation — **backend path works**.

---

## 9. Create / Rename / Delete Refresh Tests

| Action | Backend Updated | Filter Updated Without Browser Refresh | Result |
|---|---|---|---|
| Create `AUDIT COURSE FILTER TEST` (UI) | YES (201 + DB) | YES after SPA return to Summaries | **PASS** |
| Create `AUDIT COURSE A` + `AUDIT COURSE B` (API) | YES | YES after navigating to Summaries (both visible) | **PASS** |
| Rename → `AUDIT COURSE FILTER TEST RENAMED` (UI) | YES | YES — filter showed **RENAMED**, old name gone | **PASS** |
| Delete renamed course (`DELETE /courses/5`) | YES (200) | YES after SPA remount of Summaries — RENAMED absent; A/B still present | **PASS** |
| Create folder `AUDIT FOLDER FILTER TEST` | YES | YES in Highlight folders section | **PASS** |
| Rename/delete folder via UI | API exists; **no folder rename/delete UI** on `/folders` | N/A in product UI | **NOT EXERCISED in UI** (API-only capability) |

---

## 10. Course vs Folder Clarification

Talimi implements **two distinct entities**:

| Entity | Purpose in Summaries | Create UI |
|---|---|---|
| **Course** | Left sidebar “Courses” filter; groups lecture summaries | `/courses`, also Record screen |
| **Folder** (“Highlight folders”) | Separate sidebar for saved highlights/snippets | `/folders` |

“Folder” is **not** merely another name for course. Both appear in the Summaries sidebar. Create refresh works for **both**. Folder rename/delete are not exposed in the folders UI (only API).

This is still enough to satisfy “course/**folder** appears in Summaries filter” for the **create/appear** claim.

---

## 11. Evidence

### Files / functions

- `src/routes/courses.tsx` — `saveCourse`, `removeCourse`, `announceStudentDataChange("courses")`, `useStudentDataRefresh(["courses","summaries"], loadCourses)`  
- `src/routes/summaries.index.tsx` — `reloadSummaries`, `useStudentDataRefresh(["courses","folders","summaries","books"], reloadSummaries)`, course/folder sidebar  
- `src/routes/folders.tsx` — `addFolder` + `announceStudentDataChange("folders")`  
- `src/routes/record.tsx` — `addCourse` + announce  
- `src/lib/student-refresh.ts` — event `talimi:student-data`  
- `src/lib/student-api.ts` — course/folder CRUD helpers  
- `backend/app/Http/Controllers/Api/V1/CourseController.php`  
- `backend/app/Http/Controllers/Api/V1/FolderController.php`  
- `backend/routes/api.php` (course/folder routes)  
- `backend/app/Models/Course.php`, `Folder.php`

### Runtime artefacts

- Browser: filter buttons including `AUDIT COURSE FILTER TEST`, later `RENAMED`, then A/B + folder; delete removed RENAMED after remount  
- Network: `POST .../courses` 201; `GET .../courses` 200 on Summaries load  
- DB/API: course ids 4–7 lifecycle; folder id 1  

### Git note

`student-refresh` + Summaries refresh hook present in initial client commit `40d7cba` (2026-09-25). Not introduced by the later frontend remediation commit series specifically for this row.

---

## 12. Client Status vs Previous Audit vs Re-Audit

| Source | Status | Reason |
|---|---|---|
| Client original sheet | Not Done / 0% / “Cache not invalidated” | Stale relative to current code; describes a missing invalidation problem that is not present for create |
| Previous audit (Complete claim) | Complete | Directionally correct for create→filter; original matrix still said PARTIAL until UI proof |
| **Fresh re-audit** | **COMPLETE** | Code + API + DB + browser prove create (and course rename/delete) appear/disappear in Summaries filter without hard refresh |

**Why the client sheet said Not Done (evidence-based):**

- Status sheet likely written when the feature was still planned/incomplete **or** before the current `announceStudentDataChange` / remount-refetch wiring (wiring exists in the earliest committed frontend snapshot available here).  
- Original formal matrix lacked browser proof (“UI not booted”), so early auditors could not close the sheet note from runtime alone.  
- This is **not** explained by the later Windows MCP / API-URL frontend remediation; the refresh mechanism was already in the initial client code.

---

## 13. Final Re-Audit Result

# **COMPLETE**

Rules check:

- Code exists — **yes**  
- Create flow works — **yes**  
- Backend persists — **yes**  
- Summaries filter receives it — **yes**  
- No browser restart / manual F5 required — **yes**  
- Cache/state behavior correct for claimed outcome — **yes** (local state + announce + remount refetch; not RQ)  
- Terminology: courses **and** folders supported as separate filter sections — **yes** for appear-on-create  

Residual non-blockers (do not drop below COMPLETE for this row’s wording):

- Post-create color-only PUT can 422  
- Folder rename/delete not offered in folders UI  
- Unused dummy `INITIAL` array in Summaries source (not used for live filter)

---

## 14. Plain-English Explanation for Client

The original status sheet marked this feature as not completed because newly created courses were believed not to refresh in the Summaries filter (“cache not invalidated”). In the current local build we re-tested the full flow: creating a course through the app, confirming it in the database, then returning to Summaries with normal in-app navigation and **without** restarting or hard-refreshing the browser — the new course appeared in the filter. The same pattern works for highlight folders and for renaming/deleting courses. The original “Not Done / cache” status is therefore outdated.

---

## 15. Recommended Status-Sheet Update

| Field | Recommended value |
|---|---|
| Client Status | **Done** |
| Completion % | **100%** (for this sheet row’s create→filter claim) |
| Audit Result | **COMPLETE** |
| Simple Finding | New courses and highlight folders show in the Summaries sidebar after normal in-app navigation; no browser restart required. Refresh uses local state + a cross-screen announce/refetch helper (not a broken React Query cache). |
| Next Step | Update the project status sheet. Optional polish: allow course color update without requiring `name` on PUT; add folder rename/delete UI if product wants parity. |
| Priority | **None / closed** for this row (optional polish = P3) |

---

*End of row-14 deep re-audit. Application source unchanged.*
