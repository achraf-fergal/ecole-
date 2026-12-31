import { Suspense } from "react";
import { notFound } from "next/navigation";

import AdmissionsInboxClient from "@/components/admin/admissions/admissions-inbox-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function CenterAdminAdmissionsRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <AdmissionsInboxClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterAdminAdmissionsPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading admissions…
        </div>
      }
    >
      <CenterAdminAdmissionsRoute {...props} />
    </Suspense>
  );
}
