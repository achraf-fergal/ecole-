import { Suspense } from "react";
import { notFound } from "next/navigation";

import StudentInvitationAcceptClient from "@/components/auth/student-invitation-accept-client";

interface PageProps {
  params: Promise<{ token: string }>;
}

async function StudentInvitationRoute({ params }: PageProps) {
  const { token } = await params;
  if (!/^[A-Za-z0-9_-]{16,128}$/.test(token)) {
    notFound();
  }
  return <StudentInvitationAcceptClient token={token} />;
}

export default function StudentInvitationPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-slate-50 text-sm font-semibold text-slate-500">
          Loading invitation…
        </div>
      }
    >
      <StudentInvitationRoute {...props} />
    </Suspense>
  );
}
