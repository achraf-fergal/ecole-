
import type { Metadata } from "next";
import { Suspense } from "react";
import { connection } from "next/server";
import HomePage from "@/components/home-page";

export const metadata: Metadata = {
  title: "Language Center | Learn. Progress. Achieve.",
  description:
    "Explore English, French and other language programmes. Find a course that fits your goals and contact our language centre.",
  keywords: [
    "language centre",
    "language courses",
    "English courses",
    "French courses",
    "Casablanca",
  ],
  openGraph: {
    title: "Language Center | Learn. Progress. Achieve.",
    description:
      "Discover language programmes for study, work and everyday communication.",
    type: "website",
  },
};

async function RuntimeConfiguredHome() {
  // CENTER_SLUG is deployment runtime configuration, not a build-time constant.
  await connection();
  const centerSlug = process.env.CENTER_SLUG?.trim() ?? "";

  return <HomePage centerSlug={centerSlug} />;
}

export default function Home() {
  return (
    <Suspense fallback={<HomePage centerSlug="" />}>
      <RuntimeConfiguredHome />
    </Suspense>
  );
}
