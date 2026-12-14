"use client";

import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  buildDashboardKpiCards,
  buildNeedsAttentionItems,
  buildQuickActions,
  isCenterDashboardEmpty,
  REPORTING_PERIODS,
} from "@/components/admin/dashboard/center-dashboard-helpers.mjs";
import {
  apiGetCenterAdminDashboard,
  type CenterAdminDashboardResponse,
  type DashboardPeriodKey,
} from "@/lib/admin-dashboard";
import { apiGetMe, type AuthUser } from "@/lib/auth";

interface CenterDashboardClientProps {
  centerSlug: string;
}

function formatActivityDate(value: string | null): string {
  if (!value) return "Recently";
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return "Recently";
  return parsed.toLocaleString(undefined, {
    month: "short",
    day: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export default function CenterDashboardClient({
  centerSlug,
}: CenterDashboardClientProps) {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authLoading, setAuthLoading] = useState(true);
  const [period, setPeriod] = useState<DashboardPeriodKey>("30d");
  const [dashboard, setDashboard] = useState<CenterAdminDashboardResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    apiGetMe()
      .then((me) => {
        if (!active) return;
        if (!me) {
          router.replace(`/login?redirect=${encodeURIComponent(`/admin/centers/${centerSlug}/dashboard`)}`);
          return;
        }
        setUser(me);
        const matchedCenter = resolveActiveCenter(me, centerSlug);
        if (!matchedCenter || !hasCenterRole(matchedCenter, "center_admin")) {
          if (me.is_platform_admin) {
            router.replace("/admin/learning");
          } else {
            router.replace("/my-learning");
          }
          return;
        }
        setAuthLoading(false);
      })
      .catch(() => {
        if (!active) return;
        router.replace(`/login?redirect=${encodeURIComponent(`/admin/centers/${centerSlug}/dashboard`)}`);
      });

    return () => {
      active = false;
    };
  }, [centerSlug, router]);

  const loadDashboard = useCallback(
    async (selectedPeriod: DashboardPeriodKey) => {
      setLoading(true);
      setError(null);
      try {
        const res = await apiGetCenterAdminDashboard(centerSlug, selectedPeriod);
        setDashboard(res);
      } catch (err) {
        setError(
          err instanceof Error
            ? err.message
            : "Unable to load operational dashboard data."
        );
      } finally {
        setLoading(false);
      }
    },
    [centerSlug]
  );

  useEffect(() => {
    if (authLoading) return;
    let active = true;
    apiGetCenterAdminDashboard(centerSlug, period)
      .then((res) => {
        if (!active) return;
        setDashboard(res);
        setError(null);
      })
      .catch((err) => {
        if (!active) return;
        setError(
          err instanceof Error
            ? err.message
            : "Unable to load operational dashboard data."
        );
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [authLoading, centerSlug, period]);

  const handlePeriodChange = (nextPeriod: DashboardPeriodKey) => {
    setLoading(true);
    setError(null);
    setPeriod(nextPeriod);
  };

  if (authLoading || !user) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-600">
        Loading center dashboard…
      </div>
    );
  }

  const centerInfo = dashboard?.center;
  const displayCenterName =
    centerInfo?.name || resolveActiveCenter(user, centerSlug)?.name || "Language Center";
  const displayLogo =
    centerInfo?.logo_url ?? resolveActiveCenter(user, centerSlug)?.logo_url ?? null;
  const formattedToday = new Date().toLocaleDateString(undefined, {
    weekday: "long",
    year: "numeric",
    month: "long",
    day: "numeric",
  });

  const kpiCards = buildDashboardKpiCards(
    centerSlug,
    dashboard?.kpis,
    dashboard?.reporting_period.label,
    dashboard?.reporting_period.key
  );
  const attentionItems = buildNeedsAttentionItems(
    centerSlug,
    dashboard?.needs_attention,
    dashboard?.reporting_period.inactive_student_days ?? 14
  );
  const quickActions = buildQuickActions(centerSlug, dashboard?.learning_overview);
  const isEmpty = !loading && !error && isCenterDashboardEmpty(dashboard);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/dashboard`)}
    >
      <div className="space-y-6">
        {/* Header & Period Selector */}
        <section
          aria-labelledby="dashboard-heading"
          className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
        >
          <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div className="flex items-center gap-4">
              {displayLogo ? (
                <Image
                  src={displayLogo}
                  alt={`${displayCenterName} logo`}
                  width={56}
                  height={56}
                  unoptimized
                  className="h-14 w-14 shrink-0 rounded-2xl border border-slate-200 bg-white object-cover"
                />
              ) : (
                <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-[#092443] text-[#f6a23b]">
                  <svg
                    className="h-7 w-7"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="2"
                    aria-hidden="true"
                  >
                    <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
                    <path d="M6 12v5c3 3 9 3 12 0v-5" />
                  </svg>
                </div>
              )}
              <div>
                <p className="text-xs font-bold tracking-wider text-teal-700 uppercase">
                  {formattedToday}
                </p>
                <h1
                  id="dashboard-heading"
                  className="mt-0.5 text-2xl font-extrabold tracking-tight text-[#092443]"
                >
                  {displayCenterName}
                </h1>
                <p className="mt-0.5 text-sm text-slate-600">
                  Welcome back, {user.name}. Here is your center&apos;s live operational overview.
                </p>
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-3">
              <div>
                <label
                  htmlFor="dashboard-period-select"
                  className="mr-2 text-xs font-bold tracking-wide text-slate-600 uppercase"
                >
                  Period
                </label>
                <select
                  id="dashboard-period-select"
                  aria-label="Reporting period"
                  value={period}
                  onChange={(e) => handlePeriodChange(e.target.value as DashboardPeriodKey)}
                  className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-800 transition focus:border-[#092443] focus:bg-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                >
                  {REPORTING_PERIODS.map((opt) => (
                    <option key={opt.key} value={opt.key}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          </div>

          {/* Quick Actions */}
          <div className="mt-5 flex flex-wrap gap-2.5 border-t border-slate-100 pt-4">
            {quickActions.map((action) => (
              <Link
                key={action.id}
                href={action.href}
                className={`inline-flex items-center rounded-xl px-4 py-2 text-sm font-bold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] focus-visible:ring-offset-2 ${
                  action.primary
                    ? "bg-[#092443] text-white hover:bg-[#0d335f]"
                    : "border border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50"
                }`}
              >
                {action.label}
              </Link>
            ))}
          </div>
        </section>

        {/* Error State */}
        {error && (
          <div
            role="alert"
            className="flex flex-col items-start justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-800 sm:flex-row sm:items-center"
          >
            <div>
              <p className="font-bold">Could not load dashboard metrics</p>
              <p className="mt-0.5 text-rose-700">{error}</p>
            </div>
            <button
              type="button"
              onClick={() => loadDashboard(period)}
              className="rounded-xl bg-rose-700 px-4 py-2 text-xs font-bold text-white transition hover:bg-rose-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-700"
            >
              Retry
            </button>
          </div>
        )}

        {/* Loading State */}
        {loading && (
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5" aria-busy="true">
            {Array.from({ length: 5 }).map((_, idx) => (
              <div
                key={idx}
                className="h-28 animate-pulse rounded-2xl border border-slate-200 bg-white p-5"
              >
                <div className="h-3 w-24 rounded bg-slate-200" />
                <div className="mt-4 h-7 w-14 rounded bg-slate-200" />
                <div className="mt-3 h-3 w-32 rounded bg-slate-100" />
              </div>
            ))}
          </div>
        )}

        {/* KPI Cards */}
        {!loading && !error && (
          <section aria-label="Key performance indicators">
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
              {kpiCards.map((card) => (
                <Link
                  key={card.id}
                  href={card.href}
                  className="group flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-5 shadow-xs transition hover:border-teal-500 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                >
                  <div className="flex items-start justify-between gap-2">
                    <p className="text-xs font-bold tracking-wide text-slate-600 uppercase">
                      {card.label}
                    </p>
                    <span
                      className={`shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold ${
                        card.scope === "period"
                          ? "bg-teal-50 text-teal-800"
                          : "bg-slate-100 text-slate-600"
                      }`}
                    >
                      {card.scopeLabel}
                    </span>
                  </div>
                  <p className="mt-2 text-3xl font-black tracking-tight text-[#092443]">
                    {card.value}
                  </p>
                  <p className="mt-1.5 text-xs font-medium text-slate-600 group-hover:text-teal-700">
                    {card.hint} →
                  </p>
                </Link>
              ))}
            </div>
          </section>
        )}

        {/* Empty Center Onboarding Banner */}
        {isEmpty && (
          <section className="rounded-2xl border border-dashed border-slate-300 bg-white p-6 text-center">
            <h2 className="text-base font-extrabold text-[#092443]">
              Your center workspace is ready
            </h2>
            <p className="mx-auto mt-1 max-w-xl text-sm text-slate-600">
              Start by creating your first course, reviewing incoming admissions leads, or inviting students to enroll.
            </p>
            <div className="mt-4 flex flex-wrap justify-center gap-3">
              <Link
                href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses`}
                className="rounded-xl bg-[#092443] px-4 py-2 text-sm font-bold text-white hover:bg-[#0d335f]"
              >
                Create your first course
              </Link>
              <Link
                href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions`}
                className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50"
              >
                Open admissions inbox
              </Link>
            </div>
          </section>
        )}

        {/* Needs Attention & Recent Activity */}
        {!loading && !error && (
          <div className="grid gap-6 lg:grid-cols-12">
            {/* Needs Attention */}
            <section
              aria-labelledby="needs-attention-heading"
              className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs lg:col-span-5"
            >
              <h2
                id="needs-attention-heading"
                className="text-base font-extrabold text-[#092443]"
              >
                Needs Attention
              </h2>
              <p className="mt-0.5 text-xs text-slate-600">
                Operational items that may need follow-up today.
              </p>

              <ul className="mt-4 space-y-3">
                {attentionItems.map((item) => (
                  <li
                    key={item.id}
                    className="flex items-center justify-between gap-3 rounded-xl border border-slate-100 bg-slate-50 px-4 py-3"
                  >
                    <div className="min-w-0">
                      <p className="text-sm font-semibold text-slate-800">
                        {item.label}
                      </p>
                      <p className="text-xs font-bold text-slate-600">
                        {item.count} {item.count === 1 ? "item" : "items"}
                      </p>
                    </div>
                    <Link
                      href={item.href}
                      className="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-[#092443] transition hover:border-[#092443] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                    >
                      {item.actionLabel}
                    </Link>
                  </li>
                ))}
              </ul>
            </section>

            {/* Recent Activity */}
            <section
              aria-labelledby="recent-activity-heading"
              className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs lg:col-span-7"
            >
              <h2
                id="recent-activity-heading"
                className="text-base font-extrabold text-[#092443]"
              >
                Recent Activity
              </h2>
              <p className="mt-0.5 text-xs text-slate-600">
                Latest admissions, enrollments, and certificates in this center.
              </p>

              {!dashboard?.recent_activity || dashboard.recent_activity.length === 0 ? (
                <p className="mt-6 rounded-xl border border-dashed border-slate-200 p-6 text-center text-sm text-slate-500">
                  No recent activity recorded yet.
                </p>
              ) : (
                <ul className="mt-4 divide-y divide-slate-100">
                  {dashboard.recent_activity.map((event) => (
                    <li
                      key={event.id}
                      className="flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0"
                    >
                      <div className="min-w-0">
                        {event.href ? (
                          <Link
                            href={event.href}
                            className="text-sm font-bold text-[#092443] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                          >
                            {event.title}
                          </Link>
                        ) : (
                          <p className="text-sm font-bold text-[#092443]">
                            {event.title}
                          </p>
                        )}
                        <p className="mt-0.5 text-xs text-slate-600">
                          {event.subtitle}
                        </p>
                      </div>
                      <span className="shrink-0 text-xs font-medium text-slate-500">
                        {formatActivityDate(event.timestamp)}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        )}

        {/* Learning Overview Table */}
        {!loading && !error && (
          <section
            aria-labelledby="learning-overview-heading"
            className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs"
          >
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <h2
                  id="learning-overview-heading"
                  className="text-base font-extrabold text-[#092443]"
                >
                  Learning Overview
                </h2>
                <p className="mt-0.5 text-xs text-slate-600">
                  Published courses, active enrollments, lesson completion, and valid certificates.
                </p>
              </div>
              <Link
                href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses`}
                className="text-xs font-bold text-teal-700 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
              >
                Manage all courses →
              </Link>
            </div>
            {dashboard?.learning_overview_meta?.has_more && (
              <p className="mt-1 text-xs text-slate-500">
                Showing the top {dashboard?.learning_overview_meta?.shown_courses} of {dashboard?.learning_overview_meta?.total_courses} published courses. Open the full catalog to view the rest.
              </p>
            )}

            {!dashboard?.learning_overview || dashboard.learning_overview.length === 0 ? (
              <p className="mt-5 rounded-xl border border-dashed border-slate-200 p-6 text-center text-sm text-slate-500">
                No published courses yet. Publish a course to track enrollments and completion here.
              </p>
            ) : (
              <div className="mt-4 overflow-x-auto">
                <table className="w-full min-w-[800px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-200 text-xs font-bold tracking-wide text-slate-600 uppercase">
                      <th scope="col" className="py-3 pr-4">Course</th>
                      <th scope="col" className="px-4 py-3">Active Enrollments</th>
                      <th scope="col" className="px-4 py-3">Completed Lessons</th>
                      <th scope="col" className="px-4 py-3">Published Lessons</th>
                      <th scope="col" className="px-4 py-3">Total Required Steps</th>
                      <th scope="col" className="px-4 py-3">Required-Step Completion</th>
                      <th scope="col" className="py-3 pl-4">Valid Certificates</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {dashboard.learning_overview.map((row) => (
                      <tr key={row.id} className="hover:bg-slate-50/70">
                        <td className="py-3 pr-4 font-bold text-[#092443]">
                          <Link
                            href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(row.slug)}`}
                            className="hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                          >
                            {row.title}
                          </Link>
                        </td>
                        <td className="px-4 py-3 font-semibold text-slate-700">
                          <Link
                            href={`/admin/centers/${encodeURIComponent(centerSlug)}/students?course_id=${row.id}`}
                            className="hover:text-teal-700 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                          >
                            {row.active_enrollments_count}
                          </Link>
                        </td>
                        <td className="px-4 py-3 text-slate-600">
                          {row.completed_lessons_count} / {row.possible_lessons_count}
                        </td>
                        <td className="px-4 py-3 text-slate-600">{row.total_lessons_count}</td>
                        <td className="px-4 py-3 text-slate-600">{row.total_required_steps}</td>
                        <td className="px-4 py-3 font-semibold text-teal-700" title={`${row.completed_required_steps} / ${row.possible_required_steps} required steps completed`}>
                          {row.required_step_completion_rate}%
                        </td>
                        <td className="py-3 pl-4 font-semibold text-slate-700">
                          <Link
                            href={`/admin/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(row.slug)}?section=certificates`}
                            className="hover:text-teal-700 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
                          >
                            {row.valid_certificates_count}
                          </Link>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        )}
      </div>
    </DashboardLayout>
  );
}
