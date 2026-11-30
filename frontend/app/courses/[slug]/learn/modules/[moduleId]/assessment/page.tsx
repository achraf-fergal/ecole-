import type { Metadata } from "next";
import { notFound } from "next/navigation";
import ModuleAssessmentPageClient from "@/components/learning/module-assessment-page-client";

export const instant = false;

export const metadata: Metadata = { title: "Module Assessment", robots: { index: false, follow: false, noarchive: true } };

export default async function ModuleAssessmentPage({ params, searchParams }: {
  params: Promise<{ slug: string; moduleId: string }>;
  searchParams: Promise<{ center?: string }>;
}) {
  const [{ slug, moduleId }, query] = await Promise.all([params, searchParams]);
  const centerSlug = query.center?.trim() || process.env.CENTER_SLUG?.trim() || "";
  if (!slug || slug.length > 150 || slug.includes("/") || slug.includes("..") || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId)) || !/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <ModuleAssessmentPageClient centerSlug={centerSlug} courseSlug={slug} moduleId={Number(moduleId)} />;
}
