import { Suspense } from "react";
import { notFound } from "next/navigation";

import PlacementStudentAccessDashboard from "@/components/admin/placement-tests/placement-student-access-dashboard";

interface PageProps {
  params: Promise<{ centerSlug: string; placementTestId: string }>;
}

export default function PlacementTestAssignmentsPage(props: PageProps) {
  return (
    <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading student exam access…</main>}>
      <PlacementTestAssignmentsRoute {...props} />
    </Suspense>
  );
}

async function PlacementTestAssignmentsRoute({ params }: PageProps) {
  const { centerSlug, placementTestId } = await params;
  const testId = Number(placementTestId);
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !Number.isSafeInteger(testId) || testId < 1) notFound();

  return <PlacementStudentAccessDashboard centerSlug={centerSlug} placementTestId={testId} />;
}
