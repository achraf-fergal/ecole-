"use client";

import React from "react";
import LessonAssetViewer from "./lesson-asset-viewer";
import type { LessonBlock, LearningRouteParams } from "@/lib/learning";

interface LessonMediaBlockProps {
  block: LessonBlock;
  params: LearningRouteParams;
  autoPreviewImages?: boolean;
  locale?: "en" | "fr";
}

export default function LessonMediaBlock({ block, params, autoPreviewImages, locale }: LessonMediaBlockProps) {
  if (!block.asset) {
    return null;
  }

  // LessonAssetViewer already renders its own frame; a second padded card only adds empty space.
  return <LessonAssetViewer asset={block.asset} params={params} autoPreviewImages={autoPreviewImages} locale={locale} />;
}
