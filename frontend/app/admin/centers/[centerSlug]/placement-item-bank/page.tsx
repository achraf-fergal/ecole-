import { Suspense } from "react";
import PlacementItemBankWorkspace from "@/components/admin/placement-tests/placement-item-bank-workspace";

export default function Page({ params }: { params: Promise<{ centerSlug: string }> }) {
  return (
    <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading placement item bank…</main>}>
      <PlacementItemBankRoute params={params} />
    </Suspense>
  );
}

async function PlacementItemBankRoute({ params }: { params: Promise<{ centerSlug: string }> }) {
  const { centerSlug } = await params;
  return <PlacementItemBankWorkspace centerSlug={centerSlug} />;
}
