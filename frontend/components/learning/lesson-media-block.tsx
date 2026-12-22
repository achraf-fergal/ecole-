"use client";

import React from "react";
import LessonAssetViewer from "./lesson-asset-viewer";
import type { LessonBlock, LearningAccessMode, LearningRouteParams } from "@/lib/learning";

interface LessonMediaBlockProps {
  block: LessonBlock;
  params: LearningRouteParams;
  accessMode?: LearningAccessMode;
  autoPreviewImages?: boolean;
  locale?: "en" | "fr";
  stepId?: number;
  onStepViewed?: (stepId: number, event: "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | "video_self_attested", trackingToken?: string) => void;
}

export default function LessonMediaBlock({ block, params, accessMode, autoPreviewImages, locale, stepId, onStepViewed }: LessonMediaBlockProps) {
  if (!block.asset) {
    return null;
  }

  // LessonAssetViewer already renders its own frame; a second padded card only adds empty space.
  return <LessonAssetViewer asset={block.asset} params={params} accessMode={accessMode} autoPreviewImages={autoPreviewImages} locale={locale} stepId={stepId} onStepViewed={onStepViewed} />;
}
