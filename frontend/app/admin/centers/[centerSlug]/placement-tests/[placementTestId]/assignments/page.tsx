import { Suspense } from "react";
import { notFound } from "next/navigation";

import PlacementStudentAccessDashboard from "@/components/admin/placement-tests/placement-student-access-dashboard";

interface PageProps {
  params: Promise<{ centerSlug: string; placementTestId: string }>;
  searchParams: Promise<{ studentProfileId?: string | string[] }>;
}

export default function PlacementTestAssignmentsPage(props: PageProps) {
  return (
    <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading student exam access…</main>}>
      <PlacementTestAssignmentsRoute {...props} />
    </Suspense>
  );
}

async function PlacementTestAssignmentsRoute({ params, searchParams }: PageProps) {
  const [{ centerSlug, placementTestId }, query] = await Promise.all([params, searchParams]);
  const testId = Number(placementTestId);
  const rawStudentProfileId = Array.isArray(query.studentProfileId) ? query.studentProfileId[0] : query.studentProfileId;
  const parsedStudentProfileId = rawStudentProfileId ? Number(rawStudentProfileId) : null;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !Number.isSafeInteger(testId) || testId < 1) notFound();

  return (
    <PlacementStudentAccessDashboard
      centerSlug={centerSlug}
      placementTestId={testId}
      initialStudentProfileId={parsedStudentProfileId && Number.isSafeInteger(parsedStudentProfileId) && parsedStudentProfileId > 0 ? parsedStudentProfileId : null}
    />
  );
}
