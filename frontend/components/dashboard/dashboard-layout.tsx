"use client";

import Link from "next/link";
import Image from "next/image";
import { usePathname, useRouter } from "next/navigation";
import { useState, type ReactNode } from "react";

import { apiLogout, type AuthUser } from "@/lib/auth";
import { resolveDashboardNavModel } from "./dashboard-navigation.mjs";

interface DashboardLayoutProps {
  user: AuthUser;
  activeCenterSlug?: string;
  onCenterChange?: (slug: string) => void;
  showCenterSwitcher?: boolean;
  children: ReactNode;
}
export default function DashboardLayout({
  user,
  activeCenterSlug,
  onCenterChange,
  showCenterSwitcher = true,
  children,
}: DashboardLayoutProps) {
  const router = useRouter();
  const pathname = usePathname();
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  const singleCenterMode = process.env.NEXT_PUBLIC_SINGLE_CENTER_MODE !== "false";
  const navModel = resolveDashboardNavModel(user, activeCenterSlug, { singleCenterMode });
  const activeCenter = navModel.activeCenter;
  const brandTitle = activeCenter?.name || "Language Center";
  const brandSubtitle =
    user.is_platform_admin && !navModel.singleCenterMode ? "Platform Admin" : "Center Portal";

  async function handleLogout() {
    setIsLoggingOut(true);
    try {
      await apiLogout();
      router.push("/login");
      router.refresh();
    } catch {
      router.push("/login");
    } finally {
      setIsLoggingOut(false);
    }
  }

  const navItems = [
    ...(navModel.showMyLearning
      ? [{ group: "Learning", label: "My Learning", href: "/my-learning", icon: <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5Z"/><path d="M8 8h8M8 12h6"/></svg>, active: pathname?.startsWith("/my-learning") ?? false }]
      : []),
    ...(navModel.showTeachingCourses && navModel.teachingCoursesHref
      ? [{ group: "Learning", label: "Teaching Courses", href: navModel.teachingCoursesHref, icon: <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5Z"/><path d="M8 8h8M8 12h6"/></svg>, active: pathname?.startsWith(navModel.teachingCoursesHref) ?? false }]
      : []),
    ...(navModel.showCenterAdminTools
      ? [
          ...(navModel.showDashboard && navModel.dashboardHref
            ? [{
                group: "Operations",
                label: "Dashboard",
                href: navModel.dashboardHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <rect x="3" y="3" width="7" height="9" rx="1" />
                    <rect x="14" y="3" width="7" height="5" rx="1" />
                    <rect x="14" y="12" width="7" height="9" rx="1" />
                    <rect x="3" y="16" width="7" height="5" rx="1" />
                  </svg>
                ),
                active: pathname === navModel.dashboardHref,
              }]
            : []),
          ...(navModel.showAdmissions && navModel.admissionsHref
            ? [{
                group: "Operations",
                label: "Admissions",
                href: navModel.admissionsHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.admissionsHref) ?? false,
              }]
            : []),
          ...(navModel.showStudents && navModel.studentsHref
            ? [{
                group: "Operations",
                label: "Students",
                href: navModel.studentsHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
                    <path d="M6 12v5c3 3 9 3 12 0v-5" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.studentsHref) ?? false,
              }]
            : []),
          ...(navModel.showTeachers && navModel.teachersHref
            ? [{
                group: "Operations",
                label: "Teachers",
                href: navModel.teachersHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                    <circle cx="9" cy="7" r="4" />
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
                    <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.teachersHref) ?? false,
              }]
            : []),
          ...(navModel.showManageCourses && navModel.manageCoursesHref
            ? [{
                group: "Academics",
                label: "Courses",
                href: navModel.manageCoursesHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5Z" />
                    <path d="M8 8h8M8 12h6M8 16h4" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.manageCoursesHref) ?? false,
              }]
            : []),
          ...(navModel.showEnrollments && navModel.enrollmentsHref
            ? [{
                group: "Academics",
                label: "Enrollments",
                href: navModel.enrollmentsHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M9 11l3 3L22 4" />
                    <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.enrollmentsHref) ?? false,
              }]
            : []),
          ...(navModel.showCenterAdminTools && navModel.activeCenter
            ? [{
                group: "Academics",
                label: "Placement tests",
                href: `/admin/centers/${encodeURIComponent(navModel.activeCenter.slug)}/placement-tests`,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M4 4h16v16H4zM8 8h8M8 12h5M8 16h3" />
                  </svg>
                ),
                active: pathname?.includes("/placement-tests") ?? false,
              }]
            : []),
          ...(navModel.showAssistant && navModel.assistantHref
            ? [{
                group: "Operations",
                label: "Public Assistant",
                href: navModel.assistantHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.assistantHref) ?? false,
              }]
            : []),
          ...(navModel.showPayments
            ? [{
                group: "Operations",
                label: "Payments",
                href: "/admin/payments",
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <rect x="2" y="5" width="20" height="14" rx="2" />
                    <path d="M2 10h20M7 15h3" />
                  </svg>
                ),
                active: pathname?.startsWith("/admin/payments") ?? false,
              }]
            : []),
          ...(navModel.showCertificates && navModel.certificatesHref
            ? [{
                group: "Academics",
                label: "Certificates",
                href: navModel.certificatesHref,
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <circle cx="12" cy="8" r="6" />
                    <path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11" />
                  </svg>
                ),
                active: pathname?.startsWith(navModel.certificatesHref) ?? false,
              }]
            : []),
          {
            group: "Academics",
            label: "Weekly Timetable",
            href: navModel.timetableHref,
            icon: <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18M8 14h3M8 18h3"/></svg>,
            active: pathname?.startsWith("/admin/timetable") ?? false,
          },
          {
            group: "Academics",
            label: "Training Assignments",
            href: navModel.trainingAssignmentsHref,
            icon: (
              <svg
                className="h-5 w-5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
              >
                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5Z" />
                <path d="M8 8h8M8 12h4" />
                <circle cx="17" cy="16" r="3" />
                <path d="M17 14.5v3M15.5 16h3" />
              </svg>
            ),
            active: pathname?.startsWith("/admin/training-assignments") ?? false,
          },
          {
            group: "Access",
            label: "Users & Roles",
            href: "/admin/users",
            icon: (
              <svg
                className="h-5 w-5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
              >
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                <circle cx="9" cy="7" r="4" />
                <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
                <path d="M16 3.13a4 4 0 0 1 0 7.75" />
              </svg>
            ),
            active: pathname?.startsWith("/admin/users") ?? false,
          },
        ]
      : navModel.showPlatformAdminNav
        ? []
        : [
            {
              group: "Catalog",
              label: "Courses",
              href: "/courses",
              icon: (
                <svg
                  className="h-5 w-5"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  strokeWidth="2"
                >
                  <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1-2.5-2.5Z" />
                  <path d="M6 6h10" />
                  <path d="M6 10h10" />
                </svg>
              ),
              active: pathname === "/courses",
            },
          ]),
    ...(navModel.showPlatformAdminNav
      ? [
          ...(!navModel.showCenterAdminTools && navModel.showPayments
            ? [{
                group: "Operations",
                label: "Payments",
                href: "/admin/payments",
                icon: (
                  <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <rect x="2" y="5" width="20" height="14" rx="2" />
                    <path d="M2 10h20M7 15h3" />
                  </svg>
                ),
                active: pathname?.startsWith("/admin/payments") ?? false,
              }]
            : []),
          {
            group: "Platform",
            label: navModel.platformAdminLabel,
            href: navModel.platformAdminHref,
            icon: (
              <svg
                className="h-5 w-5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
              >
                <rect x="3" y="3" width="18" height="18" rx="2" />
                <path d="M9 21V9h6v12" />
                <path d="M7 7h2M15 7h2M7 12h2M15 12h2" />
              </svg>
            ),
            active: pathname?.startsWith(navModel.platformAdminHref) ?? false,
          },
          ...(!navModel.showCenterAdminTools
            ? [
                {
                  group: "Academics",
                  label: "Weekly Timetable",
                  href: navModel.timetableHref,
                  icon: (
                    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <rect x="3" y="4" width="18" height="17" rx="2" />
                      <path d="M16 2v4M8 2v4M3 10h18M8 14h3M8 18h3" />
                    </svg>
                  ),
                  active: pathname?.startsWith("/admin/timetable") ?? false,
                },
                {
                  group: "Academics",
                  label: "Training Assignments",
                  href: "/admin/training-assignments",
                  icon: (
                    <svg
                      className="h-5 w-5"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      strokeWidth="2"
                    >
                      <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5Z" />
                      <path d="M8 8h8M8 12h4" />
                      <circle cx="17" cy="16" r="3" />
                      <path d="M17 14.5v3M15.5 16h3" />
                    </svg>
                  ),
                  active: pathname?.startsWith("/admin/training-assignments") ?? false,
                },
                {
                  group: "Access",
                  label: "Users & Roles",
                  href: "/admin/users",
                  icon: (
                    <svg
                      className="h-5 w-5"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      strokeWidth="2"
                    >
                      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                      <circle cx="9" cy="7" r="4" />
                      <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
                      <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                    </svg>
                  ),
                  active: pathname?.startsWith("/admin/users") ?? false,
                },
              ]
            : []),
        ]
      : []),
  ];

  const showGroupHeaders = new Set(navItems.map((item) => item.group)).size > 1;

  return (
    <div className="flex min-h-screen bg-slate-50 text-slate-800">
      {/* SIDEBAR (Desktop) */}
      <aside className="hidden w-64 shrink-0 flex-col border-r border-slate-200 bg-white lg:flex">
        {/* Brand */}
        <div className="flex h-16 items-center gap-3 border-b border-slate-100 px-6">
          {activeCenter?.logo_url ? (
            <Image
              src={activeCenter.logo_url}
              alt={`${brandTitle} logo`}
              width={40}
              height={40}
              unoptimized
              className="h-10 w-10 shrink-0 rounded-xl border border-slate-200 bg-white object-cover"
            />
          ) : (
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#092443] text-[#f6a23b]">
              <svg
                className="h-6 w-6"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
              >
                <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
                <path d="M6 12v5c3 3 9 3 12 0v-5" />
              </svg>
            </div>
          )}
          <div className="min-w-0">
            <span className="block truncate text-sm font-extrabold tracking-tight text-[#092443]">
              {brandTitle}
            </span>
            <span className="block text-xs font-semibold text-slate-600">
              {brandSubtitle}
            </span>
          </div>
        </div>

        {/* Center Switcher */}
        {showCenterSwitcher && navModel.showCenterSwitcher && user.centers.length > 0 && (
          <div className="border-b border-slate-100 p-4">
            <label className="mb-1 block text-xs font-bold tracking-wider text-slate-600 uppercase">
              Current Center
            </label>
            <select
              value={activeCenter?.slug || ""}
              onChange={(e) => onCenterChange?.(e.target.value)}
              className="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-700 outline-none transition focus:border-teal-500 focus:bg-white"
            >
              {user.centers.map((c) => (
                <option key={c.id} value={c.slug}>
                  {c.name}
                </option>
              ))}
            </select>
          </div>
        )}

        {/* Navigation */}
        <nav aria-label="Dashboard navigation" className="flex-1 space-y-1 p-4">
          {navItems.map((item, idx) => {
            const showHeader = showGroupHeaders && (idx === 0 || navItems[idx - 1]?.group !== item.group);
            return (
              <div key={`${item.group}:${item.href}`}>
                {showHeader && (
                  <p className={`px-4 text-[10px] font-extrabold tracking-wider text-slate-400 uppercase ${idx === 0 ? "pb-1.5" : "pt-4 pb-1.5"}`}>
                    {item.group}
                  </p>
                )}
                <Link
                  href={item.href}
                  className={`flex items-center gap-3 rounded-xl px-4 py-2.5 text-sm font-bold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443] ${
                    item.active || pathname === item.href || pathname.startsWith(`${item.href}/`)
                      ? "bg-[#092443] text-white shadow-xs"
                      : "text-slate-600 hover:bg-slate-100 hover:text-slate-900"
                  }`}
                >
                  {item.icon}
                  {item.label}
                </Link>
              </div>
            );
          })}
        </nav>

        {/* User Card & Logout */}
        <div className="border-t border-slate-100 p-4">
          <div className="mb-3 flex items-center gap-3 rounded-xl bg-slate-50 p-3">
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-teal-600 text-sm font-black text-white">
              {user.name.charAt(0).toUpperCase()}
            </div>
            <div className="min-w-0 flex-1">
              <div className="truncate text-xs font-bold text-slate-900">
                {user.name}
              </div>
              <div className="truncate text-[11px] text-slate-600">
                {user.email}
              </div>
              <div className="mt-1 flex gap-1">
                {user.is_platform_admin && (
                  <span className="inline-block rounded-md bg-purple-100 px-1.5 py-0.5 text-[10px] font-black tracking-wider text-purple-800 uppercase">
                    Super Admin
                  </span>
                )}
                {!user.is_platform_admin && activeCenter && activeCenter.roles[0]?.name && (
                  <span className="inline-block rounded-md bg-blue-100 px-1.5 py-0.5 text-[10px] font-black tracking-wider text-blue-800 uppercase">
                    {activeCenter.roles[0].name}
                  </span>
                )}
              </div>
            </div>
          </div>

          <button
            type="button"
            onClick={handleLogout}
            disabled={isLoggingOut}
            className="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 py-2.5 text-xs font-bold text-slate-600 transition hover:border-red-200 hover:bg-red-50 hover:text-red-700"
          >
            <svg
              className="h-4 w-4"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
            >
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
            {isLoggingOut ? "Signing out..." : "Sign Out"}
          </button>
        </div>
      </aside>

      {/* MAIN CONTENT AREA */}
      <div className="flex min-w-0 flex-1 flex-col">
        {/* Mobile Header */}
        <header className="flex h-16 items-center justify-between border-b border-slate-200 bg-white px-5 lg:hidden">
          <div className="flex min-w-0 items-center gap-2">
            {activeCenter?.logo_url ? (
              <Image
                src={activeCenter.logo_url}
                alt={`${brandTitle} logo`}
                width={36}
                height={36}
                unoptimized
                className="h-9 w-9 shrink-0 rounded-lg border border-slate-200 bg-white object-cover"
              />
            ) : (
              <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#092443] text-[#f6a23b]">
                <svg
                  className="h-5 w-5"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  strokeWidth="2"
                >
                  <path d="M22 10v6M2 10l10-5 10 5-10 5z" />
                </svg>
              </div>
            )}
            <span className="truncate text-sm font-black text-[#092443]">{brandTitle}</span>
          </div>

          <button
            type="button"
            aria-label="Toggle navigation menu"
            aria-expanded={mobileMenuOpen}
            onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
            className="rounded-lg border border-slate-200 p-2 text-slate-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#092443]"
          >
            <svg
              className="h-5 w-5"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
            >
              <line x1="3" y1="12" x2="21" y2="12" />
              <line x1="3" y1="6" x2="21" y2="6" />
              <line x1="3" y1="18" x2="21" y2="18" />
            </svg>
          </button>
        </header>

        {mobileMenuOpen && (
          <div className="border-b border-slate-200 bg-white p-4 lg:hidden">
            <nav aria-label="Mobile dashboard navigation" className="space-y-1">
              {navItems.map((item) => (
                <Link
                  key={`${item.group}:${item.href}`}
                  href={item.href}
                  className={`block rounded-lg px-3 py-2 text-sm font-bold ${
                    item.active || pathname === item.href || pathname.startsWith(`${item.href}/`)
                      ? "bg-[#092443] text-white"
                      : "text-slate-700 hover:bg-slate-100"
                  }`}
                  onClick={() => setMobileMenuOpen(false)}
                >
                  {item.label}
                </Link>
              ))}

              <button
                type="button"
                onClick={handleLogout}
                className="block w-full text-left rounded-lg px-3 py-2 text-sm font-bold text-red-600 hover:bg-red-50"
              >
                Sign Out
              </button>
            </nav>
          </div>
        )}

        {/* Content body */}
        <main className="min-w-0 w-full max-w-full flex-1 p-5 sm:p-8 lg:p-10">{children}</main>
      </div>
    </div>
  );
}
