"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState, type FormEvent } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiCreateCenterAdminCourse,
  apiGetCenterAdminCourses,
  CenterAdminCourseValidationError,
  type CenterAdminCourseListResponse,
} from "@/lib/admin";
import { apiGetMe, type AuthUser } from "@/lib/auth";

function slugify(value: string): string {
  return value.normalize("NFKD").replace(/[\u0300-\u036f]/g, "")
    .toLowerCase().trim().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "");
}

export default function CourseCreateClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [options, setOptions] = useState<CenterAdminCourseListResponse | null>(null);
  const [title, setTitle] = useState("");
  const [slug, setSlug] = useState("");
  const [slugEdited, setSlugEdited] = useState(false);
  const [languageId, setLanguageId] = useState("");
  const [levelId, setLevelId] = useState("");
  const [studyFormat, setStudyFormat] = useState<"online" | "in_person" | "hybrid">("online");
  const [sourceLocale, setSourceLocale] = useState("");
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [retryKey, setRetryKey] = useState(0);

  useEffect(() => {
    let active = true;
    void apiGetMe()
      .then((currentUser) => { if (active) setUser(currentUser); })
      .catch((reason: unknown) => { if (active) setError(reason instanceof Error ? reason.message : "Authentication required."); })
      .finally(() => { if (active) setAuthResolved(true); });
    return () => { active = false; };
  }, []);

  const canManage = Boolean(user && hasCenterRole(
    user.centers.find((center) => center.slug === centerSlug),
    "center_admin"
  ));

  function clearFieldError(field: string) {
    setFieldErrors((current) => {
      if (!(field in current)) return current;
      const next = { ...current };
      delete next[field];
      return next;
    });
  }

  useEffect(() => {
    if (!authResolved || !user || !canManage) {
      return;
    }
    let active = true;
    void apiGetCenterAdminCourses(centerSlug, { perPage: 1 })
      .then((response) => {
        if (!active) return;
        setOptions(response);
        setSourceLocale(response.center.default_locale || "en");
        setLanguageId("");
        setLevelId("");
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Could not load this center’s course options.");
      })
      .finally(() => { if (active) setIsLoading(false); });
    return () => { active = false; };
  }, [authResolved, canManage, centerSlug, retryKey, user]);

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (isSubmitting) return;
    setError("");
    setFieldErrors({});
    if (!languageId || !levelId) {
      setError("Add an active language and level to this center before creating a course.");
      return;
    }
    setIsSubmitting(true);
    try {
      const course = await apiCreateCenterAdminCourse(centerSlug, {
        title: title.trim(),
        slug: slug.trim(),
        language_id: Number(languageId),
        level_id: Number(levelId),
        study_format: studyFormat,
        source_locale: sourceLocale.trim(),
      });
      router.push(`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(course.slug)}`);
    } catch (reason: unknown) {
      if (reason instanceof CenterAdminCourseValidationError) {
        setFieldErrors({ [reason.field]: reason.message });
      }
      setError(reason instanceof Error ? reason.message : "Failed to create course.");
      setIsSubmitting(false);
    }
  }

  if (!authResolved || (isLoading && !error && canManage)) {
    return <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">Loading center course options…</div>;
  }

  if (!user) {
    return <div role="alert" className="mx-auto max-w-xl p-8 text-center text-sm text-rose-700">{error || "Authentication required."}</div>;
  }

  return (
    <DashboardLayout user={user} activeCenterSlug={centerSlug} showCenterSwitcher={false}>
      <main className="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6">
        <header>
          <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses`} className="text-sm font-bold text-[#0e8988] hover:underline">← {options?.center.name ?? centerSlug}</Link>
          <h1 className="mt-4 text-3xl font-extrabold tracking-tight text-[#092443]">Create Course</h1>
          <p className="mt-2 text-sm text-slate-600">Set up the course identity. You can add its curriculum in the editor after creation.</p>
        </header>

        {!canManage ? (
          <section role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-sm text-rose-800">This center is unavailable or you do not have center administrator access.</section>
        ) : error && !options ? (
          <section role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-800"><p>{error}</p><button type="button" onClick={() => { setError(""); setIsLoading(true); setRetryKey((value) => value + 1); }} className="mt-3 rounded-lg border border-rose-300 px-4 py-2 font-bold">Retry</button></section>
        ) : options ? (
          <form onSubmit={handleSubmit} className="space-y-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
            {error && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</div>}
            <div>
              <label htmlFor="course-title" className="mb-1.5 block text-sm font-bold text-slate-800">Course title</label>
              <input id="course-title" required maxLength={255} value={title} aria-invalid={Boolean(fieldErrors.title)} aria-describedby={fieldErrors.title ? "course-title-error" : undefined} onChange={(event) => { const value = event.target.value; setTitle(value); clearFieldError("title"); if (!slugEdited) setSlug(slugify(value)); }} className="min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm outline-none focus:border-[#0e8988]" />
              {fieldErrors.title && <p id="course-title-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.title}</p>}
            </div>
            <div>
              <label htmlFor="course-slug" className="mb-1.5 block text-sm font-bold text-slate-800">Slug</label>
              <input id="course-slug" required maxLength={150} pattern="[a-zA-Z0-9_-]+" value={slug} aria-invalid={Boolean(fieldErrors.slug)} aria-describedby={fieldErrors.slug ? "course-slug-error" : undefined} onChange={(event) => { setSlugEdited(true); setSlug(slugify(event.target.value)); clearFieldError("slug"); }} className="min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm outline-none focus:border-[#0e8988]" />
              {fieldErrors.slug && <p id="course-slug-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.slug}</p>}
              <p className="mt-1 text-xs text-slate-500">Used in the course URL. Only letters, numbers and hyphens are accepted.</p>
            </div>
            <div className="grid gap-5 sm:grid-cols-2">
              <div>
                <label htmlFor="course-language" className="mb-1.5 block text-sm font-bold text-slate-800">Language</label>
                <select id="course-language" required value={languageId} aria-invalid={Boolean(fieldErrors.language_id)} aria-describedby={fieldErrors.language_id ? "course-language-error" : undefined} onChange={(event) => { setLanguageId(event.target.value); clearFieldError("language_id"); }} className="min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm">
                  <option value="">Choose a language</option>
                  {options.language_options.map((language) => <option key={language.id} value={language.id}>{language.name} ({language.code})</option>)}
                </select>
                {fieldErrors.language_id && <p id="course-language-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.language_id}</p>}
              </div>
              <div>
                <label htmlFor="course-level" className="mb-1.5 block text-sm font-bold text-slate-800">Level</label>
                <select id="course-level" required value={levelId} aria-invalid={Boolean(fieldErrors.level_id)} aria-describedby={fieldErrors.level_id ? "course-level-error" : undefined} onChange={(event) => { setLevelId(event.target.value); clearFieldError("level_id"); }} className="min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm">
                  <option value="">Choose a level</option>
                  {options.level_options.map((level) => <option key={level.id} value={level.id}>{level.name} ({level.code})</option>)}
                </select>
                {fieldErrors.level_id && <p id="course-level-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.level_id}</p>}
              </div>
            </div>
            <div className="grid gap-5 sm:grid-cols-2">
              <div>
                <label htmlFor="study-format" className="mb-1.5 block text-sm font-bold text-slate-800">Study format</label>
                <select id="study-format" value={studyFormat} aria-invalid={Boolean(fieldErrors.study_format)} aria-describedby={fieldErrors.study_format ? "study-format-error" : undefined} onChange={(event) => { setStudyFormat(event.target.value as typeof studyFormat); clearFieldError("study_format"); }} className="min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm">
                  <option value="online">Online</option><option value="in_person">In person</option><option value="hybrid">Hybrid</option>
                </select>
                {fieldErrors.study_format && <p id="study-format-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.study_format}</p>}
              </div>
              <div>
                <label htmlFor="source-locale" className="mb-1.5 block text-sm font-bold text-slate-800">Source locale</label>
                <input id="source-locale" required maxLength={35} value={sourceLocale} aria-invalid={Boolean(fieldErrors.source_locale)} aria-describedby={fieldErrors.source_locale ? "source-locale-error" : undefined} onChange={(event) => { setSourceLocale(event.target.value); clearFieldError("source_locale"); }} className="min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm outline-none focus:border-[#0e8988]" />
                {fieldErrors.source_locale && <p id="source-locale-error" role="alert" className="mt-1 text-xs text-rose-700">{fieldErrors.source_locale}</p>}
              </div>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-5">
              <p className="text-xs font-semibold text-slate-500">New courses start as drafts.</p>
              <button type="submit" disabled={isSubmitting || !options.language_options.length || !options.level_options.length} className="min-h-11 rounded-xl bg-[#092443] px-5 text-sm font-bold text-white hover:bg-[#12385f] disabled:cursor-not-allowed disabled:opacity-50">{isSubmitting ? "Creating…" : "Create Draft Course"}</button>
            </div>
            {(!options.language_options.length || !options.level_options.length) && <p className="text-sm text-amber-800">This center needs at least one language and one level before you can create a course.</p>}
          </form>
        ) : null}
      </main>
    </DashboardLayout>
  );
}
