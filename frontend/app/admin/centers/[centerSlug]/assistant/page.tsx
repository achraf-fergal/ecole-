import { Suspense } from "react";
import { notFound } from "next/navigation";
import AssistantManagementClient from "@/components/admin/assistant/assistant-management-client";

interface PageProps {
  params: Promise<{ centerSlug: string }>;
}

async function AssistantRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();

  return <AssistantManagementClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function AssistantManagementPage(props: PageProps) {
  return (
    <Suspense fallback={<main className="mx-auto max-w-7xl p-8" aria-live="polite">Loading assistant settings…</main>}>
      <AssistantRoute {...props} />
    </Suspense>
  );
}
