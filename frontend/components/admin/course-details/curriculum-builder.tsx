"use client";

import React, { useEffect, useMemo, useRef, useState } from "react";
import Link from "next/link";
import {
  archiveAdminLesson,
  archiveAdminModule,
  createAdminLesson,
  createAdminModule,
  duplicateAdminLesson,
  moveAdminLesson,
  publishAdminModule,
  reorderAdminLessons,
  reorderAdminModules,
  restoreAdminLesson,
  restoreAdminModule,
  updateAdminLesson,
  updateAdminModule,
  getAdminModuleAssessment,
  saveAdminModuleAssessment,
  publishAdminModuleAssessment,
  archiveAdminModuleAssessment,
  type AdminModuleAssessment,
  type ModuleAssessmentQuestionType,
  type CanonicalLessonKind,
  type CurriculumLesson,
  type CurriculumModule,
  type EffectiveLessonKind,
} from "@/lib/admin-learning";
import { getLessonAssetAccess } from "@/lib/learning";

interface CurriculumBuilderProps {
  centerSlug: string;
  courseSlug: string;
  locale: "en" | "fr";
  modules: CurriculumModule[];
  onRefresh: () => Promise<void>;
  renderLessonPreview: (lessonId: number) => React.ReactNode;
  openPreviews: Record<number, boolean>;
  onTogglePreview: (lessonId: number) => void;
}

const KIND_META: Record<
  EffectiveLessonKind,
  { label: string; badgeClass: string; thumbClass: string; shortHint: string }
> = {
  video: {
    label: "Video",
    badgeClass: "bg-indigo-50 text-indigo-800 border-indigo-200",
    thumbClass: "bg-indigo-50 text-indigo-700 border-indigo-200",
    shortHint: "Primary video with optional notes",
  },
  reading: {
    label: "Reading",
    badgeClass: "bg-teal-50 text-teal-800 border-teal-200",
    thumbClass: "bg-teal-50 text-teal-700 border-teal-200",
    shortHint: "Rich text & inline images",
  },
  resources: {
    label: "Resources",
    badgeClass: "bg-amber-50 text-amber-800 border-amber-200",
    thumbClass: "bg-amber-50 text-amber-700 border-amber-200",
    shortHint: "Downloadable files & handouts",
  },
  exercise: {
    label: "Exercise",
    badgeClass: "bg-emerald-50 text-emerald-800 border-emerald-200",
    thumbClass: "bg-emerald-50 text-emerald-700 border-emerald-200",
    shortHint: "Graded assessment & feedback",
  },
  legacy_mixed: {
    label: "Mixed Content",
    badgeClass: "bg-slate-100 text-slate-700 border-slate-300",
    thumbClass: "bg-slate-100 text-slate-600 border-slate-300",
    shortHint: "Legacy mixed lesson blocks",
  },
};

const CREATE_KIND_CARDS: { value: CanonicalLessonKind; label: string; description: string }[] = [
  { value: "video", label: "Video", description: "Upload a video or link YouTube / Google Drive." },
  { value: "reading", label: "Reading", description: "Structured article with headings and inline images." },
  { value: "resources", label: "Resources", description: "PDFs, worksheets, audio, or downloadable files." },
  { value: "exercise", label: "Exercise", description: "Interactive quiz with auto-grading and review." },
];

const STATUS_BADGES: Record<string, string> = {
  draft: "border-amber-200 bg-amber-50 text-amber-800",
  published: "border-emerald-200 bg-emerald-50 text-emerald-800",
  archived: "border-slate-200 bg-slate-100 text-slate-600",
};

interface AssessmentQuestionForm {
  question_type: ModuleAssessmentQuestionType;
  prompt: string;
  explanation: string;
  points: number;
  answer_config_json: string;
  options: { option_text: string; is_correct: boolean }[];
}

interface AssessmentForm {
  title: string;
  instructions: string;
  passing_score: number;
  max_attempts: string;
  questions: AssessmentQuestionForm[];
}

const emptyAssessmentForm = (): AssessmentForm => ({ title: "", instructions: "", passing_score: 70, max_attempts: "", questions: [] });

const BUILDER_FR: Record<string, string> = {
  "Module Final Assessment": "Évaluation finale du module", "Add final assessment": "Ajouter une évaluation finale",
  "Edit assessment": "Modifier l'évaluation", "Preview assessment": "Aperçu de l'évaluation", "Publish assessment": "Publier l'évaluation",
  "Archive assessment": "Archiver l'évaluation", "Assessment title": "Titre de l'évaluation", Instructions: "Consignes",
  "Passing score (%)": "Seuil de réussite (%)", "Max attempts (blank = unlimited)": "Nombre de tentatives (vide = illimité)",
  "Add question": "Ajouter une question", "Question prompt": "Énoncé de la question", "Question type": "Type de question",
  Points: "Points", "Answer key JSON (for text questions)": "Réponses JSON (questions textuelles)",
  "Add option": "Ajouter une option", "Remove question": "Supprimer la question", "Save assessment draft": "Enregistrer le brouillon",
  "No questions yet.": "Aucune question.", "Question count": "Nombre de questions", "Assessment preview": "Aperçu de l'évaluation",
  "Total points": "Points totaux", "Exercise Ready": "Exercice prêt",
  "exercise configuration incomplete": "la configuration de l'exercice est incomplète",
  "Video": "Vidéo", "Reading": "Lecture", "Resources": "Ressources", "Exercise": "Exercice",
  "Mixed Content": "Contenu mixte", "Primary video with optional notes": "Vidéo principale avec notes facultatives",
  "Rich text & inline images": "Texte enrichi et images intégrées", "Downloadable files & handouts": "Fichiers et documents téléchargeables",
  "Graded assessment & feedback": "Évaluation notée et commentaires", "Legacy mixed lesson blocks": "Anciens blocs de leçon mixtes",
  "Upload a video or link YouTube / Google Drive.": "Importez une vidéo ou ajoutez un lien YouTube / Google Drive.",
  "Structured article with headings and inline images.": "Article structuré avec titres et images intégrées.",
  "PDFs, worksheets, audio, or downloadable files.": "PDF, fiches, audio ou fichiers à télécharger.",
  "Interactive quiz with auto-grading and review.": "Quiz interactif avec correction automatique et révision.",
  "Operation failed. Please try again.": "L'opération a échoué. Veuillez réessayer.",
  "Changes were saved, but the curriculum list could not be refreshed:": "Les modifications sont enregistrées, mais le programme n'a pas pu être actualisé :",
  "Changes were saved, but the curriculum list could not be refreshed.": "Les modifications sont enregistrées, mais le programme n'a pas pu être actualisé.",
  "Archive module ": "Archiver le module ", " and its lessons? Historical revisions and student attempts will be preserved.": " et ses leçons ? Les révisions et les tentatives des élèves seront conservées.",
  "Archive lesson ": "Archiver la leçon ", "? Published history and student attempts will remain intact.": " ? L'historique publié et les tentatives des élèves seront conservés.",
  "Curriculum Builder": "Gestion du programme", "Organize modules and lessons. Open any lesson to edit its specialized content, revisions, or exercises.": "Organisez les modules et les leçons. Ouvrez une leçon pour modifier son contenu, ses révisions ou ses exercices.",
  "Expand All": "Tout développer", "Collapse All": "Tout réduire", Cancel: "Annuler", "Add Module": "Ajouter un module",
  "Refresh Now": "Actualiser", "Lesson ": "Leçon ", " created as Draft.": " créée comme brouillon.",
  "Open Lesson Editor →": "Ouvrir l'éditeur de leçon →", Dismiss: "Fermer", "New Module": "Nouveau module",
  "Module title": "Titre du module", "e.g. Module 1: Everyday Greetings": "ex. Module 1 : salutations courantes",
  "Description (optional)": "Description (facultatif)", "Brief summary of this module": "Bref résumé du module",
  "Create Module": "Créer le module", "Creating…": "Création…", "Search modules and lessons": "Rechercher des modules et des leçons",
  "Search modules or lessons...": "Rechercher des modules ou des leçons…", "Filter by lesson type": "Filtrer par type de leçon",
  "All lesson types": "Tous les types de leçon", "Filter by lesson status": "Filtrer par statut de leçon", "All statuses": "Tous les statuts",
  "Filter by module": "Filtrer par module", "All modules": "Tous les modules", "Showing ": "Affichage de ",
  " of ": " sur ", " total lessons across ": " leçons au total dans ", " module(s). Reordering is disabled while filtered.": " module(s). Le réordonnancement est désactivé avec les filtres.",
  "No modules in this course yet": "Aucun module dans ce cours", "No modules or lessons match your current filters.": "Aucun module ou leçon ne correspond aux filtres actuels.",
  "Course outline": "Plan du cours", "Module description": "Description du module", Save: "Enregistrer", "Module ": "Module ",
  " published": " publié(s)", "Move module up": "Monter le module", "Move module down": "Descendre le module", Rename: "Renommer",
  "Move module ": "Déplacer le module ", "Move lesson ": "Déplacer la leçon ", " up": " vers le haut", " down": " vers le bas",
  Publish: "Publier", "Restore to Draft": "Restaurer en brouillon", Archive: "Archiver", "Add Lesson": "Ajouter une leçon",
  "Add Lesson to ": "Ajouter une leçon à ", "Lesson type": "Type de leçon", "Lesson title": "Titre de la leçon",
  "e.g. Present Simple Practice": "ex. Exercices sur le présent simple", "Duration (min, optional)": "Durée (min, facultatif)",
  "Short description (optional)": "Description courte (facultatif)", "Create Lesson": "Créer la leçon", "No lessons match in this module.": "Aucune leçon ne correspond dans ce module.",
  "Add your first lesson": "Ajouter votre première leçon", "This lesson contains saved content. Its type is locked to protect existing blocks.": "Cette leçon contient du contenu enregistré. Son type est verrouillé pour protéger les blocs existants.",
  "Short description": "Description courte", "Duration (min)": "Durée (min)", "Draft changes": "Modifications en brouillon",
  "Video ready": "Vidéo prête", "No video uploaded yet": "Aucune vidéo importée", "Reading content ready": "Contenu de lecture prêt",
  "Empty reading draft": "Brouillon de lecture vide", "valid resource(s)": "ressource(s) valide(s)", "question(s)": "question(s)",
  "missing/archived asset(s)": "ressource(s) manquante(s) ou archivée(s)", "Move lesson up": "Monter la leçon", "Move lesson down": "Descendre la leçon",
  Hide: "Masquer", Preview: "Aperçu", Edit: "Modifier", "Open Editor": "Ouvrir l'éditeur", "More actions for ": "Autres actions pour ",
  "Quick Preview": "Aperçu rapide", "Student Preview": "Aperçu élève", "Hide Quick Preview": "Masquer l'aperçu rapide",
  "Edit Details": "Modifier les détails", "Needs attention": "À vérifier", "Empty Draft": "Brouillon vide",
  Ready: "Prêt", Incomplete: "Incomplet", "Passing score": "Score de réussite",
  "Exercise readiness": "État de l'exercice",
  "Move To…": "Déplacer vers…", Duplicate: "Dupliquer", "Move to:": "Déplacer vers :", "Destination module": "Module de destination",
  Placement: "Emplacement", "First in module": "Première dans le module", "Last in module": "Dernière dans le module",
  "Before lesson…": "Avant la leçon…", "After lesson…": "Après la leçon…", "Anchor lesson": "Leçon de référence",
  "Select lesson…": "Sélectionner une leçon…", "Confirm Move": "Confirmer le déplacement",
  archived: "archivé", published: "publié", draft: "brouillon", min: "min",
};

