import { Suspense } from "react";
import { notFound } from "next/navigation";

import StudentProfileClient from "@/components/admin/students/student-profile-client";

interface PageProps {
  params: Promise<{ centerSlug: string; studentId: string }>;
}

async function CenterAdminStudentProfileRoute({ params }: PageProps) {
  const { centerSlug, studentId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  if (!/^\d+$/.test(studentId)) notFound();

  return (
    <StudentProfileClient
      key={`${centerSlug}-${studentId}`}
      centerSlug={centerSlug}
      studentId={studentId}
    />
  );
}

export default function CenterAdminStudentProfilePage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading student profile…
        </div>
      }
    >
      <CenterAdminStudentProfileRoute {...props} />
    </Suspense>
  );
}
