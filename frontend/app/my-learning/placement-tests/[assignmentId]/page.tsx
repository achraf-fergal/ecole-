import { Suspense } from "react";
import PlacementTestPlayer from "@/components/learning/placement-test-player";

export default function Page({ params, searchParams }: { params: Promise<{ assignmentId: string }>; searchParams: Promise<{ center?: string; locale?: string }> }) {
  return <Suspense fallback={<main className="mx-auto max-w-3xl p-6" aria-live="polite">Loading placement test…</main>}>
    <PlacementTestRoute params={params} searchParams={searchParams} />
  </Suspense>;
}

async function PlacementTestRoute({ params, searchParams }: { params: Promise<{ assignmentId: string }>; searchParams: Promise<{ center?: string; locale?: string }> }) {
  const [{ assignmentId }, query] = await Promise.all([params, searchParams]);
  const id = Number(assignmentId);
  if (!Number.isSafeInteger(id) || id < 1 || !query.center) return <main className="p-8">Placement test not found.</main>;
  const locale = query.locale === "fr" || query.locale === "ar" ? query.locale : "en";
  return <PlacementTestPlayer assignmentId={id} center={query.center} locale={locale} />;
}
