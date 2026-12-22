import { Suspense } from "react";
import { notFound } from "next/navigation";

import LeadDetailClient from "@/components/admin/admissions/lead-detail-client";

interface PageProps {
  params: Promise<{ centerSlug: string; leadId: string }>;
}

async function CenterAdminLeadDetailRoute({ params }: PageProps) {
  const { centerSlug, leadId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[1-9]\d*$/.test(leadId) || !Number.isSafeInteger(Number(leadId))) {
    notFound();
  }
  return <LeadDetailClient key={`${centerSlug}-${leadId}`} centerSlug={centerSlug} leadId={leadId} />;
}

export default function CenterAdminLeadDetailPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading lead details…
        </div>
      }
    >
      <CenterAdminLeadDetailRoute {...props} />
    </Suspense>
  );
}
