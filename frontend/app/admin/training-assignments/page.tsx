"use client";

import { useEffect, useState } from "react";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { hasCenterRole, resolveActiveCenter, resolveInitialAdminCenterSlug } from "@/components/dashboard/dashboard-navigation.mjs";
import TrainingAssignmentForm from "@/components/admin/training-assignment-form";
import { apiGetMe, type AuthUser } from "@/lib/auth";

export default function TrainingAssignmentsPage() {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [centerSlug, setCenterSlug] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      void apiGetMe().then((currentUser) => {
        if (!active) return;
        setUser(currentUser);
        const requestedCenterSlug = new URLSearchParams(window.location.search).get("center");
        const requestedCenter = currentUser.centers.find((center) => center.slug === requestedCenterSlug);
        setCenterSlug(
          requestedCenter && hasCenterRole(requestedCenter, "center_admin")
            ? requestedCenter.slug
            : resolveInitialAdminCenterSlug(currentUser)
        );
      }).finally(() => { if (active) setLoading(false); });
    }, 0);
    return () => { active = false; window.clearTimeout(timer); };
  }, []);

  const authorized = Boolean(
    user?.centers.some((center) => hasCenterRole(center, "center_admin"))
  );

  if (loading) return <div className="flex min-h-screen items-center justify-center text-sm font-semibold text-slate-500">Loading training assignments…</div>;
  if (!user || !authorized) return <div className="flex min-h-screen items-center justify-center p-6"><div className="max-w-md rounded-2xl border border-amber-200 bg-white p-8 text-center"><h1 className="text-lg font-black text-slate-900">Access restricted</h1><p className="mt-2 text-sm text-slate-600">Center Admin permissions are required to assign students and teachers.</p></div></div>;

  const activeCenter = resolveActiveCenter(user, centerSlug);
  const canManageActiveCenter = Boolean(
    centerSlug && hasCenterRole(activeCenter, "center_admin")
  );

  return <DashboardLayout user={user} activeCenterSlug={centerSlug} onCenterChange={setCenterSlug}>
    <div className="mx-auto max-w-6xl space-y-5">
      <header>
        <p className="text-xs font-bold uppercase tracking-wider text-teal-700">Learning management</p>
        <h1 className="mt-1 text-2xl font-black text-[#092443]">Training Assignments</h1>
        <p className="mt-1 text-sm text-slate-600">Manage student access, scheduled class groups, and course instructors from each course.</p>
      </header>
      {canManageActiveCenter ? <TrainingAssignmentForm centerSlug={centerSlug} /> : <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">{centerSlug ? "Center Admin permissions are required for the selected center." : "No center is available for assignment management."}</p>}
    </div>
  </DashboardLayout>;
}
