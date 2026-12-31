"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useEffect, useMemo, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import StudentEnrollmentBillingPanel from "@/components/admin/students/student-enrollment-billing-panel";
import { apiGetMe, type AuthUser, type UserCenterMembership } from "@/lib/auth";
import { apiGetCenterAdminCourses, apiGetPlatformCenters, type CenterAdminCourse, type PlatformCenter } from "@/lib/admin";
import { apiGetCenterAdminEnrollments, type CenterAdminEnrollmentRecord, type CenterAdminEnrollmentsResponse } from "@/lib/admin-enrollments";

type PaymentCenter = Pick<PlatformCenter, "id" | "name" | "slug" | "status"> & { timezone?: string };

function isCenterAdmin(center: UserCenterMembership): boolean {
  return center.status === "active" && (center.center_status ?? "active") === "active" && hasCenterRole(center, "center_admin");
}

export default function AdminPaymentsClient() {
  const searchParams = useSearchParams();
  const requestedCenter = searchParams.get("center") ?? "";
  const [user, setUser] = useState<AuthUser | null>(null);
  const [centers, setCenters] = useState<PaymentCenter[]>([]);
  const [courses, setCourses] = useState<CenterAdminCourse[]>([]);
  const [coursesLoadedForCenter, setCoursesLoadedForCenter] = useState("");
  const [courseError, setCourseError] = useState("");
  const [centerSlug, setCenterSlug] = useState(requestedCenter);
  const [courseId, setCourseId] = useState("");
  const [data, setData] = useState<CenterAdminEnrollmentsResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [query, setQuery] = useState("");
  const [sort, setSort] = useState<"expiry" | "course" | "paid_at" | "student">("expiry");
  const [page, setPage] = useState(1);
  const [selectedEnrollmentId, setSelectedEnrollmentId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadedRequest, setLoadedRequest] = useState("");
  const [refreshVersion, setRefreshVersion] = useState(0);
  const [error, setError] = useState("");

  useEffect(() => {
    let alive = true;
    void apiGetMe().then(async (authenticatedUser) => {
      if (!alive) return;
      if (!authenticatedUser) {
        setError("Sign in required.");
        return;
      }
      setUser(authenticatedUser);
      if (authenticatedUser.is_platform_admin) {
        const firstPage = await apiGetPlatformCenters({ status: "active", page: 1, per_page: 100 });
        const remainingPages = await Promise.all(Array.from(
          { length: Math.max(0, firstPage.last_page - 1) },
          (_, index) => apiGetPlatformCenters({ status: "active", page: index + 2, per_page: 100 })
        ));
        if (alive) setCenters([firstPage, ...remainingPages].flatMap((result) => result.data));
      } else {
        setCenters(authenticatedUser.centers.filter(isCenterAdmin));
      }
    }).catch((reason: unknown) => {
      if (alive) setError(reason instanceof Error ? reason.message : "Unable to verify administrator access.");
    }).finally(() => {
      if (alive) setLoading(false);
    });
    return () => { alive = false; };
  }, []);

  const resolvedCenterSlug = centers.some((center) => center.slug === centerSlug)
    ? centerSlug
    : centers.some((center) => center.slug === requestedCenter)
      ? requestedCenter
      : centers[0]?.slug ?? "";
  const selectedCourse = courses.find((course) => String(course.id) === courseId) ?? null;
  const requestKey = `${resolvedCenterSlug}:${courseId}:${query}:${sort}:${page}:${refreshVersion}`;

  useEffect(() => {
    if (!user || !resolvedCenterSlug) return;
    let alive = true;
    void (async () => {
      const firstPage = await apiGetCenterAdminCourses(resolvedCenterSlug, { page: 1, perPage: 100 });
      const remainingPages = await Promise.all(Array.from(
        { length: Math.max(0, firstPage.courses.last_page - 1) },
        (_, index) => apiGetCenterAdminCourses(resolvedCenterSlug, { page: index + 2, perPage: 100 })
      ));
      const loadedCourses = [firstPage, ...remainingPages].flatMap((result) => result.courses.data);
      if (alive) {
        setCourseError("");
        setCourses(loadedCourses);
        setCoursesLoadedForCenter(resolvedCenterSlug);
      }
    })().catch((reason: unknown) => {
      if (alive) {
        setCourseError(reason instanceof Error ? reason.message : "Unable to load center courses.");
        setCourses([]);
        setCoursesLoadedForCenter(resolvedCenterSlug);
      }
    });
    return () => { alive = false; };
  }, [resolvedCenterSlug, user]);

  useEffect(() => {
    if (!user || !resolvedCenterSlug || !courseId) return;
    let alive = true;
    void apiGetCenterAdminEnrollments(resolvedCenterSlug, { search: query, sort, courseId: Number(courseId), page, perPage: 20 })
      .then((result) => {
        if (alive) {
          setData(result);
          setLoadedRequest(requestKey);
        }
      })
      .catch((reason: unknown) => {
        if (alive) {
          setData(null);
          setError(reason instanceof Error ? reason.message : "Unable to load student enrollments.");
          setLoadedRequest(requestKey);
        }
      })
      .finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [courseId, page, query, requestKey, resolvedCenterSlug, sort, user]);

  const selectedCenter = centers.find((center) => center.slug === resolvedCenterSlug);
  const enrollments = data?.enrollments.data ?? [];
  const selectedEnrollment = enrollments.find((enrollment) => enrollment.id === selectedEnrollmentId) ?? null;
  const lastPage = data?.enrollments.last_page ?? 1;
  const memberships = useMemo(() => new Map(user?.centers.map((center) => [center.slug, center]) ?? []), [user]);
  const isLoading = loading || Boolean(courseId && loadedRequest !== requestKey);
  const isLoadingCourses = Boolean(resolvedCenterSlug && coursesLoadedForCenter !== resolvedCenterSlug);

  if (loading && !user) {
    return <div className="p-10 text-center">Verifying administrator access...</div>;
  }

  if (!user) {
    return <main className="p-10 text-center">{error || <>Sign in required. <Link href="/login" className="font-bold underline">Login</Link></>}</main>;
  }

  return (
    <DashboardLayout user={user} activeCenterSlug={memberships.has(resolvedCenterSlug) ? resolvedCenterSlug : undefined} showCenterSwitcher={false}>
      <main className="mx-auto max-w-7xl space-y-5 px-4 py-8 sm:px-6 lg:px-8">
        <header>
          <p className="text-xs font-bold uppercase text-teal-700">{user?.is_platform_admin ? "Platform Administration" : "Center Administration"}</p>
          <h1 className="mt-1 text-2xl font-black text-[#092443]">Student Payments</h1>
          <p className="mt-1 max-w-3xl text-sm leading-6 text-slate-600">Start with the course and its published fee, then choose an enrolled student to manage that student’s monthly payments.</p>
        </header>

        {error && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}

        {centers.length === 0 && !loading ? (
          <p className="rounded-xl border bg-white p-6 text-sm text-slate-600">No accessible active centers were found.</p>
        ) : (
          <>
            <form className="flex flex-wrap items-end gap-3 rounded-xl border bg-white p-4" onSubmit={(event) => { event.preventDefault(); setError(""); setPage(1); setQuery(searchInput.trim()); }}>
              {user.is_platform_admin && <label className="min-w-[220px] flex-1 text-xs font-bold">
                Center
                <select value={resolvedCenterSlug} onChange={(event) => { setError(""); setCourseError(""); setCenterSlug(event.target.value); setCourseId(""); setSelectedEnrollmentId(null); setPage(1); setData(null); setCourses([]); setCoursesLoadedForCenter(""); }} className="mt-1 min-h-10 w-full rounded-lg border px-3 text-sm font-normal">
                  {centers.map((center) => <option key={center.id} value={center.slug}>{center.name}</option>)}
                </select>
              </label>}
              <label className="min-w-[260px] flex-[2] text-xs font-bold">
                Course
                <select value={courseId} disabled={isLoadingCourses || courses.length === 0} onChange={(event) => { setError(""); setCourseId(event.target.value); setSelectedEnrollmentId(null); setData(null); setPage(1); setSearchInput(""); setQuery(""); }} className="mt-1 min-h-10 w-full rounded-lg border px-3 text-sm font-normal">
                  <option value="">{isLoadingCourses ? "Loading courses..." : "Select a course first"}</option>
                  {courses.map((course) => <option key={course.id} value={course.id}>{course.title} · {course.language?.name ?? "Language"}</option>)}
                </select>
              </label>
              <label className="min-w-[220px] flex-[2] text-xs font-bold">
                Search students in this course
                <input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} disabled={!courseId} placeholder="Name, email, student code..." className="mt-1 min-h-10 w-full rounded-lg border px-3 text-sm font-normal disabled:bg-slate-50" />
              </label>
              <label className="min-w-[200px] text-xs font-bold">
                Sort by
                <select value={sort} disabled={!courseId} onChange={(event) => { setSort(event.target.value as typeof sort); setPage(1); }} className="mt-1 min-h-10 w-full rounded-lg border px-3 text-sm font-normal disabled:bg-slate-50">
                  <option value="expiry">Closest payment due date</option>
                  <option value="paid_at">Most recent payment</option>
                  <option value="student">Student</option>
                </select>
              </label>
              <button disabled={!courseId} className="min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white disabled:opacity-40">Search</button>
              {query && <button type="button" onClick={() => { setError(""); setSearchInput(""); setQuery(""); setPage(1); }} className="min-h-10 rounded-lg border px-3 text-sm font-bold text-slate-600">Clear</button>}
            </form>

            {courseError && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{courseError}</p>}
            {selectedCourse && (
              <section className="grid gap-3 rounded-xl border border-teal-200 bg-teal-50/70 p-4 sm:grid-cols-3">
                <div><p className="text-[10px] font-bold uppercase text-teal-800">Selected course</p><p className="mt-1 font-bold text-[#092443]">{selectedCourse.title}</p></div>
                <div><p className="text-[10px] font-bold uppercase text-teal-800">Course price</p><p className="mt-1 font-semibold text-[#092443]">{selectedCourse.price ?? "—"} {selectedCourse.currency}</p><p className="text-[11px] text-slate-600">Published course price; it is not automatically treated as a monthly fee.</p></div>
                <div><p className="text-[10px] font-bold uppercase text-teal-800">Standard monthly rate</p><p className="mt-1 font-semibold text-[#092443]">{selectedCourse.monthly_fee_amount ?? "Not configured"} {selectedCourse.currency}</p></div>
              </section>
            )}

            <section className="overflow-hidden rounded-xl border bg-white">
              {!courseId ? <p className="p-8 text-center text-sm text-slate-500">Select a course to see the students enrolled in it.</p> : isLoading ? <p className="p-8 text-center text-sm text-slate-500">Loading enrolled students...</p> : selectedEnrollment ? (
                <div className="p-4 sm:p-5">
                  <button type="button" onClick={() => setSelectedEnrollmentId(null)} className="mb-4 text-xs font-bold text-teal-800 underline">Back to students</button>
                  <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div><p className="text-xs font-bold uppercase text-teal-700">Payment account</p><h2 className="mt-1 text-lg font-black text-[#092443]">{selectedEnrollment.student?.name ?? "Student"}</h2><p className="mt-1 text-xs text-slate-500">{selectedEnrollment.student?.student_code ?? "—"} · {selectedCourse?.title ?? selectedEnrollment.course?.title}</p></div>
                    {selectedEnrollment.billing_summary && <BillingAlert summary={selectedEnrollment.billing_summary} />}
                  </div>
                  <StudentEnrollmentBillingPanel
                    centerSlug={resolvedCenterSlug}
                    centerTimezone={data?.center.timezone ?? "UTC"}
                    onBillingChange={() => setRefreshVersion((version) => version + 1)}
                    enrollment={{ id: selectedEnrollment.id, start_at: selectedEnrollment.start_at, course: selectedEnrollment.course, cohort: selectedEnrollment.cohort ? { id: selectedEnrollment.cohort.id, name: selectedEnrollment.cohort.name, status: selectedEnrollment.cohort.status } : null }}
                  />
                </div>
              ) : enrollments.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">No student enrollments match this course and search.</p> : (
                <div className="divide-y">
                  {enrollments.map((enrollment) => <EnrollmentPaymentRow key={enrollment.id} centerTimezone={data?.center.timezone ?? "UTC"} enrollment={enrollment} onSelect={() => setSelectedEnrollmentId(enrollment.id)} />)}
                </div>
              )}
              {!selectedEnrollment && courseId && <div className="flex items-center justify-between border-t px-4 py-3 text-xs">
                <span>{data?.enrollments.total ?? 0} enrollments · {data?.center.name ?? selectedCenter?.name ?? ""}</span>
                <div className="flex items-center gap-2">
                  <button disabled={page <= 1 || isLoading} onClick={() => { setError(""); setPage((current) => current - 1); }} className="rounded border px-3 py-1 disabled:opacity-40">Previous</button>
                  <span>Page {page}/{lastPage}</span>
                  <button disabled={page >= lastPage || isLoading} onClick={() => { setError(""); setPage((current) => current + 1); }} className="rounded border px-3 py-1 disabled:opacity-40">Next</button>
                </div>
              </div>}
            </section>
          </>
        )}
      </main>
    </DashboardLayout>
  );
}