function builderText(locale: "en" | "fr", text: string): string {
  return locale === "fr" ? BUILDER_FR[text] ?? text : text;
}

function formatVideoDuration(seconds: number | null): string | null {
  if (!seconds || seconds <= 0) return null;
  const mins = Math.floor(seconds / 60);
  const secs = seconds % 60;
  return `${mins}:${String(secs).padStart(2, "0")}`;
}

function LessonKindThumbnail({ kind, locale }: { kind: EffectiveLessonKind; locale: "en" | "fr" }) {
  const meta = KIND_META[kind] ?? KIND_META.reading;
  const common = {
    viewBox: "0 0 24 24",
    fill: "none",
    stroke: "currentColor",
    strokeWidth: 1.8,
    strokeLinecap: "round" as const,
    strokeLinejoin: "round" as const,
    className: "h-6 w-6",
    "aria-hidden": true as const,
  };

  return (
    <div
      className={`flex h-14 w-14 shrink-0 flex-col items-center justify-center rounded-xl border ${meta.thumbClass}`}
      title={builderText(locale, meta.label)}
    >
      {kind === "video" ? (
        <svg {...common}>
          <rect x="3" y="5" width="18" height="14" rx="2" />
          <path d="m10 9 5 3-5 3z" />
        </svg>
      ) : kind === "resources" ? (
        <svg {...common}>
          <path d="M12 3v12m-5-5 5 5 5-5" />
          <path d="M5 17v4h14v-4" />
        </svg>
      ) : kind === "exercise" ? (
        <svg {...common}>
          <rect x="4" y="3" width="16" height="18" rx="2" />
          <path d="m8 9 2 2 4-4M8 16h8" />
        </svg>
      ) : (
        <svg {...common}>
          <path d="M5 3h10l4 4v14H5z" />
          <path d="M14 3v5h5M8 13h8M8 17h8" />
        </svg>
      )}
    </div>
  );
}

function LessonThumbnail({
  kind,
  url,
  assetId,
  alt,
  centerSlug,
  courseSlug,
  lessonId,
  locale,
}: {
  kind: EffectiveLessonKind;
  url?: string | null;
  assetId?: number | null;
  alt?: string | null;
  centerSlug: string;
  courseSlug: string;
  lessonId: number;
  locale: "en" | "fr";
}) {
  const containerRef = useRef<HTMLDivElement | null>(null);
  const [isNearViewport, setIsNearViewport] = useState(false);
  const [protectedUrl, setProtectedUrl] = useState<string | null>(null);
  const [accessFailed, setAccessFailed] = useState(false);
  const [failedImageUrl, setFailedImageUrl] = useState<string | null>(null);

  const directUrl = useMemo(() => {
    if (!url) return null;
    try {
      const candidate = new URL(url);
      if (
        candidate.protocol === "https:" &&
        candidate.hostname === "i.ytimg.com" &&
        candidate.pathname.startsWith("/vi/")
      ) {
        return candidate.toString();
      }
    } catch {
      return null;
    }
    return null;
  }, [url]);

  useEffect(() => {
    if (directUrl || !assetId) return;
    const element = containerRef.current;
    if (!element || !("IntersectionObserver" in window)) return;

    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setIsNearViewport(true);
          observer.disconnect();
        }
      },
      { rootMargin: "160px" }
    );
    observer.observe(element);
    return () => observer.disconnect();
  }, [assetId, directUrl]);

  useEffect(() => {
    if (!assetId || !isNearViewport || directUrl || protectedUrl || accessFailed) return;

    let cancelled = false;
    getLessonAssetAccess({ centerSlug, courseSlug, lessonId }, assetId)
      .then((access) => {
        if (cancelled) return;
        if (access.type === "stored_asset" && access.asset_type === "image") {
          setProtectedUrl(access.url);
        } else {
          setAccessFailed(true);
        }
      })
      .catch(() => {
        if (!cancelled) setAccessFailed(true);
      });

    return () => {
      cancelled = true;
    };
  }, [accessFailed, assetId, centerSlug, courseSlug, directUrl, isNearViewport, lessonId, protectedUrl]);

  const imageUrl = directUrl ?? protectedUrl;

  return (
    <div ref={containerRef} className="flex h-16 w-28 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-slate-200 bg-slate-50 sm:h-[4.5rem] sm:w-32">
      {imageUrl && failedImageUrl !== imageUrl ? (
        // Protected assets are resolved through the authenticated, short-lived asset access endpoint.
        // eslint-disable-next-line @next/next/no-img-element
        <img
          src={imageUrl}
          alt={alt || builderText(locale, KIND_META[kind].label)}
          loading="lazy"
          onError={() => setFailedImageUrl(imageUrl)}
          className="h-full w-full object-cover"
        />
      ) : (
        <LessonKindThumbnail kind={kind} locale={locale} />
      )}
    </div>
  );
}

