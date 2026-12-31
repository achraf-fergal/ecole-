import { Suspense } from "react";
import { notFound } from "next/navigation";

import TeachersDirectoryClient from "@/components/admin/teachers/teachers-directory-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function CenterAdminTeachersRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <TeachersDirectoryClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterAdminTeachersPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading teachers…
        </div>
      }
    >
      <CenterAdminTeachersRoute {...props} />
    </Suspense>
  );
}
