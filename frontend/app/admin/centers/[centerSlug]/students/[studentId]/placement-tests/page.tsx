import { Suspense } from "react";
import PlacementTestDirectory from "@/components/admin/placement-tests/placement-test-directory";

export default function Page({ params }: { params: Promise<{ centerSlug: string; studentId: string }> }) {
  return <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading student placement tests…</main>}>
    <StudentPlacementTestsRoute params={params} />
  </Suspense>;
}

async function StudentPlacementTestsRoute({ params }: { params: Promise<{ centerSlug: string; studentId: string }> }) {
  const { centerSlug, studentId } = await params;
  return <PlacementTestDirectory centerSlug={centerSlug} studentId={Number(studentId)} />;
}
