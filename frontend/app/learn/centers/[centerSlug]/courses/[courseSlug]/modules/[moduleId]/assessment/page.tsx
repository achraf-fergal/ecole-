import { Suspense } from "react";
import { notFound } from "next/navigation";
import ModuleAssessmentPageClient from "@/components/learning/module-assessment-page-client";

interface PageProps {
  params: Promise<{ centerSlug: string; courseSlug: string; moduleId: string }>;
}

async function StudentModuleAssessmentRoute({ params }: PageProps) {
  const { centerSlug, courseSlug, moduleId } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug) || !/^[\w-]{1,150}$/.test(courseSlug) || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) notFound();
  return <ModuleAssessmentPageClient centerSlug={centerSlug} courseSlug={courseSlug} moduleId={Number(moduleId)} />;
}

export default function StudentModuleAssessmentPage(props: PageProps) {
  return (
    <Suspense
      fallback={
        <main className="mx-auto max-w-6xl p-6">
          <div className="rounded-2xl border bg-white p-8 text-sm text-slate-500">Loading assessment…</div>
        </main>
      }
    >
      <StudentModuleAssessmentRoute {...props} />
    </Suspense>
  );
}
