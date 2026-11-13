import { useCallback, useEffect, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import { GraduationCap, Plus, Pencil, Trash2 } from "lucide-react";
import { studentApi, type CourseDto } from "@/lib/student-api";
import { ApiError, toList } from "@/lib/api";
import { toast } from "sonner";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { fill, useAppT, tx } from "@/lib/i18n-app";

export const Route = createFileRoute("/courses")({
  head: () => ({ meta: [{ title: "Courses — Talimi" }] }),
  component: CoursesPage,
});

const COLOR_CHOICES = ["#6366f1", "#0ea5e9", "#10b981", "#f59e0b", "#ef4444", "#8b5cf6", "#ec4899"];

function CoursesPage() {
  const { t } = useAppT();
  const [courses, setCourses] = useState<CourseDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [dialog, setDialog] = useState(false);
  const [editing, setEditing] = useState<CourseDto | null>(null);
  const [name, setName] = useState("");
  const [color, setColor] = useState(COLOR_CHOICES[0]);

  const loadCourses = useCallback(
    () =>
      studentApi
        .courses()
        .then((result) => setCourses(toList(result)))
        .catch((cause) =>
          setError(cause instanceof ApiError ? tx(cause.message) : t.courses.loadFailed),
        )
        .finally(() => setLoading(false)),
    [t],
  );

  useEffect(() => {
    void loadCourses();
  }, [loadCourses]);
  // A course created on the recording screen (or a finished upload) lands here too.
  useStudentDataRefresh(["courses", "summaries"], loadCourses);

  function openCreate() {
    setEditing(null);
    setName("");
    setColor(COLOR_CHOICES[0]);
    setDialog(true);
  }

  function openEdit(course: CourseDto) {
    setEditing(course);
    setName(course.name);
    setColor(course.color?.startsWith("#") ? course.color : COLOR_CHOICES[0]);
    setDialog(true);
  }

  async function saveCourse() {
    if (!name.trim()) return;
    try {
      if (editing) {
        const updated = await studentApi.updateCourse(editing.id, { name: name.trim(), color });
        setCourses((list) =>
          list.map((c) => (String(c.id) === String(editing.id) ? { ...c, ...updated } : c)),
        );
      } else {
        const created = await studentApi.createCourse(name.trim());
        await studentApi.updateCourse(created.id, { color }).catch(() => undefined);
        // A background refresh can already have returned the new course; never list it twice.
        setCourses((list) =>
          list.some((c) => String(c.id) === String(created.id))
            ? list.map((c) => (String(c.id) === String(created.id) ? { ...c, color } : c))
            : [...list, { ...created, color }],
        );
      }
      announceStudentDataChange("courses");
      setName("");
      setDialog(false);
    } catch (cause) {
      toast.error(
        cause instanceof ApiError
          ? cause.message
          : editing
            ? t.courses.updateFailed
            : t.courses.createFailed,
      );
    }
  }

  async function removeCourse(course: CourseDto) {
    if (!window.confirm(t.courses.deleteConfirm)) return;
    try {
      await studentApi.deleteCourse(course.id);
      setCourses((list) => list.filter((c) => String(c.id) !== String(course.id)));
      announceStudentDataChange("courses");
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.courses.deleteFailed);
    }
  }

  return (
    <AppShell
      title={t.courses.title}
      activeLabel="Courses"
      action={
        <Dialog open={dialog} onOpenChange={setDialog}>
          <DialogTrigger asChild>
            <Button variant="hero" size="sm" onClick={openCreate}>
              <Plus className="h-4 w-4" />{" "}
              <span className="hidden sm:inline">{t.courses.newCourse}</span>
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{editing ? t.courses.editTitle : t.courses.createTitle}</DialogTitle>
            </DialogHeader>
            <div className="space-y-4">
              <Input
                placeholder={t.courses.namePlaceholder}
                value={name}
                onChange={(e) => setName(e.target.value)}
              />
              <div>
                <p className="mb-2 text-sm text-muted-foreground">{t.courses.colorLabel}</p>
                <div className="flex flex-wrap gap-2">
                  {COLOR_CHOICES.map((choice) => (
                    <button
                      key={choice}
                      type="button"
                      aria-label={choice}
                      onClick={() => setColor(choice)}
                      className={`h-8 w-8 rounded-full transition-transform ${color === choice ? "ring-2 ring-foreground ring-offset-2 ring-offset-background scale-110" : ""}`}
                      style={{ backgroundColor: choice }}
                    />
                  ))}
                </div>
              </div>
            </div>
            <DialogFooter>
              <Button variant="brand" onClick={() => void saveCourse()}>
                {editing ? t.courses.save : t.courses.create}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      }
    >
      <div className="mb-6">
        <h2 className="font-display text-2xl font-bold">{t.courses.heading}</h2>
        <p className="mt-1 text-muted-foreground">{t.courses.headingBody}</p>
      </div>
      {loading && (
        <div className="grid min-h-48 place-items-center text-sm text-muted-foreground">
          {t.courses.loading}
        </div>
      )}
      {error && (
        <p role="alert" className="mb-4 text-sm text-destructive">
          {error}
        </p>
      )}
      {!loading && !error && courses.length === 0 && (
        <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-center text-sm text-muted-foreground">
          {t.courses.noCourses}
        </div>
      )}
      <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        {courses.map((course) => (
          <Card
            key={course.id}
            className="group relative h-full border-border/70 p-5 shadow-soft transition-shadow hover:shadow-md"
          >
            <div className="flex items-start justify-between gap-2">
              <div
                className="grid h-11 w-11 place-items-center rounded-xl bg-primary text-primary-foreground"
                style={
                  course.color?.startsWith("#") ? { backgroundColor: course.color } : undefined
                }
              >
                <GraduationCap className="h-5 w-5" />
              </div>
              <div className="relative z-10 flex gap-1">
                <Button
                  variant="ghost"
                  size="icon"
                  onClick={() => openEdit(course)}
                  aria-label={t.courses.editTitle}
                >
                  <Pencil className="h-4 w-4" />
                </Button>
                <Button
                  variant="ghost"
                  size="icon"
                  onClick={() => void removeCourse(course)}
                  aria-label={t.courses.delete}
                >
                  <Trash2 className="h-4 w-4" />
                </Button>
              </div>
            </div>
            <h3 className="mt-4 font-semibold">{course.name}</h3>
            <Badge variant="secondary" className="mt-2">
              {fill(t.courses.lecturesCount, { count: course.lectures_count ?? 0 })}
            </Badge>
            <Link
              to="/summaries"
              search={{ course: String(course.id) }}
              className="absolute inset-0 rounded-xl focus-visible:outline-2 focus-visible:outline-primary"
              aria-label={course.name}
            >
              <span className="sr-only">{course.name}</span>
            </Link>
          </Card>
        ))}
      </div>
    </AppShell>
  );
}
