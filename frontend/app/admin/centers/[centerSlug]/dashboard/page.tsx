import { Suspense } from "react";
import { notFound } from "next/navigation";

import CenterDashboardClient from "@/components/admin/dashboard/center-dashboard-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function CenterDashboardRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <CenterDashboardClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterAdminDashboardPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading dashboard…
        </div>
      }
    >
      <CenterDashboardRoute {...props} />
    </Suspense>
  );
}
