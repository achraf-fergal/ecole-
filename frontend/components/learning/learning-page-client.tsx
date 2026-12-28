
"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
} from "react";

import { apiGetMe, type AuthUser } from "@/lib/auth";

import LearningSidebar from "./learning-sidebar";
import LessonAssetViewer from "./lesson-asset-viewer";
import LessonTextBlock from "./lesson-text-block";
import LessonMediaBlock from "./lesson-media-block";
import LessonExerciseBlock from "./lesson-exercise-block";
import TeacherExercisePreview from "./teacher-exercise-preview";
import LearningPageSkeleton from "./learning-page-skeleton";

import {
  getLearningLesson,
  getLearningOverview,
  completeLearningStep,
  recordVideoPlaybackHeartbeat,
  LearningApiError,
  type LearningLessonData,
  type LearningOverview,
  type LearningRouteParams,
  type LearningAccessMode,
} from "@/lib/learning";

interface LearningPageClientProps {
  accessMode: LearningAccessMode;
  centerSlug: string;
  courseSlug: string;
  lessonId: number;
  adminPreviewBasePath?: string;
  adminPreviewReturnHref?: string;
  locale?: "en" | "fr";
}

type PageError =
  | "forbidden"
  | "not_found"
  | "network"
  | "server";

function ErrorState({
  type,
  onRetry,
  backHref = "/courses",
}: {
  type: PageError;
  onRetry: () => void;
  backHref?: string;
}) {
  const content = {
    forbidden: {
      title: "Access restricted",
      description:
        "You do not have active permission to access this course or lesson. Contact your learning center for assistance.",
    },
    not_found: {
      title: "Lesson not found",
      description:
        "This lesson may have been removed, unpublished, or is no longer available.",
    },
    network: {
      title: "Connection problem",
      description:
        "We could not connect to the learning service. Check your connection and try again.",
    },
    server: {
      title: "Unable to load your lesson",
      description:
        "An unexpected error occurred while loading the learning content.",
    },
  }[type];

  return (
    <main className="flex min-h-screen items-center justify-center bg-[#f8fafc] p-6">
      <div className="w-full max-w-md rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-sm">
        <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-[#fff3e3] text-[#c77c20]">
          <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.7"
            className="h-7 w-7"
            aria-hidden="true"
          >
            <circle cx="12" cy="12" r="9" />
            <path d="M12 8v5M12 16h.01" />
          </svg>
        </div>

        <h1 className="mt-5 text-xl font-black text-[#102b4c]">
          {content.title}
        </h1>

        <p className="mt-3 text-sm leading-7 text-slate-600">
          {content.description}
        </p>

        <button
          type="button"
          onClick={onRetry}
          className="mt-7 min-h-12 w-full rounded-xl bg-[#092443] px-5 py-3 text-sm font-bold text-white transition hover:bg-[#123b64]"
        >
          Try again
        </button>

        <Link
          href={backHref}
          className="mt-5 inline-block text-xs font-bold text-[#0e8988] hover:underline"
        >
          Back to courses
        </Link>
      </div>
    </main>
  );
}

export default function LearningPageClient({
  accessMode,
  centerSlug,
  courseSlug,
  lessonId,
  adminPreviewBasePath,
  adminPreviewReturnHref,
  locale = "en",
}: LearningPageClientProps) {
  const router = useRouter();

  const courseReturnHref = adminPreviewReturnHref ?? (accessMode === "teacher"
    ? `/teacher/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`
    : `/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}`);

  const lessonHrefPrefix = adminPreviewBasePath
    ? `${adminPreviewBasePath}/lessons`
    : accessMode === "teacher"
      ? `${courseReturnHref}/lessons`
      : `${courseReturnHref}/lessons`;
  const lessonHrefSuffix = adminPreviewBasePath ? "/preview" : "";
  const previewLocaleQuery = adminPreviewBasePath ? `?locale=${locale}` : "";
  const lessonHref = (targetLessonId: number) =>
    `${lessonHrefPrefix}/${targetLessonId}${lessonHrefSuffix}${previewLocaleQuery}`;
  const t = (text: string) => locale === "fr"
    ? ({
        "Student Preview Simulation": "Simulation de l'aperçu élève",
        "Draft Version": "Version brouillon",
        "Published Version": "Version publiée",
        "Legacy Lesson": "Leçon héritée",
      }[text] ?? text)
    : text;

  const routeParams = useMemo<LearningRouteParams>(
    () => ({
      centerSlug,
      courseSlug,
      lessonId,
    }),
    [centerSlug, courseSlug, lessonId]
  );

  const currentPath = lessonHref(lessonId);

  const [overview, setOverview] =
    useState<LearningOverview | null>(null);

  const [lessonData, setLessonData] =
    useState<LearningLessonData | null>(null);

  const [currentUser, setCurrentUser] =
    useState<AuthUser | null>(null);

  const [isLoading, setIsLoading] = useState(true);
  const [isSidebarOpen, setIsSidebarOpen] = useState(false);

  const [pageError, setPageError] =
    useState<PageError | null>(null);

  const [progressError, setProgressError] = useState("");
  const [failedViewEvent, setFailedViewEvent] = useState<{
    stepId: number;
    event: "text_viewed" | "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | "video_self_attested";
    trackingToken?: string;
  } | null>(null);
  const completedViewEvents = useRef(new Set<number>());
  const pendingViewEvents = useRef(new Set<number>());

  const loadLearningPage = useCallback(
    async (signal?: AbortSignal) => {
      setIsLoading(true);
      setPageError(null);

      try {
        // Retrieve course curriculum and current lesson concurrently.
        const [overviewResult, lessonResult, userResult] =
          await Promise.all([
            getLearningOverview(
              centerSlug,
              courseSlug,
              signal,
              accessMode
            ),
            getLearningLesson(routeParams, signal, accessMode),
            apiGetMe(),
          ]);

        if (signal?.aborted) return;

        setOverview(overviewResult);
        setLessonData(lessonResult);
        setCurrentUser(userResult);
      } catch (error: unknown) {
        if (signal?.aborted) return;

        if (error instanceof LearningApiError) {
          if (error.status === 401) {
            router.replace(
              `/login?redirect=${encodeURIComponent(currentPath)}`
            );
            return;
          }

          if (error.status === 403) {
            setPageError("forbidden");
            return;
          }

          if (error.status === 404) {
            setPageError("not_found");
            return;
          }

          if (error.status === 0) {
            setPageError("network");
            return;
          }
        }

        setPageError("server");
      } finally {
        if (!signal?.aborted) {
          setIsLoading(false);
        }
      }
    },
    [
      centerSlug,
      courseSlug,
      accessMode,
      routeParams,
      currentPath,
      router,
    ]
  );

  useEffect(() => {
    const controller = new AbortController();

    queueMicrotask(() => {
      void loadLearningPage(controller.signal);
    });

    return () => {
      controller.abort();
    };
  }, [loadLearningPage]);

  const refreshProgressData = useCallback(async () => {
    const [overviewResult, lessonResult] = await Promise.all([
      getLearningOverview(centerSlug, courseSlug, undefined, accessMode),
      getLearningLesson(routeParams, undefined, accessMode),
    ]);
    setOverview(overviewResult);
    setLessonData(lessonResult);
  }, [accessMode, centerSlug, courseSlug, routeParams]);

  const recordStepView = useCallback(async (
    stepId: number,
    event: "text_viewed" | "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | "video_self_attested",
    trackingToken?: string
  ) => {
    if (overview?.access_mode !== "student" || lessonData?.access_mode !== "student") return;
    if (completedViewEvents.current.has(stepId) || pendingViewEvents.current.has(stepId)) return;
    pendingViewEvents.current.add(stepId);
    setProgressError("");
    try {
      await completeLearningStep(routeParams, stepId, event, trackingToken);
      completedViewEvents.current.add(stepId);
      setFailedViewEvent(null);
    } catch (error: unknown) {
      setFailedViewEvent({ stepId, event, trackingToken });
      if (error instanceof LearningApiError && error.status === 401) {
        router.replace(`/login?redirect=${encodeURIComponent(currentPath)}`);
      } else {
        setProgressError(error instanceof Error ? error.message : "Unable to update learning progress.");
      }
      pendingViewEvents.current.delete(stepId);
      return;
    }
    try {
      await refreshProgressData();
    } catch (error: unknown) {
      setProgressError(error instanceof Error ? error.message : "Unable to refresh learning progress.");
    } finally {
      pendingViewEvents.current.delete(stepId);
    }
  }, [currentPath, lessonData?.access_mode, overview?.access_mode, refreshProgressData, routeParams, router]);

  const recordVideoHeartbeat = useCallback(async (
    stepId: number,
    trackingToken: string,
    currentTimeSeconds: number,
    isPlaying: boolean
  ) => {
    if (overview?.access_mode !== "student" || lessonData?.access_mode !== "student") {
      throw new Error("Video playback tracking is only available to students.");
    }
    return recordVideoPlaybackHeartbeat(routeParams, stepId, trackingToken, currentTimeSeconds, isPlaying);
  }, [lessonData?.access_mode, overview?.access_mode, routeParams]);

  if (isLoading) {
    return <LearningPageSkeleton />;
  }

  if (pageError) {
    return (
      <ErrorState
        type={pageError}
        onRetry={() => void loadLearningPage()}
        backHref={courseReturnHref}
      />
    );
  }

  if (!overview || !lessonData) {
    return (
      <ErrorState
        type="server"
        onRetry={() => void loadLearningPage()}
        backHref={courseReturnHref}
      />
    );
  }

  const { lesson, module, progress, navigation } =
    lessonData;

  // The backend response determines the active learning mode.
  const isAdminPreview =
    overview.access_mode === "admin_preview" ||
    lessonData.access_mode === "admin_preview";
  const isStudent = overview.access_mode === "student" && lessonData.access_mode === "student";

  const isLegacyAdminFallback = isAdminPreview && !lessonData.revision;

  const isCompleted = isStudent && (
    lessonData.progression?.mode === "sequential"
      ? lessonData.progression.lesson_status === "completed"
      : progress?.status === "completed"
  );

  const previousHref = navigation.previous_lesson
    ? lessonHref(navigation.previous_lesson.id)
    : null;

  const nextLessonState = navigation.next_lesson
    ? overview.modules.flatMap((item) => item.lessons).find((item) => item.id === navigation.next_lesson?.id)
    : null;
  const nextHref = navigation.next_lesson && (
    overview.course.progression_mode !== "sequential" || nextLessonState?.progression?.status !== "locked"
  ) ? lessonHref(navigation.next_lesson.id) : null;

  const currentModule = overview.modules.find((item) => item.id === module.id) ?? null;
  const isLastLessonInModule = Boolean(
    currentModule &&
    currentModule.lessons.length > 0 &&
    currentModule.lessons[currentModule.lessons.length - 1]?.id === lesson.id
  );
  const currentModuleAssessment = currentModule?.assessment ?? null;
  const assessmentHref = currentModule
    ? `${courseReturnHref}/modules/${currentModule.id}/assessment`
    : null;
  const finalExamHref = `${courseReturnHref}/final-exam`;

  const activeIncompleteStep = isStudent
    ? (lessonData.progression?.steps?.find((step) => step.status !== "completed" && step.status !== "locked") ?? null)
    : null;
  const activeStepBlock = activeIncompleteStep
    ? (lessonData.blocks?.find((block) => block.id === activeIncompleteStep.lesson_block_id) ?? null)
    : null;
  const activeStepEvent: "text_viewed" | "image_viewed" | "pdf_opened" | "resource_opened" | "video_watched" | null =
    activeIncompleteStep?.step_type === "text"
      ? "text_viewed"
      : activeIncompleteStep?.step_type === "media" && activeStepBlock?.asset
        ? activeStepBlock.asset.asset_type === "video"
          ? "video_watched"
          : activeStepBlock.asset.asset_type === "image"
            ? "image_viewed"
            : activeStepBlock.asset.asset_type === "external_link"
              ? "resource_opened"
              : activeStepBlock.asset.asset_type === "file" && activeStepBlock.asset.mime_type === "application/pdf"
                ? "pdf_opened"
                : null
        : null;

  return (
    <div className="min-h-screen bg-[#f8fafc]">
      {/* Learning Header */}
      <header className="sticky top-0 z-30 border-b border-slate-200 bg-white/95 backdrop-blur-md">
        <div className="mx-auto flex min-h-[72px] max-w-[1600px] items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
          <div className="flex min-w-0 items-center gap-3">
            <Link
              href={courseReturnHref}
              aria-label={
                isAdminPreview
                  ? "Back to curriculum"
                  : "Back to course details"
              }
              className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 text-[#102b4c] transition hover:bg-slate-50"
            >
              <span aria-hidden="true">←</span>
            </Link>

            <div className="min-w-0">
              <p className="text-[9px] font-extrabold uppercase tracking-[0.16em] text-[#0e8988]">
                LEARNING PORTAL
              </p>

              <h1 className="truncate text-sm font-black text-[#102b4c] sm:text-base">
                {overview.course.title}
              </h1>
            </div>
          </div>

          <div className="flex shrink-0 items-center gap-3">
            {isAdminPreview && (
              <span className="rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-extrabold tracking-wide text-indigo-700">
                {t("Student Preview Simulation")}
              </span>
            )}

            <div className="hidden text-right sm:block">
              <p className="text-[10px] text-slate-500">
                Signed in as
              </p>

              <p className="max-w-[180px] truncate text-xs font-bold text-[#102b4c]">
                {currentUser?.name || (overview.access_mode === "teacher" ? "Teacher" : "Student")}
              </p>
            </div>

            <div className="flex h-10 w-10 items-center justify-center rounded-full bg-[#092443] text-sm font-black text-white">
              {(currentUser?.name || (overview.access_mode === "teacher" ? "T" : "S"))
                .charAt(0)
                .toUpperCase()}
            </div>
          </div>
        </div>
      </header>

      <div className="mx-auto flex min-h-[calc(100vh-72px)] max-w-[1600px]">
        {/* Curriculum Sidebar */}
        <LearningSidebar
          overview={overview}
          lessonHrefPrefix={lessonHrefPrefix}
          lessonHrefSuffix={lessonHrefSuffix}
          assessmentHrefPrefix={overview.access_mode === "teacher"
            ? `/teacher/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/modules`
            : `/learn/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/modules`}
          courseOverviewHref={courseReturnHref}
          finalExamHref={!isAdminPreview ? finalExamHref : undefined}
          currentLessonId={lesson.id}
          isMobileOpen={isSidebarOpen}
          onClose={() => setIsSidebarOpen(false)}
        />

        {/* Main Lesson Area */}
        <main className="min-w-0 flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
          <div className="mx-auto max-w-5xl space-y-6">
            {/* Mobile Curriculum Toggle */}
            <button
              type="button"
              onClick={() => setIsSidebarOpen(true)}
              className="mb-5 inline-flex min-h-10 items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-[#102b4c] shadow-sm transition hover:border-[#0e8988] md:hidden"
            >
              <span aria-hidden="true">☰</span>
              Course contents
            </button>

            {/* Lesson Heading */}
            <div className="mb-6">
              <div className="flex flex-wrap items-center gap-2 text-[10px] font-bold uppercase tracking-wider text-slate-500">
                <span>{overview.course.title}</span>
                <span aria-hidden="true">/</span>
                <span>{module.title}</span>
              </div>

              <div className="mt-3 flex flex-wrap items-start justify-between gap-4">
                <div>
                  <h2 className="text-2xl font-black tracking-tight text-[#102b4c] sm:text-3xl">
                    {lesson.title}
                  </h2>

                  {lesson.description && (
                    <p className="mt-3 max-w-3xl text-sm leading-7 text-slate-600">
                      {lesson.description}
                    </p>
                  )}
                </div>

                {isAdminPreview ? (
                  <span
                    className={`rounded-full border px-3 py-1.5 text-xs font-extrabold ${
                      lessonData.revision?.status === "published"
                        ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                        : lessonData.revision?.status === "draft"
                          ? "border-amber-200 bg-amber-50 text-amber-800"
                          : "border-slate-200 bg-slate-100 text-slate-700"
                    }`}
                  >
                    {lessonData.revision?.status === "published"
                      ? t("Published Version")
                      : lessonData.revision?.status === "draft"
                        ? t("Draft Version")
                        : t("Legacy Lesson")}
                  </span>
                ) : overview.access_mode === "teacher" ? (
                  <span className="rounded-full bg-slate-100 px-3 py-1.5 text-[10px] font-extrabold text-slate-600">TEACHER VIEW</span>
                ) : (
                  <span
                    className={`rounded-full px-3 py-1.5 text-[10px] font-extrabold ${
                      isCompleted
                        ? "bg-[#e5f5f2] text-[#087b83]"
                        : "bg-amber-50 text-amber-700"
                    }`}
                  >
                    {isCompleted ? "COMPLETED" : "IN PROGRESS"}
                  </span>
                )}
              </div>

              <div className="mt-4 flex flex-wrap items-center gap-3 text-xs text-slate-500">
                {lesson.duration_minutes !== null && (
                  <span>
                    {lesson.duration_minutes} minutes
                  </span>
                )}

                <span>
                  {lesson.content_type === "video"
                    ? "Video lesson"
                    : lesson.content_type === "reading" || lesson.content_type === "text"
                    ? "Reading lesson"
                    : lesson.content_type === "resources" || lesson.content_type === "file" || lesson.content_type === "image"
                    ? "Resources lesson"
                    : lesson.content_type === "exercise" || lesson.content_type === "quiz"
                    ? "Exercise lesson"
                    : "Lesson"}
                </span>

                {lessonData.revision && (
                  <span className="rounded-md bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-600">
                    Version {lessonData.revision.version_number}
                  </span>
                )}

                {isStudent && (
                  <span>
                    {overview.progress_summary.completion_percentage}%
                    {" "}course progress
                  </span>
                )}

                {isAdminPreview && (
                  <span className="font-bold text-indigo-700">
                    Course status: {overview.course.status}
                  </span>
                )}
              </div>
            </div>

            {/* Lesson Content Blocks */}
            <section className="space-y-6">
              {lessonData.blocks && lessonData.blocks.length > 0 ? (
                lessonData.blocks.map((block) => {
                  const blockContent = (() => { switch (block.block_type) {
                    case "text":
                      return (
                        <LessonTextBlock
                          key={`block-${block.id}`}
                          block={block}
                          params={routeParams}
                          locale={locale}
                          steps={block.steps}
                          onStepViewed={(stepId) => void recordStepView(stepId, "text_viewed")}
                        />
                      );
                    case "media":
                      {
                        const activeMediaStep = block.steps?.find((step) => step.status !== "completed" && step.status !== "locked");
                        return (
                          <LessonMediaBlock
                            key={`block-${block.id}`}
                            block={block}
                            params={routeParams}
                            accessMode={overview.access_mode}
                            stepId={isStudent ? activeMediaStep?.id : undefined}
                            onStepViewed={(stepId, event, trackingToken) =>
                              void recordStepView(stepId, event, trackingToken)
                            }
                            onVideoHeartbeat={(trackingToken, currentTimeSeconds, isPlaying) => {
                              if (!activeMediaStep?.id) {
                                return Promise.reject(new Error("The video is not attached to an active lesson step."));
                              }
                              return recordVideoHeartbeat(activeMediaStep.id, trackingToken, currentTimeSeconds, isPlaying);
                            }}
                          />
                        );
                      }
                    case "exercise":
                      if (overview.access_mode === "teacher") {
                        return <TeacherExercisePreview key={`block-${block.id}`} exercise={block.exercise} />;
                      }
                      return (
                        <LessonExerciseBlock
                          key={`block-${block.id}`}
                          block={block}
                          isAdminPreview={isAdminPreview}
                          params={routeParams}
                          onProgressChanged={() => void refreshProgressData()}
                        />
                      );
                    default:
                      return null;
                  } })();
                  return (
                    <div key={`block-${block.id}`} className="space-y-3">
                      {blockContent}
                    </div>
                  );
                })
              ) : isLegacyAdminFallback ? (
                /* Legacy Fallback Content - Only for Administrative Preview when revision is null */
                <>
                  {lesson.body && (
                    <article className="rounded-2xl border border-slate-200 bg-white p-5 sm:p-7 shadow-xs">
                      <h3 className="text-sm font-black text-[#102b4c]">
                        Lesson content
                      </h3>

                      <div className="mt-4 whitespace-pre-wrap text-sm leading-8 text-slate-700">
                        {lesson.body}
                      </div>
                    </article>
                  )}

                  {lessonData.assets.length > 0 && (
                    <section aria-labelledby="lesson-resources-heading">
                      <div className="mb-4">
                        <h3
                          id="lesson-resources-heading"
                          className="text-lg font-black text-[#102b4c]"
                        >
                          Lesson resources
                        </h3>

                        <p className="mt-1 text-xs text-slate-500">
                          Videos, images, documents and additional learning resources.
                        </p>
                      </div>

                      <div className="space-y-4">
                        {lessonData.assets.map((asset) => (
                          <LessonAssetViewer
                            key={asset.id}
                            asset={asset}
                            params={routeParams}
                            accessMode={overview.access_mode}
                            locale={locale}
                          />
                        ))}
                      </div>
                    </section>
                  )}

                  {lessonData.exercises.length > 0 && overview.access_mode !== "teacher" && (
                    <section className="space-y-4">
                      {lessonData.exercises.map((exercise) => (
                        <LessonExerciseBlock
                          key={`exercise-${exercise.id}`}
                          block={{
                            id: exercise.id,
                            block_type: "exercise",
                            sort_order: exercise.sort_order,
                            content_json: null,
                            asset: null,
                            exercise,
                          }}
                          isAdminPreview={isAdminPreview}
                          params={routeParams}
                        />
                      ))}
                    </section>
                  )}

                  {!lesson.body &&
                    lessonData.assets.length === 0 &&
                    lessonData.exercises.length === 0 && (
                      <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
                        <h3 className="font-black text-[#102b4c]">
                          No lesson content has been added
                        </h3>

                        <p className="mt-2 text-sm text-slate-500">
                          This lesson does not contain text or active media resources yet.
                        </p>
                      </div>
                    )}
                </>
              ) : (
                /* Explicit Unavailable Content State for Students (or Revisions with no usable blocks) */
                <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
                  <h3 className="font-black text-[#102b4c]">
                    {isAdminPreview
                      ? "No lesson content has been added"
                      : "Lesson content is not available"}
                  </h3>

                  <p className="mt-2 text-sm text-slate-500">
                    {isAdminPreview
                      ? "This lesson revision does not contain usable content blocks."
                      : "Your instructor has not added resources to this lesson yet."}
                  </p>
                </div>
              )}
            </section>

            {progressError && isStudent && (
              <div role="alert" className="flex items-center justify-between gap-3 rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700">
                {progressError}
                <button
                  type="button"
                  onClick={() => failedViewEvent
                    ? void recordStepView(failedViewEvent.stepId, failedViewEvent.event, failedViewEvent.trackingToken)
                    : void refreshProgressData()}
                  className="shrink-0 font-bold underline"
                >
                  Retry lesson update
                </button>
              </div>
            )}

            {isStudent && !isCompleted && activeIncompleteStep && activeStepEvent && activeStepEvent !== "video_watched" && (
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                <p className="text-xs font-medium text-slate-600">
                  Finished this step? Mark it as completed to continue.
                </p>
                <button
                  type="button"
                  onClick={() => void recordStepView(activeIncompleteStep.id, activeStepEvent)}
                  className="rounded-xl bg-[#0e8988] px-4 py-2.5 text-xs font-bold text-white transition hover:bg-[#0b7271]"
                >
                  Mark as completed
                </button>
              </div>
            )}

              {/* Previous and Next Navigation */}
              <nav
                aria-label="Lesson navigation"
                className="grid gap-3 border-t border-slate-200 pt-6 sm:grid-cols-2"
              >
                {previousHref ? (
                  <Link
                    href={previousHref}
                    className="rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-[#0e8988] hover:bg-[#f0faf8]"
                  >
                    <span className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      ← Previous lesson
                    </span>

                    <span className="mt-2 block text-sm font-extrabold text-[#102b4c]">
                      {navigation.previous_lesson?.title}
                    </span>
                  </Link>
                ) : (
                  <div className="rounded-2xl border border-dashed border-slate-200 p-4">
                    <p className="text-xs text-slate-400">
                      This is the first lesson.
                    </p>
                  </div>
                )}

                {nextHref ? (
                  <Link
                    href={nextHref}
                    className="rounded-2xl border border-slate-200 bg-white p-4 text-right transition hover:border-[#0e8988] hover:bg-[#f0faf8]"
                  >
                    <span className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Next lesson →
                    </span>

                    <span className="mt-2 block text-sm font-extrabold text-[#102b4c]">
                      {navigation.next_lesson?.title}
                    </span>
                  </Link>
                ) : isStudent && isLastLessonInModule && currentModuleAssessment && assessmentHref && currentModuleAssessment.status !== "passed" ? (
                  currentModuleAssessment.status === "available" || currentModuleAssessment.status === "in_progress" ? (
                    <Link
                      href={assessmentHref}
                      className="rounded-2xl border border-[#bce5df] bg-[#f0faf8] p-4 text-right transition hover:border-[#0e8988] hover:bg-[#e5f5f2]"
                    >
                      <span className="text-[10px] font-bold uppercase tracking-wider text-[#0e8988]">
                        {currentModuleAssessment.status === "in_progress"
                          ? "Resume module assessment →"
                          : "Take module assessment →"}
                      </span>

                      <span className="mt-2 block text-sm font-extrabold text-[#102b4c]">
                        {currentModuleAssessment.title}
                      </span>
                    </Link>
                  ) : (
                    <div className="rounded-2xl border border-dashed border-slate-200 p-4 text-right">
                      <p className="text-xs font-bold text-slate-600">
                        {currentModuleAssessment.status === "failed"
                          ? "Module assessment · Attempts exhausted"
                          : "Module assessment locked"}
                      </p>
                      <p className="mt-1 text-xs text-slate-400">
                        {currentModuleAssessment.status === "failed"
                          ? "Contact your teacher for assistance."
                          : `Complete this lesson to unlock ${currentModuleAssessment.title}.`}
                      </p>
                    </div>
                  )
                ) : isStudent && overview.final_exam ? (
                  overview.final_exam.status === "locked" ? (
                    <div className="rounded-2xl border border-dashed border-slate-200 p-4 text-right">
                      <p className="text-xs font-bold text-slate-600">
                        Course final exam locked
                      </p>
                      <p className="mt-1 text-xs text-slate-400">
                        {overview.final_exam.reasons[0] ?? "Complete all required lessons and module assessments to unlock."}
                      </p>
                    </div>
                  ) : overview.final_exam.status === "unavailable" ? (
                    <div className="rounded-2xl border border-dashed border-slate-200 p-4 text-right">
                      <p className="text-xs font-bold text-slate-600">
                        Course final exam unavailable
                      </p>
                      <p className="mt-1 text-xs text-slate-400">
                        {overview.final_exam.reasons[0] ?? "No final exam is currently available."}
                      </p>
                    </div>
                  ) : (
                    <Link
                      href={finalExamHref}
                      className="rounded-2xl border border-[#bce5df] bg-[#f0faf8] p-4 text-right transition hover:border-[#0e8988] hover:bg-[#e5f5f2]"
                    >
                      <span className="text-[10px] font-bold uppercase tracking-wider text-[#0e8988]">
                        {overview.final_exam.status === "in_progress"
                          ? "Resume final exam →"
                          : overview.final_exam.status === "passed"
                            ? "Final exam · Passed →"
                            : overview.final_exam.status === "attempts_exhausted"
                              ? "Final exam · Attempts exhausted →"
                              : "Take final exam →"}
                      </span>

                      <span className="mt-2 block text-sm font-extrabold text-[#102b4c]">
                        {overview.final_exam.title}
                      </span>
                    </Link>
                  )
                ) : (
                  <div className="rounded-2xl border border-dashed border-slate-200 p-4 text-right">
                    <p className="text-xs text-slate-400">
                      {isAdminPreview
                        ? "You have reached the last lesson in this course."
                        : "You have reached the last published lesson."}
                    </p>
                  </div>
                )}
              </nav>
          </div>
        </main>
      </div>
    </div>
  );
}
