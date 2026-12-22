"use client";

import { useEffect, useState } from "react";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import TrainingCourseManager from "@/components/admin/training-course-manager";
import { apiGetMe, type AuthUser } from "@/lib/auth";

export default function TrainingCourseAssignmentsPage({ courseSlug }: { courseSlug: string }) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [centerSlug, setCenterSlug] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;
    void apiGetMe().then((current) => {
      if (!active) return;
      setUser(current);
      const selected = new URLSearchParams(window.location.search).get("center");
      const authorizedCenter = selected && current?.centers.some((center) => center.slug === selected && center.roles.some((role) => role.key === "center_admin"));
      const adminCenter = current?.centers.find((center) => center.roles.some((role) => role.key === "center_admin"));
      setCenterSlug(current?.is_platform_admin && selected ? selected : authorizedCenter ? selected! : adminCenter?.slug ?? current?.centers[0]?.slug ?? "");
    }).finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  const authorized = Boolean(user?.is_platform_admin || user?.centers.some((center) => center.roles.some((role) => role.key === "center_admin")));
  if (loading) return <div className="flex min-h-screen items-center justify-center text-sm text-slate-500">Loading…</div>;
  if (!user || !authorized || !centerSlug) return <div className="p-8 text-center text-sm text-slate-600">Center Admin or Platform Admin permissions are required.</div>;
  return <DashboardLayout user={user} activeCenterSlug={centerSlug} onCenterChange={setCenterSlug}><div className="mx-auto max-w-6xl space-y-5"><TrainingCourseManager centerSlug={centerSlug} courseSlug={courseSlug} /></div></DashboardLayout>;
}
