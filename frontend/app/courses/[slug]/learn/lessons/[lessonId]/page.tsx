
import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";

import LearningPageClient from "@/components/learning/learning-page-client";

export const metadata: Metadata = {
  title: "Course Learning",
  robots: {
    index: false,
    follow: false,
    noarchive: true,
  },
};

interface PageProps {
  params: Promise<{
    slug: string;
    lessonId: string;
  }>;
  searchParams?: Promise<{
    center?: string;
  }>;
}

function isValidCourseSlug(slug: string): boolean {
  return (
    slug.length > 0 &&
    slug.length <= 150 &&
    !slug.includes("/") &&
    !slug.includes("\\") &&
    !slug.includes("..")
  );
}

function isValidLessonId(value: string): boolean {
  return (
    /^[1-9]\d*$/.test(value) &&
    Number.isSafeInteger(Number(value))
  );
}

function isValidCenterSlug(slug: string): boolean {
  return (
    slug.length > 0 &&
    slug.length <= 150 &&
    /^[a-zA-Z0-9_\-]+$/.test(slug)
  );
}

export default async function LearningLessonPage({
  params,
  searchParams,
}: PageProps) {
  const { slug, lessonId } = await params;
  const resolvedSearchParams = searchParams ? await searchParams : {};

  if (
    !isValidCourseSlug(slug) ||
    !isValidLessonId(lessonId)
  ) {
    notFound();
  }

  const rawCenter = resolvedSearchParams.center?.trim() || "";

  const centerSlug = isValidCenterSlug(rawCenter) ? rawCenter : "";

  if (!centerSlug) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f8fafc] p-6">
        <div className="w-full max-w-md rounded-3xl border border-amber-200 bg-white p-8 text-center">
          <h1 className="text-xl font-black text-[#102b4c]">
            Center is required
          </h1>

          <p className="mt-3 text-sm leading-7 text-slate-600">
            Open this lesson from My Learning so the correct learning center is selected.
          </p>
          <Link href="/my-learning" className="mt-5 inline-flex min-h-11 items-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white">Go to My Learning</Link>
        </div>
      </main>
    );
  }

  return (
    <LearningPageClient
      accessMode="student"
      centerSlug={centerSlug}
      courseSlug={slug}
      lessonId={Number(lessonId)}
    />
  );
}
