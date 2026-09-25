"""Audit-only local API probe. Does not call paid AI providers."""
from __future__ import annotations

import json
import sys
import urllib.error
import urllib.request

BASE = "http://127.0.0.1:8000/api/v1"


def req(method: str, path: str, token: str | None = None, body: dict | None = None):
    data = None if body is None else json.dumps(body).encode()
    headers = {"Accept": "application/json"}
    if body is not None:
        headers["Content-Type"] = "application/json"
    if token:
        headers["Authorization"] = f"Bearer {token}"
    request = urllib.request.Request(BASE + path, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(request, timeout=20) as response:
            raw = response.read().decode()
            return response.status, json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode()
        try:
            payload = json.loads(raw) if raw else {}
        except json.JSONDecodeError:
            payload = {"raw": raw[:400]}
        return exc.code, payload


def show(label: str, status: int, payload):
    snippet = json.dumps(payload, ensure_ascii=True)[:220]
    print(f"{label}\t{status}\t{snippet}")


def main() -> int:
    show("UNAUTH_DASH", *req("GET", "/dashboard"))
    show("UNAUTH_COURSES", *req("GET", "/courses"))
    show("INVALID_LOGIN", *req("POST", "/auth/login", body={"email": "demo@talimi.app", "password": "wrong"}))
    status, login = req("POST", "/auth/login", body={"email": "demo@talimi.app", "password": "password"})
    show("LOGIN_DEMO", status, {"has_token": bool(login.get("token")), "email": (login.get("user") or {}).get("email")})
    token = login.get("token")
    if not token:
        print("STOP\tno demo token")
        return 1

    show("ME", *req("GET", "/auth/me", token))
    show("DASH", *req("GET", "/dashboard", token))
    show("COURSES", *req("GET", "/courses", token))
    show("SUMMARIES", *req("GET", "/summaries", token))
    show("BOOKS", *req("GET", "/books", token))
    show("FOLDERS", *req("GET", "/folders", token))
    show("DECKS", *req("GET", "/decks", token))
    show("QUIZZES", *req("GET", "/quizzes", token))
    show("GLOSSARY", *req("GET", "/glossary", token))
    show("STUDY_DUE", *req("GET", "/study/due", token))
    show("STUDY_STATS", *req("GET", "/study/stats", token))
    show("FORUM", *req("GET", "/forum/threads", token))
    show("SESSIONS", *req("GET", "/sessions", token))
    show("CONVERSATIONS", *req("GET", "/conversations", token))
    show("NOTIFICATIONS", *req("GET", "/notifications", token))
    show("SEARCH", *req("GET", "/search?q=variable", token))
    show("MENTORS", *req("GET", "/mentors"))
    show("MENTOR_FILTERS", *req("GET", "/mentors/filters"))
    show("DRIVE_STATUS", *req("GET", "/drive/status", token))
    show("CAL_STATUS", *req("GET", "/calendar/status", token))
    show("CHATBOT", *req("GET", "/chatbot/options", token))
    show("ADMIN_STATS", *req("GET", "/admin/stats", token))
    show("ADMIN_USERS", *req("GET", "/admin/users?role=student", token))
    show("STUDENT_VERIF", *req("GET", "/student/verification", token))
    show("FORGOT", *req("POST", "/auth/forgot-password", body={"email": "demo@talimi.app"}))
    show("REGISTER_DUP", *req("POST", "/auth/register", body={
        "name": "Dup", "email": "demo@talimi.app", "password": "password12", "password_confirmation": "password12"
    }))

    status, created = req("POST", "/courses", token, {"name": "Audit Course"})
    show("COURSE_CREATE", status, created)
    course = created.get("course") or created.get("data") or {}
    course_id = course.get("id")
    if course_id:
        show("COURSE_GET", *req("GET", f"/courses/{course_id}", token))
        show("COURSE_PUT", *req("PUT", f"/courses/{course_id}", token, {"name": "Audit Course Renamed"}))
        show("COURSE_DEL", *req("DELETE", f"/courses/{course_id}", token))

    status, mentor_login = req("POST", "/auth/login", body={"email": "mentor@talimi.app", "password": "password"})
    mentor_token = mentor_login.get("token")
    show("LOGIN_MENTOR", status, {"has_token": bool(mentor_token)})
    if mentor_token:
        show("MENTOR_ME", *req("GET", "/auth/me", mentor_token))
        show("MENTOR_PROFILE", *req("GET", "/mentor/profile", mentor_token))
        show("MENTOR_AVAIL", *req("GET", "/mentor/availability", mentor_token))
        show("MENTOR_EARN", *req("GET", "/mentor/earnings", mentor_token))
        show("MENTOR_STUDENTS", *req("GET", "/mentor/students", mentor_token))

    status, admin_login = req("POST", "/auth/login", body={"email": "admin@talimi.co", "password": "Admin@12345"})
    admin_token = admin_login.get("token")
    show("LOGIN_ADMIN", status, {"has_token": bool(admin_token)})
    if admin_token:
        show("ADMIN_STATS_OK", *req("GET", "/admin/stats", admin_token))
        show("ADMIN_MENTORS", *req("GET", "/admin/mentors", admin_token))
        show("ADMIN_FORUM_STATS", *req("GET", "/admin/forum/stats", admin_token))
        show("ADMIN_FORUM_REPORTS", *req("GET", "/admin/forum/reports", admin_token))
        show("ADMIN_STUDENT_VERIF", *req("GET", "/admin/student-verifications", admin_token))
        show("ADMIN_SUPPORT", *req("GET", "/admin/support-reports", admin_token))
        show("ADMIN_BLOG", *req("GET", "/admin/blog", admin_token))

    status, other = req("POST", "/auth/register", body={
        "name": "Audit Other",
        "email": "audit-other@example.test",
        "password": "password12",
        "password_confirmation": "password12",
    })
    show("REGISTER_OTHER", status, {"has_token": bool(other.get("token"))})
    other_token = other.get("token")
    if other_token and token:
        # IDOR: other user tries demo student's first summary (seeded)
        show("IDOR_SUMMARY", *req("GET", "/summaries/1", other_token))
        show("IDOR_COURSE", *req("GET", "/courses/1", other_token))
        show("IDOR_DECK", *req("GET", "/decks/1", other_token))
        show("IDOR_ADMIN", *req("GET", "/admin/stats", other_token))

    show("LOGOUT", *req("POST", "/auth/logout", token))
    show("ME_AFTER_LOGOUT", *req("GET", "/auth/me", token))
    return 0


if __name__ == "__main__":
    sys.exit(main())
