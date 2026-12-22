import { Suspense } from "react";
import { notFound } from "next/navigation";

import StudentsManagementClient from "@/components/admin/students/students-management-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function CenterAdminStudentsRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <StudentsManagementClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterAdminStudentsPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading students…
        </div>
      }
    >
      <CenterAdminStudentsRoute {...props} />
    </Suspense>
  );
}
