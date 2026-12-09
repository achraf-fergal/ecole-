import { Suspense } from "react";
import { notFound } from "next/navigation";

import TeacherProfileClient from "@/components/admin/teachers/teacher-profile-client";

interface PageProps {
  params: Promise<{ centerSlug: string; teacherId: string }>;
}

async function CenterAdminTeacherProfileRoute({ params }: PageProps) {
  const { centerSlug, teacherId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  if (!/^\d+$/.test(teacherId)) notFound();

  return (
    <TeacherProfileClient
      key={`${centerSlug}-${teacherId}`}
      centerSlug={centerSlug}
      teacherId={teacherId}
    />
  );
}

export default function CenterAdminTeacherProfilePage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading teacher profile…
        </div>
      }
    >
      <CenterAdminTeacherProfileRoute {...props} />
    </Suspense>
  );
}
