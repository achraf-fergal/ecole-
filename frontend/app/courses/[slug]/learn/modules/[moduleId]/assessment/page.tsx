import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import ModuleAssessmentPageClient from "@/components/learning/module-assessment-page-client";

export const instant = false;

export const metadata: Metadata = { title: "Module Assessment", robots: { index: false, follow: false, noarchive: true } };

export default async function ModuleAssessmentPage({ params, searchParams }: {
  params: Promise<{ slug: string; moduleId: string }>;
  searchParams: Promise<{ center?: string }>;
}) {
  const [{ slug, moduleId }, query] = await Promise.all([params, searchParams]);
  const centerSlug = query.center?.trim() || "";
  if (!slug || slug.length > 150 || slug.includes("/") || slug.includes("..") || !/^[1-9]\d*$/.test(moduleId) || !Number.isSafeInteger(Number(moduleId))) notFound();
  if (!/^[\w-]{1,150}$/.test(centerSlug)) return <main className="mx-auto flex min-h-screen max-w-xl flex-col items-center justify-center p-6 text-center"><h1 className="text-xl font-black text-[#102b4c]">Center is required</h1><p className="mt-3 text-sm text-slate-600">Open this assessment from the course overview so the correct learning center is selected.</p><Link href="/my-learning" className="mt-5 inline-flex min-h-11 items-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white">Go to My Learning</Link></main>;
  return <ModuleAssessmentPageClient centerSlug={centerSlug} courseSlug={slug} moduleId={Number(moduleId)} />;
}
