import { Suspense } from "react";
import PlacementTestDirectory from "@/components/admin/placement-tests/placement-test-directory";

export default function Page({ params }: { params: Promise<{ centerSlug: string }> }) {
  return <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading placement tests…</main>}>
    <PlacementTestsRoute params={params} />
  </Suspense>;
}

async function PlacementTestsRoute({ params }: { params: Promise<{ centerSlug: string }> }) {
  const { centerSlug } = await params;
  return <PlacementTestDirectory centerSlug={centerSlug} />;
}
