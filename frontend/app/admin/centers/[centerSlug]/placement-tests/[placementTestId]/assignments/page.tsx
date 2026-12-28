import { notFound } from "next/navigation";

import PlacementStudentAccessDashboard from "@/components/admin/placement-tests/placement-student-access-dashboard";

export default async function PlacementTestAssignmentsPage({
  params,
}: {
  params: Promise<{ centerSlug: string; placementTestId: string }>;
}) {
  const { centerSlug, placementTestId } = await params;
  const testId = Number(placementTestId);
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !Number.isSafeInteger(testId) || testId < 1) notFound();

  return <PlacementStudentAccessDashboard centerSlug={centerSlug} placementTestId={testId} />;
}