function EnrollmentPaymentRow({ centerTimezone, enrollment, onSelect }: { centerTimezone: string; enrollment: CenterAdminEnrollmentRecord; onSelect: () => void }) {
  return (
    <article className="p-4 sm:p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="font-bold text-[#092443]">{enrollment.student?.name ?? "Student"}</p>
          <p className="mt-1 text-xs text-slate-500">{enrollment.student?.student_code ?? "—"} · {enrollment.student?.email ?? "—"}</p>
          <p className="mt-2 text-sm font-semibold text-slate-800">{enrollment.course?.title ?? "Course not selected"}{enrollment.cohort ? ` · ${enrollment.cohort.name}` : ""}</p>
          <p className="mt-1 text-[11px] text-slate-500">{enrollment.last_paid_at ? `Last payment: ${formatPaymentDate(enrollment.last_paid_at, centerTimezone)}` : "No payment recorded"}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {enrollment.billing_summary && <BillingAlert summary={enrollment.billing_summary} />}
          <span className="rounded-full bg-slate-100 px-3 py-1 text-[10px] font-bold uppercase text-slate-600">{enrollment.status.replaceAll("_", " ")}</span>
          <button type="button" onClick={onSelect} className="min-h-9 rounded-lg bg-[#092443] px-3 text-xs font-bold text-white">Manage payments</button>
        </div>
      </div>
    </article>
  );
}

function formatPaymentDate(value: string, timezone: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.valueOf())) return value;
  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short", timeZone: timezone }).format(date);
}

function BillingAlert({ summary }: { summary: NonNullable<CenterAdminEnrollmentRecord["billing_summary"]> }) {
  const labels = {
    not_configured: "Payment setup needed",
    upcoming: "Payment upcoming",
    due: "Payment due today",
    covered: summary.expiring_soon ? "Payment due soon" : "Paid / covered",
    overdue: "Payment overdue",
  } as const;
  const colors = {
    not_configured: "bg-slate-100 text-slate-700",
    upcoming: "bg-sky-100 text-sky-800",
    due: "bg-amber-100 text-amber-900",
    covered: summary.expiring_soon ? "bg-amber-100 text-amber-900" : "bg-emerald-100 text-emerald-800",
    overdue: "bg-rose-100 text-rose-800",
  } as const;

  return <span className={`rounded-full px-3 py-1 text-[10px] font-bold ${colors[summary.status]}`}>{labels[summary.status]}{summary.coverage_until ? ` · ${summary.coverage_until}` : ""}</span>;
}