export default function CurriculumBuilder({
  centerSlug,
  courseSlug,
  locale,
  modules,
  onRefresh,
  renderLessonPreview,
  openPreviews,
  onTogglePreview,
}: CurriculumBuilderProps) {
  const t = (text: string) => builderText(locale, text);
  const [searchQuery, setSearchQuery] = useState("");
  const [kindFilter, setKindFilter] = useState<"all" | EffectiveLessonKind>("all");
  const [statusFilter, setStatusFilter] = useState<"all" | "draft" | "published" | "archived">("all");
  const [moduleFilter, setModuleFilter] = useState<string>("all");

  // Collapsible state (default expanded)
  const [collapsedModules, setCollapsedModules] = useState<Record<number, boolean>>({});

  const [busyKey, setBusyKey] = useState<string | null>(null);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [refreshWarning, setRefreshWarning] = useState<string | null>(null);
  const [createdLessonNotice, setCreatedLessonNotice] = useState<{ id: number; title: string } | null>(null);

  // Overflow menu state
  const [openMenuLessonId, setOpenMenuLessonId] = useState<number | null>(null);

  // Add Module form
  const [showAddModule, setShowAddModule] = useState(false);
  const [newModuleTitle, setNewModuleTitle] = useState("");
  const [newModuleDescription, setNewModuleDescription] = useState("");

  // Edit Module inline state
  const [editingModuleId, setEditingModuleId] = useState<number | null>(null);
  const [editModuleTitle, setEditModuleTitle] = useState("");
  const [editModuleDescription, setEditModuleDescription] = useState("");

  // Add Lesson inline form per module
  const [addingLessonModuleId, setAddingLessonModuleId] = useState<number | null>(null);
  const [newLessonTitle, setNewLessonTitle] = useState("");
  const [newLessonKind, setNewLessonKind] = useState<CanonicalLessonKind>("reading");
  const [newLessonDescription, setNewLessonDescription] = useState("");
  const [newLessonDuration, setNewLessonDuration] = useState("");

  // Edit Lesson metadata inline
  const [editingLessonId, setEditingLessonId] = useState<number | null>(null);
  const [editLessonTitle, setEditLessonTitle] = useState("");
  const [editLessonDescription, setEditLessonDescription] = useState("");
  const [editLessonKind, setEditLessonKind] = useState<EffectiveLessonKind>("reading");
  const [editLessonDuration, setEditLessonDuration] = useState("");

  // Move Lesson modal/inline selector
  const [movingLessonId, setMovingLessonId] = useState<number | null>(null);
  const [moveTargetModuleId, setMoveTargetModuleId] = useState<string>("");
  const [movePlacement, setMovePlacement] = useState<"first" | "last" | "before" | "after">("last");
  const [moveAnchorLessonId, setMoveAnchorLessonId] = useState<string>("");
  const [assessmentModuleId, setAssessmentModuleId] = useState<number | null>(null);
  const [assessmentByModule, setAssessmentByModule] = useState<Record<number, AdminModuleAssessment | null>>({});
  const [assessmentForm, setAssessmentForm] = useState<AssessmentForm>(emptyAssessmentForm);
  const [assessmentLoading, setAssessmentLoading] = useState(false);
  const [assessmentPreview, setAssessmentPreview] = useState(false);

  useEffect(() => {
    let cancelled = false;
    const timer = window.setTimeout(() => {
      Promise.all(modules.filter((module) => module.status !== "archived").map(async (module) => {
        try { return [module.id, await getAdminModuleAssessment(centerSlug, courseSlug, module.id)] as const; }
        catch { return [module.id, null] as const; }
      })).then((entries) => {
        if (!cancelled) setAssessmentByModule((previous) => ({ ...previous, ...Object.fromEntries(entries) }));
      });
    }, 0);
    return () => { cancelled = true; window.clearTimeout(timer); };
  }, [centerSlug, courseSlug, modules]);

  const hasActiveFilters =
    searchQuery.trim() !== "" ||
    kindFilter !== "all" ||
    statusFilter !== "all" ||
    moduleFilter !== "all";

  const totalLessonCount = useMemo(
    () => modules.reduce((acc, m) => acc + m.lessons.length, 0),
    [modules]
  );

  const filteredModules = useMemo(() => {
    const query = searchQuery.trim().toLowerCase();
    return modules
      .filter((mod) => moduleFilter === "all" || String(mod.id) === moduleFilter)
      .map((mod) => {
        const moduleMatchesQuery = query
          ? `${mod.title} ${mod.description ?? ""}`.toLowerCase().includes(query)
          : false;

        const lessons = mod.lessons.filter((lesson) => {
          if (kindFilter !== "all" && lesson.effective_kind !== kindFilter) return false;
          if (statusFilter !== "all" && lesson.status !== statusFilter) return false;
          if (query) {
            const lessonMatches = `${lesson.title} ${lesson.description ?? ""}`.toLowerCase().includes(query);
            if (!lessonMatches && !moduleMatchesQuery) return false;
          }
          return true;
        });
        return { ...mod, lessons, moduleMatchesQuery };
      })
      .filter((mod) => {
        if (!hasActiveFilters) return true;
        if (mod.lessons.length > 0) return true;
        if (mod.moduleMatchesQuery && kindFilter === "all" && statusFilter === "all") return true;
        return moduleFilter !== "all" && String(mod.id) === moduleFilter;
      });
  }, [modules, moduleFilter, kindFilter, statusFilter, searchQuery, hasActiveFilters]);

  const filteredLessonCount = useMemo(
    () => filteredModules.reduce((acc, m) => acc + m.lessons.length, 0),
    [filteredModules]
  );

  // Separate mutation failure from refresh failure (Phase C 5.7)
  const runAction = async (key: string, fn: () => Promise<void>) => {
    if (busyKey) return;
    setBusyKey(key);
    setErrorMessage(null);
    setRefreshWarning(null);
    try {
      await fn();
    } catch (err: unknown) {
      setErrorMessage(err instanceof Error ? err.message : t("Operation failed. Please try again."));
      setBusyKey(null);
      return;
    }

    try {
      await onRefresh();
    } catch (err: unknown) {
      setRefreshWarning(err instanceof Error ? err.message : "");
    } finally {
      setBusyKey(null);
    }
  };

  const toggleModuleCollapse = (moduleId: number) => {
    setCollapsedModules((prev) => ({ ...prev, [moduleId]: !prev[moduleId] }));
  };

  const expandAllModules = () => setCollapsedModules({});
  const collapseAllModules = () => {
    const next: Record<number, boolean> = {};
    for (const m of modules) next[m.id] = true;
    setCollapsedModules(next);
  };

  const handleCreateModule = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newModuleTitle.trim()) return;
    await runAction("create-module", async () => {
      await createAdminModule(centerSlug, courseSlug, {
        title: newModuleTitle.trim(),
        description: newModuleDescription.trim() || null,
      });
      setNewModuleTitle("");
      setNewModuleDescription("");
      setShowAddModule(false);
    });
  };

  const handleSaveModule = async (moduleId: number) => {
    if (!editModuleTitle.trim()) return;
    await runAction(`save-module-${moduleId}`, async () => {
      await updateAdminModule(centerSlug, courseSlug, moduleId, {
        title: editModuleTitle.trim(),
        description: editModuleDescription.trim() || null,
      });
      setEditingModuleId(null);
    });
  };

  const openAssessmentEditor = async (moduleId: number) => {
    setAssessmentLoading(true);
    setAssessmentModuleId(moduleId);
    setAssessmentPreview(false);
    setErrorMessage(null);
    try {
      const assessment = await getAdminModuleAssessment(centerSlug, courseSlug, moduleId);
      setAssessmentByModule((previous) => ({ ...previous, [moduleId]: assessment }));
      const revision = assessment?.draft_revision ?? assessment?.published_revision;
      setAssessmentForm(revision ? {
        title: revision.title,
        instructions: revision.instructions ?? "",
        passing_score: revision.passing_score,
        max_attempts: revision.max_attempts === null ? "" : String(revision.max_attempts),
        questions: revision.questions.map((question) => ({
          question_type: question.question_type,
          prompt: question.prompt,
          explanation: question.explanation ?? "",
          points: question.points,
          answer_config_json: question.answer_config ? JSON.stringify(question.answer_config, null, 2) : "",
          options: question.options.map((option) => ({ option_text: option.option_text, is_correct: option.is_correct })),
        })),
      } : emptyAssessmentForm());
    } catch (error) {
      setErrorMessage(error instanceof Error ? error.message : t("Operation failed. Please try again."));
      setAssessmentModuleId(null);
    } finally {
      setAssessmentLoading(false);
    }
  };

  const saveAssessmentDraft = async () => {
    if (assessmentModuleId === null) return;
    await runAction(`save-assessment-${assessmentModuleId}`, async () => {
      const questions = assessmentForm.questions.map((question) => ({
        question_type: question.question_type,
        prompt: question.prompt,
        explanation: question.explanation.trim() || null,
        points: Number(question.points),
        answer_config: question.answer_config_json.trim() ? JSON.parse(question.answer_config_json) as Record<string, unknown> : null,
        options: question.options.map((option) => ({ ...option })),
      }));
      const result = await saveAdminModuleAssessment(centerSlug, courseSlug, assessmentModuleId, {
        title: assessmentForm.title.trim(),
        instructions: assessmentForm.instructions.trim() || null,
        passing_score: Number(assessmentForm.passing_score),
        max_attempts: assessmentForm.max_attempts.trim() ? Number(assessmentForm.max_attempts) : null,
        questions,
      });
      setAssessmentByModule((previous) => ({ ...previous, [assessmentModuleId]: result }));
    });
  };

  const handleReorderModule = async (index: number, direction: -1 | 1) => {
    const activeModules = modules.filter((m) => m.status !== "archived");
    const target = index + direction;
    if (target < 0 || target >= activeModules.length) return;
    const ids = activeModules.map((m) => m.id);
    [ids[index], ids[target]] = [ids[target], ids[index]];
    await runAction(`reorder-mod-${index}`, async () => {
      await reorderAdminModules(centerSlug, courseSlug, ids);
    });
  };

  const handleArchiveModule = async (mod: CurriculumModule) => {
    if (!window.confirm(`${t("Archive module ")}"${mod.title}"${t(" and its lessons? Historical revisions and student attempts will be preserved.")}`)) {
      return;
    }
    await runAction(`archive-mod-${mod.id}`, async () => {
      await archiveAdminModule(centerSlug, courseSlug, mod.id);
    });
  };

  const handleCreateLesson = async (e: React.FormEvent, moduleId: number) => {
    e.preventDefault();
    if (!newLessonTitle.trim()) return;
    await runAction(`create-lesson-${moduleId}`, async () => {
      const created = await createAdminLesson(centerSlug, courseSlug, moduleId, {
        title: newLessonTitle.trim(),
        description: newLessonDescription.trim() || null,
        content_type: newLessonKind,
        duration_minutes: newLessonDuration.trim() ? Number(newLessonDuration) : null,
      });
      setCreatedLessonNotice({ id: created.id, title: created.title });
      setNewLessonTitle("");
      setNewLessonDescription("");
      setNewLessonDuration("");
      setAddingLessonModuleId(null);
    });
  };

  const handleSaveLesson = async (lessonId: number) => {
    if (!editLessonTitle.trim()) return;
    await runAction(`save-lesson-${lessonId}`, async () => {
      await updateAdminLesson(centerSlug, courseSlug, lessonId, {
        title: editLessonTitle.trim(),
        description: editLessonDescription.trim() || null,
        content_type: editLessonKind,
        duration_minutes: editLessonDuration.trim() ? Number(editLessonDuration) : null,
      });
      setEditingLessonId(null);
    });
  };

  const handleReorderLesson = async (mod: CurriculumModule, activeIndex: number, direction: -1 | 1) => {
    const activeLessons = mod.lessons.filter((l) => l.status !== "archived");
    const target = activeIndex + direction;
    if (target < 0 || target >= activeLessons.length) return;
    const ids = activeLessons.map((l) => l.id);
    [ids[activeIndex], ids[target]] = [ids[target], ids[activeIndex]];
    await runAction(`reorder-lesson-${mod.id}-${activeIndex}`, async () => {
      await reorderAdminLessons(centerSlug, courseSlug, mod.id, ids);
    });
  };

  const handleMoveLesson = async (lessonId: number) => {
    const targetId = Number(moveTargetModuleId);
    if (!targetId) return;
    await runAction(`move-lesson-${lessonId}`, async () => {
      await moveAdminLesson(centerSlug, courseSlug, lessonId, targetId, {
        placement: movePlacement,
        anchorLessonId:
          (movePlacement === "before" || movePlacement === "after") && moveAnchorLessonId
            ? Number(moveAnchorLessonId)
            : null,
      });
      setMovingLessonId(null);
      setMoveTargetModuleId("");
      setMoveAnchorLessonId("");
      setMovePlacement("last");
    });
  };

  const handleDuplicateLesson = async (lessonId: number) => {
    setOpenMenuLessonId(null);
    await runAction(`dup-lesson-${lessonId}`, async () => {
      await duplicateAdminLesson(centerSlug, courseSlug, lessonId);
    });
  };

  const handleArchiveLesson = async (lesson: CurriculumLesson) => {
    setOpenMenuLessonId(null);
    if (!window.confirm(`${t("Archive lesson ")}"${lesson.title}"${t("? Published history and student attempts will remain intact.")}`)) {
      return;
    }
    await runAction(`archive-lesson-${lesson.id}`, async () => {
      await archiveAdminLesson(centerSlug, courseSlug, lesson.id);
    });
  };

  const handleRestoreLesson = async (lesson: CurriculumLesson) => {
    setOpenMenuLessonId(null);
    await runAction(`restore-lesson-${lesson.id}`, async () => {
      await restoreAdminLesson(centerSlug, courseSlug, lesson.id);
    });
  };

  const activeDestinationModules = modules.filter((m) => m.status !== "archived");

  return (
    <section id="course-content" className="scroll-mt-6 space-y-4">
      {/* Header + Collapse/Expand + Add Module CTA */}
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 className="text-xl font-black text-[#092443]">{t("Curriculum Builder")}</h2>
          <p className="mt-1 text-xs text-slate-500">
            {t("Organize modules and lessons. Open any lesson to edit its specialized content, revisions, or exercises.")}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {modules.length > 0 && (
            <>
              <button
                type="button"
                onClick={expandAllModules}
                className="min-h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 hover:bg-slate-50"
              >
                {t("Expand All")}
              </button>
              <button
                type="button"
                onClick={collapseAllModules}
                className="min-h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 hover:bg-slate-50"
              >
                {t("Collapse All")}
              </button>
            </>
          )}
          <button
            type="button"
            disabled={Boolean(busyKey)}
            onClick={() => setShowAddModule((v) => !v)}
            className="inline-flex min-h-10 items-center rounded-xl bg-[#0e8988] px-4 text-xs font-extrabold text-white shadow-xs transition hover:bg-[#0b7170] disabled:opacity-50"
          >
            {showAddModule ? t("Cancel") : `+ ${t("Add Module")}`}
          </button>
        </div>
      </div>

      {errorMessage && (
        <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-800">
          {errorMessage ? t(errorMessage) : null}
        </div>
      )}

      {refreshWarning && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-900">
          <span>
            {refreshWarning
              ? <>{t("Changes were saved, but the curriculum list could not be refreshed:")} {t(refreshWarning)}</>
              : t("Changes were saved, but the curriculum list could not be refreshed.")}
          </span>
          <button
            type="button"
            onClick={() => void runAction("manual-refresh", async () => undefined)}
            className="rounded-lg border border-amber-400 bg-white px-3 py-1 font-bold text-amber-900 hover:bg-amber-100"
          >
            {t("Refresh Now")}
          </button>
        </div>
      )}

      {createdLessonNotice && (
        <div role="status" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-900">
          <span>
            {t("Lesson ")}<strong>{createdLessonNotice.title}</strong>{t(" created as Draft.")}
          </span>
          <div className="flex items-center gap-2">
            <Link
              href={`/admin/learning/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/lessons/${createdLessonNotice.id}`}
              className="rounded-lg bg-[#0e8988] px-3 py-1.5 font-extrabold text-white"
            >
              {t("Open Lesson Editor →")}
            </Link>
            <button
              type="button"
              onClick={() => setCreatedLessonNotice(null)}
              className="text-xs font-bold text-emerald-800 hover:underline"
            >
              {t("Dismiss")}
            </button>
          </div>
        </div>
      )}

      {/* Add Module Inline Form */}
      {showAddModule && (
        <form
          onSubmit={(e) => void handleCreateModule(e)}
          className="rounded-2xl border border-teal-200 bg-white p-4 shadow-xs space-y-3"
        >
          <h3 className="text-sm font-black text-[#102b4c]">{t("New Module")}</h3>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="text-xs font-semibold text-slate-700">
              {t("Module title")}
              <input
                type="text"
                required
                maxLength={255}
                value={newModuleTitle}
                onChange={(e) => setNewModuleTitle(e.target.value)}
                placeholder={t("e.g. Module 1: Everyday Greetings")}
                className="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500"
              />
            </label>
            <label className="text-xs font-semibold text-slate-700">
              {t("Description (optional)")}
              <input
                type="text"
                maxLength={2000}
                value={newModuleDescription}
                onChange={(e) => setNewModuleDescription(e.target.value)}
                placeholder={t("Brief summary of this module")}
                className="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500"
              />
            </label>
          </div>
          <div className="flex justify-end gap-2">
            <button
              type="button"
              onClick={() => setShowAddModule(false)}
              className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600"
            >
              {t("Cancel")}
            </button>
            <button
              type="submit"
              disabled={Boolean(busyKey) || !newModuleTitle.trim()}
              className="rounded-xl bg-[#0e8988] px-4 py-2 text-xs font-extrabold text-white disabled:opacity-50"
            >
              {busyKey === "create-module" ? t("Creating…") : t("Create Module")}
            </button>
          </div>
        </form>
      )}

      {/* Search & Filters */}
      {modules.length > 0 && (
        <div className="space-y-2 rounded-2xl border border-slate-200 bg-white p-3">
          <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
            <input
              type="search"
              aria-label={t("Search modules and lessons")}
              placeholder={t("Search modules or lessons...")}
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              className="min-h-10 rounded-xl border border-slate-200 px-3 text-xs outline-none focus:border-teal-500"
            />
            <select
              aria-label={t("Filter by lesson type")}
              value={kindFilter}
              onChange={(e) => setKindFilter(e.target.value as "all" | EffectiveLessonKind)}
              className="min-h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-teal-500"
            >
              <option value="all">{t("All lesson types")}</option>
              <option value="video">{t("Video")}</option>
              <option value="reading">{t("Reading")}</option>
              <option value="resources">{t("Resources")}</option>
              <option value="exercise">{t("Exercise")}</option>
              <option value="legacy_mixed">{t("Mixed Content")}</option>
            </select>
            <select
              aria-label={t("Filter by lesson status")}
              value={statusFilter}
              onChange={(e) => setStatusFilter(e.target.value as "all" | "draft" | "published" | "archived")}
              className="min-h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-teal-500"
            >
              <option value="all">{t("All statuses")}</option>
              <option value="published">{t("published")}</option>
              <option value="draft">{t("draft")}</option>
              <option value="archived">{t("archived")}</option>
            </select>
            <select
              aria-label={t("Filter by module")}
              value={moduleFilter}
              onChange={(e) => setModuleFilter(e.target.value)}
              className="min-h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-teal-500"
            >
              <option value="all">{t("All modules")}</option>
              {modules.map((m) => (
                <option key={m.id} value={String(m.id)}>
                  {m.title}
                </option>
              ))}
            </select>
          </div>
          {hasActiveFilters && (
            <div className="flex flex-wrap items-center justify-between gap-2 px-1 text-[11px] text-slate-600">
              <span>
                {t("Showing ")}<strong>{filteredLessonCount}</strong>{t(" of ")}<strong>{totalLessonCount}</strong>{t(" total lessons across ")} {filteredModules.length}{t(" module(s). Reordering is disabled while filtered.")}
              </span>
              <button
                type="button"
                onClick={() => {
                  setSearchQuery("");
                  setKindFilter("all");
                  setStatusFilter("all");
                  setModuleFilter("all");
                }}
                className="font-bold text-[#0e8988] hover:underline"
              >
                Reset filters
              </button>
            </div>
          )}
        </div>
      )}

      {/* Empty States */}
      {modules.length === 0 ? (
        <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
          <h3 className="text-base font-black text-[#102b4c]">{t("No modules in this course yet")}</h3>
          <p className="mt-1 text-xs text-slate-500">
            Start structuring your curriculum by creating the first module.
          </p>
          <button
            type="button"
            onClick={() => setShowAddModule(true)}
            className="mt-4 inline-flex min-h-10 items-center rounded-xl bg-[#0e8988] px-4 text-xs font-extrabold text-white"
          >
            + Create First Module
          </button>
        </div>
      ) : filteredModules.length === 0 ? (
        <div className="rounded-2xl border border-slate-200 bg-white p-8 text-center">
          <p className="text-sm font-bold text-slate-700">{t("No modules or lessons match your current filters.")}</p>
          <button
            type="button"
            onClick={() => {
              setSearchQuery("");
              setKindFilter("all");
              setStatusFilter("all");
              setModuleFilter("all");
            }}
            className="mt-3 rounded-xl border border-slate-200 px-3 py-1.5 text-xs font-bold text-[#0e8988] hover:bg-slate-50"
          >
            Reset filters
          </button>
        </div>
      ) : (
        <div className={`grid gap-6 ${modules.length >= 3 ? "xl:grid-cols-[220px_minmax(0,1fr)]" : ""}`}>
          {/* Desktop Course Index for large courses */}
          {modules.length >= 3 && (
            <aside aria-label={t("Course outline")} className="hidden xl:block">
              <div className="sticky top-6 rounded-2xl border border-slate-200 bg-white p-3.5 shadow-xs">
                <p className="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">
                  Course Index ({modules.length})
                </p>
                <nav className="mt-2.5 space-y-1">
                  {filteredModules.map((m, idx) => (
                    <a
                      key={m.id}
                      href={`#module-${m.id}`}
                      onClick={() => {
                        if (collapsedModules[m.id]) toggleModuleCollapse(m.id);
                      }}
                      className="flex items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 hover:text-[#0e8988]"
                    >
                      <span className="truncate">{idx + 1}. {m.title}</span>
                      <span className="shrink-0 text-[10px] text-slate-400">{m.lessons.length}</span>
                    </a>
                  ))}
                </nav>
              </div>
            </aside>
          )}

          <div className="space-y-4">
            {filteredModules.map((mod) => {
              const activeModules = modules.filter((m) => m.status !== "archived");
              const activeModIndex = activeModules.findIndex((m) => m.id === mod.id);
              const realModIndex = modules.findIndex((m) => m.id === mod.id);
              const isEditingMod = editingModuleId === mod.id;
              const isCollapsed = Boolean(collapsedModules[mod.id]);
              const isModuleArchived = mod.status === "archived";

              return (
                <article
                  key={mod.id}
                  id={`module-${mod.id}`}
                  className="scroll-mt-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs"
                >
                  {/* Module Header */}
                  <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 bg-slate-50/70 p-4 sm:p-5">
                    <div className="flex min-w-0 flex-1 items-start gap-2.5">
                      <button
                        type="button"
                        aria-expanded={!isCollapsed}
                        aria-label={isCollapsed ? `Expand ${mod.title}` : `Collapse ${mod.title}`}
                        onClick={() => toggleModuleCollapse(mod.id)}
                        className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-xs font-bold text-slate-600 hover:bg-slate-100"
                      >
                        {isCollapsed ? "▸" : "▾"}
                      </button>

                      <div className="min-w-0 flex-1">
                        {isEditingMod ? (
                          <div className="space-y-2 max-w-xl">
                            <input
                              type="text"
                              value={editModuleTitle}
                              onChange={(e) => setEditModuleTitle(e.target.value)}
                              className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-bold"
                            />
                            <input
                              type="text"
                              value={editModuleDescription}
                              onChange={(e) => setEditModuleDescription(e.target.value)}
                                placeholder={t("Module description")}
                              className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                            />
                            <div className="flex gap-2">
                              <button
                                type="button"
                                disabled={Boolean(busyKey)}
                                onClick={() => void handleSaveModule(mod.id)}
                                className="rounded-lg bg-[#0e8988] px-3 py-1 text-xs font-bold text-white"
                              >
                                {t("Save")}
                              </button>
                              <button
                                type="button"
                                onClick={() => setEditingModuleId(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-bold text-slate-600"
                              >
                                {t("Cancel")}
                              </button>
                            </div>
                          </div>
                        ) : (
                          <>
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="text-[11px] font-extrabold uppercase tracking-wide text-slate-400">
                                {t("Module ")}{realModIndex + 1}
                              </span>
                              <span className={`inline-flex rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold uppercase ${STATUS_BADGES[mod.status] ?? STATUS_BADGES.draft}`}>
                                {t(mod.status)}
                              </span>
                              <span className="text-[11px] text-slate-500">
                                {mod.published_lesson_count}/{mod.lesson_count}{t(" published")}
                              </span>
                            </div>
                            <h3 className="mt-1 text-base font-black text-[#102b4c]">{mod.title}</h3>
                            {mod.description && (
                              <p className="mt-1 text-xs text-slate-600">{mod.description}</p>
                            )}
                          </>
                        )}
                      </div>
                    </div>

                    {/* Module Actions */}
                    <div className="flex flex-wrap items-center gap-1.5">
                      {!hasActiveFilters && !isModuleArchived && (
                        <>
                          <button
                            type="button"
                            disabled={Boolean(busyKey) || activeModIndex <= 0}
                            onClick={() => void handleReorderModule(activeModIndex, -1)}
                            title={t("Move module up")}
                            aria-label={`${t("Move module ")}${mod.title}${t(" up")}`}
                            className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
                          >
                            ↑
                          </button>
                          <button
                            type="button"
                            disabled={Boolean(busyKey) || activeModIndex >= activeModules.length - 1}
                            onClick={() => void handleReorderModule(activeModIndex, 1)}
                            title={t("Move module down")}
                            aria-label={`${t("Move module ")}${mod.title}${t(" down")}`}
                            className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
                          >
                            ↓
                          </button>
                        </>
                      )}
                      <button
                        type="button"
                        onClick={() => {
                          setEditingModuleId(mod.id);
                          setEditModuleTitle(mod.title);
                          setEditModuleDescription(mod.description ?? "");
                        }}
                        className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-50"
                      >
                        {t("Rename")}
                      </button>
                      {mod.status === "draft" && (
                        <button
                          type="button"
                          disabled={Boolean(busyKey)}
                          onClick={() => void runAction(`pub-mod-${mod.id}`, () => publishAdminModule(centerSlug, courseSlug, mod.id))}
                          className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-bold text-emerald-800"
                        >
                          {t("Publish")}
                        </button>
                      )}
                      {isModuleArchived ? (
                        <button
                          type="button"
                          disabled={Boolean(busyKey)}
                          onClick={() => void runAction(`res-mod-${mod.id}`, () => restoreAdminModule(centerSlug, courseSlug, mod.id))}
                          className="rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-bold text-teal-800"
                        >
                          {t("Restore to Draft")}
                        </button>
                      ) : (
                        <>
                          <button
                            type="button"
                            disabled={Boolean(busyKey)}
                            onClick={() => void handleArchiveModule(mod)}
                            className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-600 hover:border-rose-200 hover:text-rose-700"
                          >
                            {t("Archive")}
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              if (isCollapsed) toggleModuleCollapse(mod.id);
                              setAddingLessonModuleId(addingLessonModuleId === mod.id ? null : mod.id);
                              setNewLessonTitle("");
                              setNewLessonDescription("");
                              setNewLessonDuration("");
                              setNewLessonKind("reading");
                            }}
                            className="rounded-lg bg-[#092443] px-3 py-1.5 text-xs font-extrabold text-white hover:bg-[#123b64]"
                          >
                            + {t("Add Lesson")}
                          </button>
                        </>
                      )}
                    </div>
                  </div>

                  <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 sm:px-5">
                    <div className="flex flex-wrap items-center gap-2 text-xs">
                      <span className="font-bold text-slate-700">{t("Module Final Assessment")}</span>
                      {assessmentByModule[mod.id] ? (
                        <span className={`rounded-full border px-2 py-0.5 text-[10px] font-bold ${STATUS_BADGES[assessmentByModule[mod.id]?.status ?? "draft"]}`}>
                          {t(assessmentByModule[mod.id]?.status ?? "draft")}
                        </span>
                      ) : <span className="text-slate-400">{t("No questions yet.")}</span>}
                      {(assessmentByModule[mod.id]?.draft_revision ?? assessmentByModule[mod.id]?.published_revision) && (
                        <span className="text-[10px] text-slate-500">
                          {assessmentByModule[mod.id]?.published_revision?.questions.length} {t("Question count")} · {t("Passing score")}: {assessmentByModule[mod.id]?.published_revision?.passing_score}%
                        </span>
                      )}
                    </div>
                    <button
                      type="button"
                      disabled={assessmentLoading || isModuleArchived}
                      onClick={() => void openAssessmentEditor(mod.id)}
                      className="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800 disabled:opacity-50"
                    >
                      {assessmentByModule[mod.id] ? t("Edit assessment") : t("Add final assessment")}
                    </button>
                  </div>

                  {!isCollapsed && (
                    <>
                      {/* Add Lesson Inline Form with Visual Type Cards */}
                      {addingLessonModuleId === mod.id && !isModuleArchived && (
                        <form
                          onSubmit={(e) => void handleCreateLesson(e, mod.id)}
                          className="border-b border-teal-100 bg-teal-50/40 p-4 space-y-4"
                        >
                          <h4 className="text-xs font-black uppercase tracking-wide text-teal-900">
                            {t("Add Lesson to ")}{mod.title}
                          </h4>

                          <div role="radiogroup" aria-label={t("Lesson type")} className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            {CREATE_KIND_CARDS.map((card) => {
                              const active = newLessonKind === card.value;
                              return (
                                <button
                                  key={card.value}
                                  type="button"
                                  role="radio"
                                  aria-checked={active}
                                  onClick={() => setNewLessonKind(card.value)}
                                  className={`rounded-xl border p-3 text-left transition ${
                                    active
                                      ? "border-[#0e8988] bg-white ring-1 ring-[#0e8988]"
                                      : "border-slate-200 bg-white/80 hover:border-slate-300"
                                  }`}
                                >
                                  <p className="text-xs font-extrabold text-[#102b4c]">{t(card.label)}</p>
                                  <p className="mt-1 text-[11px] text-slate-500">{t(card.description)}</p>
                                </button>
                              );
                            })}
                          </div>

                          <div className="grid gap-3 sm:grid-cols-3">
                            <label className="text-xs font-semibold text-slate-700 sm:col-span-2">
                              {t("Lesson title")}
                              <input
                                type="text"
                                required
                                maxLength={255}
                                value={newLessonTitle}
                                onChange={(e) => setNewLessonTitle(e.target.value)}
                                placeholder={t("e.g. Present Simple Practice")}
                                className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                              />
                            </label>
                            <label className="text-xs font-semibold text-slate-700">
                              {t("Duration (min, optional)")}
                              <input
                                type="number"
                                min={1}
                                max={1440}
                                value={newLessonDuration}
                                onChange={(e) => setNewLessonDuration(e.target.value)}
                                className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                              />
                            </label>
                            <label className="text-xs font-semibold text-slate-700 sm:col-span-3">
                              {t("Short description (optional)")}
                              <input
                                type="text"
                                maxLength={2000}
                                value={newLessonDescription}
                                onChange={(e) => setNewLessonDescription(e.target.value)}
                                className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                              />
                            </label>
                          </div>
                          <div className="flex justify-end gap-2">
                            <button
                              type="button"
                              onClick={() => setAddingLessonModuleId(null)}
                              className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-bold text-slate-600"
                            >
                              {t("Cancel")}
                            </button>
                            <button
                              type="submit"
                              disabled={Boolean(busyKey) || !newLessonTitle.trim()}
                              className="rounded-lg bg-[#0e8988] px-4 py-1.5 text-xs font-extrabold text-white disabled:opacity-50"
                            >
                              {busyKey === `create-lesson-${mod.id}` ? t("Creating…") : t("Create Lesson")}
                            </button>
                          </div>
                        </form>
                      )}

                      {/* Lessons List */}
                      {mod.lessons.length === 0 ? (
                        <div className="p-6 text-center text-xs text-slate-500">
                          {t("No lessons match in this module.")}{" "}
                          {!isModuleArchived && !hasActiveFilters && (
                            <button
                              type="button"
                              onClick={() => setAddingLessonModuleId(mod.id)}
                              className="font-bold text-[#0e8988] hover:underline"
                            >
                              {t("Add your first lesson")}
                            </button>
                          )}
                        </div>
                      ) : (
                        <div className="divide-y divide-slate-100">
                          {mod.lessons.map((lesson) => {
                            const activeLessons = mod.lessons.filter((l) => l.status !== "archived");
                            const activeLessonIndex = activeLessons.findIndex((l) => l.id === lesson.id);
                            const kind = lesson.effective_kind ?? "reading";
                            const kindMeta = KIND_META[kind] ?? KIND_META.reading;
                            const canChangeLessonKind = lesson.can_change_content_type;
                            const isEditingLesson = editingLessonId === lesson.id;
                            const isMovingLesson = movingLessonId === lesson.id;
                            const isPreviewOpen = Boolean(openPreviews[lesson.id]);
                            const isMenuOpen = openMenuLessonId === lesson.id;
                            const isLessonArchived = lesson.status === "archived";
                            const editorHref = `/admin/learning/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/lessons/${lesson.id}?locale=${locale}`;
                            const studentPreviewHref = `/admin/learning/centers/${encodeURIComponent(centerSlug)}/courses/${encodeURIComponent(courseSlug)}/lessons/${lesson.id}/preview?locale=${locale}`;
                            const videoDur = formatVideoDuration(lesson.summary?.video_duration_seconds ?? null);

                            const moveDestinationLessons =
                              modules.find((m) => String(m.id) === moveTargetModuleId)?.lessons.filter(
                                (l) => l.id !== lesson.id && l.status !== "archived"
                              ) ?? [];

                            return (
                              <div key={lesson.id} className="p-4 sm:px-5">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                  <div className="flex min-w-0 flex-1 items-start gap-3.5">
                                    <LessonThumbnail
                                      kind={kind}
                                      url={lesson.thumbnail_url}
                                      assetId={lesson.thumbnail_asset_id}
                                      alt={lesson.thumbnail_alt}
                                      centerSlug={centerSlug}
                                      courseSlug={courseSlug}
                                      lessonId={lesson.id}
                                      locale={locale}
                                    />

                                    <div className="min-w-0 flex-1">
                                      {isEditingLesson ? (
                                        <div className="space-y-2 max-w-2xl">
                                          <div className="grid gap-2 sm:grid-cols-3">
                                            <input
                                              type="text"
                                              value={editLessonTitle}
                                              onChange={(e) => setEditLessonTitle(e.target.value)}
                                              className="sm:col-span-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-bold"
                                            />
                                            <select
                                              value={editLessonKind}
                                              onChange={(e) => setEditLessonKind(e.target.value as EffectiveLessonKind)}
                                              disabled={!canChangeLessonKind}
                                              className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                            >
                                              <option value="video">{t("Video")}</option>
                                              <option value="reading">{t("Reading")}</option>
                                              <option value="resources">{t("Resources")}</option>
                                              <option value="exercise">{t("Exercise")}</option>
                                              {lesson.effective_kind === "legacy_mixed" && (
                                                <option value="legacy_mixed">{t("Mixed Content")}</option>
                                              )}
                                            </select>
                                          </div>
                                          {!canChangeLessonKind && (
                                            <p className="text-[11px] text-amber-800">
                                              {t("This lesson contains saved content. Its type is locked to protect existing blocks.")}
                                            </p>
                                          )}
                                          <div className="grid gap-2 sm:grid-cols-3">
                                            <input
                                              type="text"
                                              value={editLessonDescription}
                                              onChange={(e) => setEditLessonDescription(e.target.value)}
                                              placeholder={t("Short description")}
                                              className="sm:col-span-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                            />
                                            <input
                                              type="number"
                                              min={1}
                                              max={1440}
                                              value={editLessonDuration}
                                              onChange={(e) => setEditLessonDuration(e.target.value)}
                                              placeholder={t("Duration (min)")}
                                              className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                            />
                                          </div>
                                          <div className="flex gap-2">
                                            <button
                                              type="button"
                                              disabled={Boolean(busyKey)}
                                              onClick={() => void handleSaveLesson(lesson.id)}
                                              className="rounded-lg bg-[#0e8988] px-3 py-1 text-xs font-bold text-white"
                                            >
                                              {t("Save")}
                                            </button>
                                            <button
                                              type="button"
                                              onClick={() => setEditingLessonId(null)}
                                              className="rounded-lg border border-slate-300 px-3 py-1 text-xs font-bold text-slate-600"
                                            >
                                              {t("Cancel")}
                                            </button>
                                          </div>
                                        </div>
                                      ) : (
                                        <>
                                          <div className="flex flex-wrap items-center gap-2">
                                            <span className={`inline-flex rounded-md border px-2 py-0.5 text-xs font-extrabold uppercase ${kindMeta.badgeClass}`}>
                                              {t(kindMeta.label)}
                                            </span>
                                            <span className={`inline-flex rounded-full border px-2 py-0.5 text-xs font-bold uppercase ${STATUS_BADGES[lesson.status] ?? STATUS_BADGES.draft}`}>
                                              {t(lesson.status)}
                                            </span>
                                            {lesson.has_draft_changes && lesson.status === "published" && (
                                              <span className="inline-flex rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-xs font-bold text-indigo-800">
                                                {t("Draft changes")}
                                              </span>
                                            )}
                                            {lesson.duration_minutes ? (
                                              <span className="text-xs font-semibold text-slate-500">
                                                {lesson.duration_minutes} {t("min")}
                                              </span>
                                            ) : null}
                                          </div>
                                          <h4 className="mt-1 text-sm font-bold text-[#102b4c]">{lesson.title}</h4>
                                          {lesson.description && (
                                            <p className="mt-0.5 text-xs text-slate-500 line-clamp-2">{lesson.description}</p>
                                          )}

                                          {/* Type-specific indicators */}
                                          <div className="mt-2 flex flex-wrap gap-2 text-xs text-slate-600">
                                            {kind === "video" && (
                                              <span className="rounded-md bg-indigo-50/70 px-2 py-0.5 font-medium text-indigo-800">
                                                {lesson.summary?.has_video
                                                  ? `${t("Video ready")}${videoDur ? ` (${videoDur})` : ""}`
                                                  : t("No video uploaded yet")}
                                              </span>
                                            )}
                                            {kind === "reading" && (
                                              <span className="rounded-md bg-teal-50/70 px-2 py-0.5 font-medium text-teal-800">
                                                {lesson.summary?.has_reading_content ? t("Reading content ready") : t("Empty reading draft")}
                                              </span>
                                            )}
                                            {kind === "resources" && (
                                              <span className="rounded-md bg-amber-50/70 px-2 py-0.5 font-medium text-amber-800">
                                                {lesson.summary?.resources_count ?? 0} {t("valid resource(s)")}
                                              </span>
                                            )}
                                            {kind === "exercise" && (
                                              <div className="flex flex-wrap items-center gap-2">
                                                <span className="rounded-md bg-emerald-50/70 px-2 py-0.5 font-semibold text-emerald-900">
                                                  {lesson.summary?.question_count ?? 0} {t("question(s)")} · {Number(lesson.summary?.total_points ?? 0).toFixed(2)} {t("Total points")}
                                                </span>
                                                {lesson.summary?.passing_score !== null && lesson.summary?.passing_score !== undefined && (
                                                  <span className="rounded-md bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">
                                                    {t("Passing score")}: {Number(lesson.summary.passing_score).toFixed(0)}%
                                                  </span>
                                                )}
                                                {lesson.summary?.exercise_readiness === "needs_attention" ? (
                                                  <span className="rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 font-semibold text-amber-900">
                                                    {t("Needs attention")}: {t("exercise configuration incomplete")}
                                                  </span>
                                                ) : lesson.summary?.exercise_readiness === "ready" ? (
                                                  <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-900">
                                                    {t("Exercise Ready")}
                                                  </span>
                                                ) : lesson.summary?.exercise_status ? (
                                                  <span className="rounded-md border border-slate-200 bg-white px-2 py-0.5 font-semibold text-slate-700">
                                                    {t(lesson.summary.exercise_status)}
                                                  </span>
                                                ) : null}
                                              </div>
                                            )}
                                            {kind === "legacy_mixed" && (
                                              <span className="rounded-md bg-slate-100 px-2 py-0.5 font-medium text-slate-700">
                                                {lesson.exercises_count} {t("Exercise")} · {lesson.assets_count} {t("Resources")}
                                              </span>
                                            )}
                                            {(lesson.summary?.broken_media_count ?? 0) > 0 && (
                                              <span className="rounded-md bg-rose-50 px-2 py-0.5 font-semibold text-rose-700">
                                                {lesson.summary.broken_media_count} {t("missing/archived asset(s)")}
                                              </span>
                                            )}
                                          </div>
                                        </>
                                      )}
                                    </div>
                                  </div>

                                  {/* Primary Actions + Overflow Menu (Phase C 5.4) */}
                                  <div className="relative flex min-w-0 max-w-full flex-wrap items-center gap-2">
                                    {!hasActiveFilters && !isLessonArchived && (
                                      <>
                                        <button
                                          type="button"
                                          disabled={Boolean(busyKey) || activeLessonIndex <= 0}
                                          onClick={() => void handleReorderLesson(mod, activeLessonIndex, -1)}
                                          title={t("Move lesson up")}
                                          aria-label={`${t("Move lesson ")}${lesson.title}${t(" up")}`}
                                          className="min-h-9 rounded-lg border border-slate-200 px-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
                                        >
                                          ↑
                                        </button>
                                        <button
                                          type="button"
                                          disabled={Boolean(busyKey) || activeLessonIndex >= activeLessons.length - 1}
                                          onClick={() => void handleReorderLesson(mod, activeLessonIndex, 1)}
                                          title={t("Move lesson down")}
                                          aria-label={`${t("Move lesson ")}${lesson.title}${t(" down")}`}
                                          className="min-h-9 rounded-lg border border-slate-200 px-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40"
                                        >
                                          ↓
                                        </button>
                                      </>
                                    )}
                                    <Link
                                      href={editorHref}
                                      className="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-[#0e8988] px-3.5 text-xs font-extrabold text-white hover:bg-[#0b7170] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0e8988]"
                                    >
                                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-4 w-4" aria-hidden="true">
                                        <path d="M4 20h4l11-11a2.1 2.1 0 0 0-4-4L4 16v4Z" />
                                        <path d="m13.5 6.5 4 4" />
                                      </svg>
                                      {t("Open Editor")}
                                    </Link>
                                    <Link
                                      href={studentPreviewHref}
                                      aria-label={`${t("Student Preview")}: ${lesson.title}`}
                                      className="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 text-xs font-bold text-indigo-900 hover:bg-indigo-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
                                    >
                                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="h-4 w-4" aria-hidden="true">
                                        <path d="M2.5 12s3.2-6 9.5-6 9.5 6 9.5 6-3.2 6-9.5 6-9.5-6-9.5-6Z" />
                                        <circle cx="12" cy="12" r="2.5" />
                                      </svg>
                                      {t("Student Preview")}
                                    </Link>
                                    <button
                                      type="button"
                                      aria-expanded={isPreviewOpen}
                                      aria-controls={`lesson-quick-preview-${lesson.id}`}
                                      onClick={() => onTogglePreview(lesson.id)}
                                      className="min-h-11 rounded-lg border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500"
                                    >
                                      {isPreviewOpen ? t("Hide Quick Preview") : t("Quick Preview")}
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => {
                                        setEditingLessonId(lesson.id);
                                        setEditLessonTitle(lesson.title);
                                        setEditLessonDescription(lesson.description ?? "");
                                        setEditLessonKind(lesson.effective_kind);
                                        setEditLessonDuration(lesson.duration_minutes ? String(lesson.duration_minutes) : "");
                                      }}
                                      className="min-h-11 rounded-lg border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500"
                                    >
                                      {t("Edit Details")}
                                    </button>

                                    <button
                                      type="button"
                                      aria-expanded={isMenuOpen}
                                      aria-label={`${t("More actions for ")}${lesson.title}`}
                                      onClick={() => setOpenMenuLessonId(isMenuOpen ? null : lesson.id)}
                                      className="min-h-9 rounded-lg border border-slate-200 px-2.5 text-xs font-bold text-slate-700 hover:bg-slate-50"
                                    >
                                      ⋯
                                    </button>

                                    {isMenuOpen && (
                                      <div className="absolute right-0 top-10 z-20 w-44 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg">
                                        {!isLessonArchived && activeDestinationModules.length > 0 && (
                                          <button
                                            type="button"
                                            onClick={() => {
                                              setOpenMenuLessonId(null);
                                              setMovingLessonId(isMovingLesson ? null : lesson.id);
                                              const defaultDest =
                                                activeDestinationModules.find((m) => m.id !== mod.id) ??
                                                activeDestinationModules[0];
                                              setMoveTargetModuleId(defaultDest ? String(defaultDest.id) : "");
                                              setMovePlacement("last");
                                              setMoveAnchorLessonId("");
                                            }}
                                            className="block w-full rounded-lg px-3 py-2 text-left text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                          >
                                            {t("Move To…")}
                                          </button>
                                        )}
                                        {!isModuleArchived && (
                                          <button
                                            type="button"
                                            disabled={Boolean(busyKey)}
                                            onClick={() => void handleDuplicateLesson(lesson.id)}
                                            className="block w-full rounded-lg px-3 py-2 text-left text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                                          >
                                            {t("Duplicate")}
                                          </button>
                                        )}
                                        {isLessonArchived ? (
                                          !isModuleArchived && (
                                            <button
                                              type="button"
                                              disabled={Boolean(busyKey)}
                                              onClick={() => void handleRestoreLesson(lesson)}
                                              className="block w-full rounded-lg px-3 py-2 text-left text-xs font-semibold text-teal-700 hover:bg-teal-50 disabled:opacity-40"
                                            >
                                              {t("Restore to Draft")}
                                            </button>
                                          )
                                        ) : (
                                          <button
                                            type="button"
                                            disabled={Boolean(busyKey)}
                                            onClick={() => void handleArchiveLesson(lesson)}
                                            className="block w-full rounded-lg px-3 py-2 text-left text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-40"
                                          >
                                            {t("Archive")}
                                          </button>
                                        )}
                                      </div>
                                    )}
                                  </div>
                                </div>

                                {/* Move Lesson Inline Bar with Exact Placement (Phase C 5.5) */}
                                {isMovingLesson && (
                                  <div className="mt-3 flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                                    <span className="text-xs font-bold text-slate-700">{t("Move to:")}</span>
                                    <select
                                      aria-label={t("Destination module")}
                                      value={moveTargetModuleId}
                                      onChange={(e) => {
                                        setMoveTargetModuleId(e.target.value);
                                        setMoveAnchorLessonId("");
                                      }}
                                      className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                    >
                                      {activeDestinationModules.map((m) => (
                                        <option key={m.id} value={String(m.id)}>
                                          {m.title}
                                        </option>
                                      ))}
                                    </select>
                                    <select
                                      aria-label={t("Placement")}
                                      value={movePlacement}
                                      onChange={(e) =>
                                        setMovePlacement(e.target.value as "first" | "last" | "before" | "after")
                                      }
                                      className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                    >
                                      <option value="first">{t("First in module")}</option>
                                      <option value="last">{t("Last in module")}</option>
                                      {moveDestinationLessons.length > 0 && (
                                        <>
                                          <option value="before">{t("Before lesson…")}</option>
                                          <option value="after">{t("After lesson…")}</option>
                                        </>
                                      )}
                                    </select>
                                    {(movePlacement === "before" || movePlacement === "after") && (
                                      <select
                                        aria-label={t("Anchor lesson")}
                                        value={moveAnchorLessonId}
                                        onChange={(e) => setMoveAnchorLessonId(e.target.value)}
                                        className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                      >
                                        <option value="">{t("Select lesson…")}</option>
                                        {moveDestinationLessons.map((l) => (
                                          <option key={l.id} value={String(l.id)}>
                                            {l.title}
                                          </option>
                                        ))}
                                      </select>
                                    )}
                                    <button
                                      type="button"
                                      disabled={
                                        Boolean(busyKey) ||
                                        !moveTargetModuleId ||
                                        ((movePlacement === "before" || movePlacement === "after") && !moveAnchorLessonId)
                                      }
                                      onClick={() => void handleMoveLesson(lesson.id)}
                                      className="rounded-lg bg-[#092443] px-3 py-1.5 text-xs font-bold text-white disabled:opacity-40"
                                    >
                                      {t("Confirm Move")}
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => setMovingLessonId(null)}
                                      className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-600"
                                    >
                                      {t("Cancel")}
                                    </button>
                                  </div>
                                )}

                                {/* On-demand Lesson Preview */}
                                {isPreviewOpen && (
                                  <div id={`lesson-quick-preview-${lesson.id}`} className="mt-3 border-t border-slate-100 pt-3">
                                    {renderLessonPreview(lesson.id)}
                                  </div>
                                )}
                              </div>
                            );
                          })}
                        </div>
                      )}
                    </>
                  )}
                </article>
              );
            })}
          </div>
        </div>
      )}

      {assessmentModuleId !== null && (
        <div className="fixed inset-0 z-[80] flex items-start justify-center overflow-y-auto bg-slate-950/50 p-4 sm:p-8" role="presentation">
          <section role="dialog" aria-modal="true" aria-labelledby="module-assessment-dialog-title" className="my-auto w-full max-w-4xl rounded-2xl bg-white shadow-2xl">
            <header className="flex items-start justify-between gap-4 border-b border-slate-100 p-5">
              <div>
                <h2 id="module-assessment-dialog-title" className="text-lg font-black text-[#102b4c]">{t("Module Final Assessment")}</h2>
                <p className="mt-1 text-xs text-slate-500">{modules.find((module) => module.id === assessmentModuleId)?.title}</p>
              </div>
              <button type="button" onClick={() => setAssessmentModuleId(null)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-slate-600">{t("Cancel")}</button>
            </header>
            <div className="space-y-5 p-5">
              {assessmentLoading ? <p className="text-sm text-slate-500">{t("Loading...")}</p> : assessmentPreview ? (
                <div className="space-y-4">
                  <h3 className="text-base font-black text-[#102b4c]">{t("Assessment preview")}: {assessmentForm.title}</h3>
                  {assessmentForm.instructions && <p className="text-sm text-slate-600">{assessmentForm.instructions}</p>}
                  {assessmentForm.questions.map((question, index) => (
                    <article key={index} className="rounded-xl border border-slate-200 p-4">
                      <p className="text-xs font-bold text-slate-500">{index + 1}. {question.points} {t("Points")}</p>
                      <p className="mt-1 text-sm font-semibold text-[#102b4c]">{question.prompt}</p>
                      {question.options.map((option, optionIndex) => <p key={optionIndex} className="mt-2 rounded-lg bg-slate-50 p-2 text-xs">{option.option_text}</p>)}
                    </article>
                  ))}
                </div>
              ) : (
                <>
                  <div className="grid gap-3 md:grid-cols-2">
                    <label className="text-xs font-semibold text-slate-700">{t("Assessment title")}
                      <input value={assessmentForm.title} onChange={(event) => setAssessmentForm((form) => ({ ...form, title: event.target.value }))} maxLength={255} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3" />
                    </label>
                    <label className="text-xs font-semibold text-slate-700">{t("Passing score (%)")}
                      <input type="number" min={0} max={100} value={assessmentForm.passing_score} onChange={(event) => setAssessmentForm((form) => ({ ...form, passing_score: Number(event.target.value) }))} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3" />
                    </label>
                    <label className="text-xs font-semibold text-slate-700">{t("Max attempts (blank = unlimited)")}
                      <input type="number" min={1} value={assessmentForm.max_attempts} onChange={(event) => setAssessmentForm((form) => ({ ...form, max_attempts: event.target.value }))} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3" />
                    </label>
                    <label className="text-xs font-semibold text-slate-700">{t("Instructions")}
                      <textarea value={assessmentForm.instructions} onChange={(event) => setAssessmentForm((form) => ({ ...form, instructions: event.target.value }))} rows={2} maxLength={10000} className="mt-1 w-full rounded-lg border border-slate-200 p-3" />
                    </label>
                  </div>
                  <div className="space-y-3">
                    <div className="flex items-center justify-between gap-3">
                      <h3 className="text-sm font-black text-[#102b4c]">{assessmentForm.questions.length} {t("Question count")}</h3>
                      <button type="button" onClick={() => setAssessmentForm((form) => ({ ...form, questions: [...form.questions, { question_type: "single_choice", prompt: "", explanation: "", points: 1, answer_config_json: "", options: [{ option_text: "", is_correct: true }, { option_text: "", is_correct: false }] }] }))} className="rounded-lg bg-[#092443] px-3 py-2 text-xs font-bold text-white">+ {t("Add question")}</button>
                    </div>
                    {assessmentForm.questions.length === 0 && <p className="rounded-lg bg-slate-50 p-4 text-xs text-slate-500">{t("No questions yet.")}</p>}
                    {assessmentForm.questions.map((question, index) => (
                      <article key={index} className="space-y-3 rounded-xl border border-slate-200 p-4">
                        <div className="grid gap-3 md:grid-cols-[1fr_180px_100px_auto]">
                          <label className="text-[11px] font-semibold text-slate-600">{t("Question prompt")}
                            <input value={question.prompt} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, prompt: event.target.value } : item) }))} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3 text-xs" />
                          </label>
                          <label className="text-[11px] font-semibold text-slate-600">{t("Question type")}
                            <select value={question.question_type} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, question_type: event.target.value as ModuleAssessmentQuestionType } : item) }))} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 bg-white px-2 text-xs">
                              <option value="single_choice">Single choice</option><option value="true_false">True / false</option><option value="multiple_select">Multiple select</option><option value="short_answer">Short answer</option><option value="fill_in_the_blanks">Fill in the blanks</option>
                            </select>
                          </label>
                          <label className="text-[11px] font-semibold text-slate-600">{t("Points")}
                            <input type="number" min={0.01} step={0.01} value={question.points} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, points: Number(event.target.value) } : item) }))} className="mt-1 min-h-10 w-full rounded-lg border border-slate-200 px-3 text-xs" />
                          </label>
                          <button type="button" onClick={() => setAssessmentForm((form) => ({ ...form, questions: form.questions.filter((_, i) => i !== index) }))} className="self-end rounded-lg border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700">{t("Remove question")}</button>
                        </div>
                        {["single_choice", "true_false", "multiple_select"].includes(question.question_type) ? (
                          <div className="space-y-2">
                            {question.options.map((option, optionIndex) => <div key={optionIndex} className="flex items-center gap-2"><input type="checkbox" aria-label="Correct answer" checked={option.is_correct} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, options: item.options.map((entry, j) => j === optionIndex ? { ...entry, is_correct: event.target.checked } : entry) } : item) }))} /><input value={option.option_text} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, options: item.options.map((entry, j) => j === optionIndex ? { ...entry, option_text: event.target.value } : entry) } : item) }))} placeholder={`Option ${optionIndex + 1}`} className="min-h-9 flex-1 rounded-lg border border-slate-200 px-3 text-xs" /><button type="button" onClick={() => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, options: item.options.filter((_, j) => j !== optionIndex) } : item) }))} className="px-2 text-xs text-rose-700">×</button></div>)}
                            <button type="button" onClick={() => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, options: [...item.options, { option_text: "", is_correct: false }] } : item) }))} className="text-xs font-bold text-[#0e8988]">+ {t("Add option")}</button>
                          </div>
                        ) : (
                          <label className="block text-[11px] font-semibold text-slate-600">{t("Answer key JSON (for text questions)")}
                            <textarea value={question.answer_config_json} onChange={(event) => setAssessmentForm((form) => ({ ...form, questions: form.questions.map((item, i) => i === index ? { ...item, answer_config_json: event.target.value } : item) }))} rows={3} placeholder={'{"accepted_answers":["answer"]}'} className="mt-1 w-full rounded-lg border border-slate-200 p-3 font-mono text-xs" />
                          </label>
                        )}
                      </article>
                    ))}
                  </div>
                </>
              )}
            </div>
            <footer className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 p-5">
              <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => setAssessmentPreview((value) => !value)} className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700">{t("Preview assessment")}</button>
                {assessmentByModule[assessmentModuleId]?.draft_revision && !assessmentPreview && <button type="button" disabled={Boolean(busyKey)} onClick={() => void runAction(`publish-assessment-${assessmentModuleId}`, async () => { const result = await publishAdminModuleAssessment(centerSlug, courseSlug, assessmentModuleId); setAssessmentByModule((previous) => ({ ...previous, [assessmentModuleId]: result })); })} className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">{t("Publish assessment")}</button>}
                {assessmentByModule[assessmentModuleId]?.status !== "archived" && assessmentByModule[assessmentModuleId] && <button type="button" disabled={Boolean(busyKey)} onClick={() => void runAction(`archive-assessment-${assessmentModuleId}`, async () => { await archiveAdminModuleAssessment(centerSlug, courseSlug, assessmentModuleId); const result = await getAdminModuleAssessment(centerSlug, courseSlug, assessmentModuleId); setAssessmentByModule((previous) => ({ ...previous, [assessmentModuleId]: result })); })} className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700">{t("Archive assessment")}</button>}
              </div>
              {!assessmentPreview && <button type="button" disabled={Boolean(busyKey) || !assessmentForm.title.trim() || assessmentForm.questions.length === 0} onClick={() => void saveAssessmentDraft()} className="rounded-lg bg-[#0e8988] px-4 py-2 text-xs font-extrabold text-white disabled:opacity-50">{t("Save assessment draft")}</button>}
            </footer>
          </section>
        </div>
      )}
    </section>
  );
}
