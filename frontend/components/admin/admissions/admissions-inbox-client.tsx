"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole } from "@/components/dashboard/dashboard-navigation.mjs";
import {
  apiGetCenterAdminLeads,
  type CenterAdminLeadListResponse,
  type CenterAdminLeadSummary,
} from "@/lib/admin-leads";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import {
  LEAD_SOURCE_LABELS,
  LEAD_STATUS_META,
  getLeadSourceLabel,
  isFollowUpDue,
} from "./admissions-helpers.mjs";
import LeadStatusBadge from "./lead-status-badge";

const PAGE_SIZE = 15;

function formatDateTime(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
}

export default function AdmissionsInboxClient({ centerSlug }: { centerSlug: string }) {
  const router = useRouter();
  const searchParams = useSearchParams();
  const initialStatusParam = searchParams.get("status") ?? "";
  const initialStatus = initialStatusParam in LEAD_STATUS_META ? initialStatusParam : "";
  const initialFollowUpDue =
    searchParams.get("follow_up_due") === "1" || searchParams.get("follow_up_due") === "true";
  const initialNeedsFollowUp = searchParams.get("needs_follow_up") === "1" || searchParams.get("needs_follow_up") === "true";

  const [user, setUser] = useState<AuthUser | null>(null);
  const [authResolved, setAuthResolved] = useState(false);
  const [data, setData] = useState<CenterAdminLeadListResponse | null>(null);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState(initialStatus);
  const [source, setSource] = useState("");
  const [courseId, setCourseId] = useState("");
  const [assignedToUserId, setAssignedToUserId] = useState("");
  const [followUpDue, setFollowUpDue] = useState(initialFollowUpDue);
  const [needsFollowUp, setNeedsFollowUp] =
  useState(initialNeedsFollowUp);
    const [page, setPage] = useState(1);
  const [retryKey, setRetryKey] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState("");
  const requestSequence = useRef(0);

  useEffect(() => {
    let active = true;
    void apiGetMe()
      .then((currentUser) => {
        if (active) setUser(currentUser);
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : "Authentication required.");
      })
      .finally(() => {
        if (active) setAuthResolved(true);
      });
    return () => {
      active = false;
    };
  }, []);

  const canManage = Boolean(
    user && hasCenterRole(user.centers.find((center) => center.slug === centerSlug), "center_admin")
  );

  const loadLeads = useCallback(async () => {
    const requestId = ++requestSequence.current;
    setIsLoading(true);
    try {
      const response = await apiGetCenterAdminLeads(centerSlug, {
        search,
        status,
        source,
        courseId,
        assignedToUserId,
        followUpDue,
        needsFollowUp,
        page,
        perPage: PAGE_SIZE,
      });
      if (requestId === requestSequence.current) {
        setData(response);
        setError("");
      }
    } catch (reason: unknown) {
      if (requestId === requestSequence.current) {
        setError(reason instanceof Error ? reason.message : "Failed to load admissions leads.");
        setData(null);
      }
    } finally {
      if (requestId === requestSequence.current) setIsLoading(false);
    }
  }, [assignedToUserId, centerSlug, courseId, followUpDue, needsFollowUp, page, search, source, status]);

  useEffect(() => {
    if (!authResolved || !user || !canManage) {
      return;
    }
    const timer = window.setTimeout(() => {
      void loadLeads();
    }, 0);
    return () => {
      window.clearTimeout(timer);
      requestSequence.current += 1;
    };
  }, [authResolved, canManage, loadLeads, retryKey, user]);

  function resetFilters() {
    setSearchInput("");
    setSearch("");
    setStatus("");
    setSource("");
    setCourseId("");
    setAssignedToUserId("");
    setFollowUpDue(false);
    setNeedsFollowUp(false);
    setPage(1);
  
    router.replace(
      `/admin/centers/${encodeURIComponent(centerSlug)}/admissions`
    );
  }

  if (!authResolved) {
    return (
      <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
        Loading admissions workspace…
      </div>
    );
  }

  if (!user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-slate-50 p-6">
        <div className="max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-lg font-black text-[#102b4c]">Sign in required</h1>
          <p className="mt-2 text-sm text-slate-600">{error || "Please sign in as a center administrator."}</p>
          <Link href="/login" className="mt-5 inline-flex rounded-xl bg-[#092443] px-5 py-2.5 text-sm font-bold text-white">
            Go to login
          </Link>
        </div>
      </main>
    );
  }

  const leads = data?.leads.data ?? [];
  const totalPages = data?.leads.last_page ?? 1;
  const hasFilters = Boolean(search || status || source || courseId || assignedToUserId || followUpDue || needsFollowUp);

  return (
    <DashboardLayout
      user={user}
      activeCenterSlug={centerSlug}
      onCenterChange={(slug) => router.push(`/admin/centers/${encodeURIComponent(slug)}/admissions`)}
    >
      {!canManage ? (
        <section className="rounded-2xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">Admissions access restricted</h1>
          <p className="mt-2 text-sm text-slate-600">
            Only active center administrators for this center can manage admissions leads.
          </p>
        </section>
      ) : (
        <div className="space-y-6">
          <header className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <p className="text-xs font-extrabold uppercase tracking-widest text-[#0e8988]">
                {data?.center.name ?? centerSlug}
              </p>
              <h1 className="mt-1 text-2xl font-black text-[#102b4c]">Admissions Inbox</h1>
              <p className="mt-1 text-sm text-slate-600">
                Review inquiries, assign staff, schedule follow-ups, and track lead progress.
              </p>
            </div>

            {data && (
              <div className="flex flex-wrap gap-3">
                <div className="rounded-2xl border border-slate-200 bg-white px-4 py-2.5">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-slate-500">Total leads</p>
                  <p className="text-lg font-black text-[#102b4c]">{data.counts.total}</p>
                </div>
                <button
                  type="button"
                  onClick={() => {
                    setFollowUpDue((prev) => !prev);
                    setPage(1);
                  }}
                  className={`rounded-2xl border px-4 py-2.5 text-left transition ${
                    followUpDue
                      ? "border-amber-300 bg-amber-50 text-amber-900"
                      : "border-slate-200 bg-white text-slate-700 hover:border-amber-200"
                  }`}
                >
                  <p className="text-[10px] font-bold uppercase tracking-wider">Follow-ups due</p>
                  <p className="text-lg font-black">{data.counts.follow_up_due}</p>
                </button>
              </div>
            )}
          </header>

          {/* Filters */}
          <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
            <form
              onSubmit={(event) => {
                event.preventDefault();
                setSearch(searchInput.trim());
                setPage(1);
              }}
              className="grid gap-3 md:grid-cols-2 lg:grid-cols-6"
            >
              <div className="lg:col-span-2">
                <label htmlFor="admissions-search" className="block text-[11px] font-bold text-slate-500">
                  Search name, email, or phone
                </label>
                <div className="mt-1 flex gap-2">
                  <input
                    id="admissions-search"
                    type="search"
                    value={searchInput}
                    onChange={(event) => setSearchInput(event.target.value)}
                    placeholder="Search leads…"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-[#0e8988] focus:outline-none"
                  />
                  <button
                    type="submit"
                    className="shrink-0 rounded-xl bg-[#092443] px-4 py-2 text-xs font-bold text-white hover:bg-[#123b64]"
                  >
                    Search
                  </button>
                </div>
              </div>

              <div>
                <label htmlFor="admissions-status" className="block text-[11px] font-bold text-slate-500">
                  Status
                </label>
                <select
                  id="admissions-status"
                  value={status}
                  onChange={(event) => {
                    setStatus(event.target.value);
                    setPage(1);
                  }}
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                >
                  <option value="">All statuses</option>
                  {Object.entries(LEAD_STATUS_META).map(([value, meta]) => (
                    <option key={value} value={value}>
                      {meta.label}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label htmlFor="admissions-course" className="block text-[11px] font-bold text-slate-500">
                  Course
                </label>
                <select
                  id="admissions-course"
                  value={courseId}
                  onChange={(event) => {
                    setCourseId(event.target.value);
                    setPage(1);
                  }}
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                >
                  <option value="">All courses</option>
                  {(data?.filter_options.courses ?? []).map((course) => (
                    <option key={course.id} value={String(course.id)}>
                      {course.title}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label htmlFor="admissions-source" className="block text-[11px] font-bold text-slate-500">
                  Source
                </label>
                <select
                  id="admissions-source"
                  value={source}
                  onChange={(event) => {
                    setSource(event.target.value);
                    setPage(1);
                  }}
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                >
                  <option value="">All sources</option>
                  {Object.entries(LEAD_SOURCE_LABELS).map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label htmlFor="admissions-assignee" className="block text-[11px] font-bold text-slate-500">
                  Assigned staff
                </label>
                <select
                  id="admissions-assignee"
                  value={assignedToUserId}
                  onChange={(event) => {
                    setAssignedToUserId(event.target.value);
                    setPage(1);
                  }}
                  className="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm"
                >
                  <option value="">All staff</option>
                  {(data?.filter_options.staff ?? []).map((member) => (
                    <option key={member.id} value={String(member.id)}>
                      {member.name}
                    </option>
                  ))}
                </select>
              </div>
            </form>

            <div className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
              <label className="inline-flex cursor-pointer items-center gap-2 text-xs font-semibold text-slate-700">
                <input
                  type="checkbox"
                  checked={followUpDue}
                  onChange={(event) => {
                    setFollowUpDue(event.target.checked);
                    setPage(1);
                  }}
                  className="rounded border-slate-300 text-[#0e8988]"
                />
                Show only follow-ups due
              </label>

              {hasFilters && (
                <button
                  type="button"
                  onClick={resetFilters}
                  className="text-xs font-bold text-[#0e8988] hover:underline"
                >
                  Clear filters
                </button>
              )}
            </div>
          </section>

          {/* Error state */}
          {error && (
            <section role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
              <span>{error}</span>
              <button
                type="button"
                onClick={() => setRetryKey((prev) => prev + 1)}
                className="rounded-xl bg-rose-800 px-4 py-2 text-xs font-bold text-white"
              >
                Retry
              </button>
            </section>
          )}

          {/* Loading state */}
          {isLoading ? (
            <div className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">
              Loading admissions leads…
            </div>
          ) : leads.length === 0 ? (
            <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
              <h2 className="text-base font-black text-[#102b4c]">No leads found</h2>
              <p className="mt-1 text-sm text-slate-500">
                {hasFilters
                  ? "No leads match the selected filters."
                  : "New inquiries submitted from course pages will appear here."}
              </p>
              {hasFilters && (
                <button
                  type="button"
                  onClick={resetFilters}
                  className="mt-4 rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700"
                >
                  Reset filters
                </button>
              )}
            </div>
          ) : (
            <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
              <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-200 text-left text-sm">
                  <thead className="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                    <tr>
                      <th className="px-4 py-3">Lead</th>
                      <th className="px-4 py-3">Requested course</th>
                      <th className="px-4 py-3">Status</th>
                      <th className="px-4 py-3">Source</th>
                      <th className="px-4 py-3">Assigned to</th>
                      <th className="px-4 py-3">Follow-up</th>
                      <th className="px-4 py-3 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {leads.map((lead: CenterAdminLeadSummary) => {
                      const due = isFollowUpDue(lead.next_follow_up_at, lead.status);
                      return (
                        <tr key={lead.id} className="hover:bg-slate-50/70">
                          <td className="px-4 py-3.5">
                            <Link
                              href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions/${lead.id}`}
                              className="font-bold text-[#102b4c] hover:text-[#0e8988] hover:underline"
                            >
                              {lead.name}
                            </Link>
                            <p className="mt-0.5 text-xs text-slate-500">
                              {[lead.phone, lead.email].filter(Boolean).join(" · ") || "No contact info"}
                            </p>
                          </td>
                          <td className="px-4 py-3.5">
                            {lead.course ? (
                              <div>
                                <p className="font-semibold text-slate-800">{lead.course.title}</p>
                                <p className="text-[11px] capitalize text-slate-500">{lead.course.status}</p>
                              </div>
                            ) : (
                              <span className="text-xs text-slate-400">General inquiry</span>
                            )}
                          </td>
                          <td className="px-4 py-3.5">
                            <LeadStatusBadge status={lead.status} />
                          </td>
                          <td className="px-4 py-3.5 text-xs text-slate-600">
                            {getLeadSourceLabel(lead.source)}
                          </td>
                          <td className="px-4 py-3.5 text-xs text-slate-700">
                            {lead.assigned_to ? lead.assigned_to.name : <span className="text-slate-400">Unassigned</span>}
                          </td>
                          <td className="px-4 py-3.5 text-xs">
                            {lead.next_follow_up_at ? (
                              <span className={due ? "font-bold text-amber-700" : "text-slate-600"}>
                                {formatDateTime(lead.next_follow_up_at)}
                                {due ? " (Due)" : ""}
                              </span>
                            ) : (
                              <span className="text-slate-400">—</span>
                            )}
                          </td>
                          <td className="px-4 py-3.5 text-right">
                            <Link
                              href={`/admin/centers/${encodeURIComponent(centerSlug)}/admissions/${lead.id}`}
                              className="inline-flex rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-[#0e8988] hover:border-[#0e8988]"
                            >
                              Open
                            </Link>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {totalPages > 1 && (
                <div className="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-xs text-slate-600">
                  <span>
                    Page {data?.leads.current_page ?? page} of {totalPages} ({data?.leads.total ?? leads.length} leads)
                  </span>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      disabled={page <= 1}
                      onClick={() => setPage((prev) => Math.max(1, prev - 1))}
                      className="rounded-lg border border-slate-200 px-3 py-1.5 font-bold disabled:opacity-40"
                    >
                      Previous
                    </button>
                    <button
                      type="button"
                      disabled={page >= totalPages}
                      onClick={() => setPage((prev) => Math.min(totalPages, prev + 1))}
                      className="rounded-lg border border-slate-200 px-3 py-1.5 font-bold disabled:opacity-40"
                    >
                      Next
                    </button>
                  </div>
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </DashboardLayout>
  );
}
