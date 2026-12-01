import type { Metadata } from "next";
import MyLearningClient from "@/components/learning/my-learning-client";

export const metadata: Metadata = { title: "My Learning", robots: { index: false, follow: false } };

export default function MyLearningPage() {
  return <MyLearningClient />;
}
