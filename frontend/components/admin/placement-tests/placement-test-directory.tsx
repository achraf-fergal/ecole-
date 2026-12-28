"use client";

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import DashboardLayout from "@/components/dashboard/dashboard-layout";
import { apiGetMe, type AuthUser } from "@/lib/auth";
import { hasCenterRole, resolveActiveCenter } from "@/components/dashboard/dashboard-navigation.mjs";
import { apiGetCenterAdminCourses } from "@/lib/admin";
import {
  listPlacementTests, createPlacementTest, updatePlacementTest, publishPlacementTest,
  getPlacementResults, reviewPlacementResult, assignPlacementTest, getPlacementTest,
  getPlacementLevelTemplates, approvePlacementRevision,
  listPlacementStimuli,
  type PlacementTest, type PlacementResult, type PlacementSkill, type PlacementStimulus, type PlacementTaskType,
} from "@/lib/placement-tests";
import { ExerciseQuestionAuthoring, newAssessmentQuestion } from "@/components/admin/module-assessment/exercise-question-authoring";
import { placementResponsesForTask, placementTasksForSkill, placementTaskMetadata } from "@/lib/placement-assessment-taxonomy";
import type { DraftQuestion } from "@/components/admin/lesson-editor/exercise-builder-types";
import { toDraftQuestion } from "@/components/admin/lesson-editor/exercise-builder-types";
import { hasAuthoredResponseDataBeforeTypeChange, switchDraftQuestionType } from "@/lib/exercise-authoring.mjs";
import type { AdminFullExercise } from "@/lib/admin-learning";
import PlacementTestPreviewButton from "./placement-test-preview";
import PlacementStimulusAuthoring from "./placement-stimulus-authoring";
import PlacementPilotWorkspace from "./placement-pilot-workspace";

const skills: PlacementSkill[] = ["grammar", "vocabulary", "reading", "listening"];
const skillNames: Record<PlacementSkill, string> = { grammar: "Grammar", vocabulary: "Vocabulary", reading: "Reading", listening: "Listening" };
type ScoreBandDraft = { min_score: string; max_score: string; level_template_id: string };
type SkillRequirement = { required: boolean; min_questions: number };
type BlueprintCellDraft = { skill: PlacementSkill; cefr_code: string; task_type: PlacementTaskType; question_type: DraftQuestion["question_type"]; stimulus_policy: "none" | "reading_passage" | "listening_audio"; target_count: string };
type SkillQuestion = DraftQuestion & { assessment_skill?: PlacementSkill; placement_task_type?: PlacementTaskType | null; target_cefr_level_template_id?: number | null; placement_stimulus_id?: number | null };
type BuilderStep = "details" | "skills" | "blueprint";
const taskTypesBySkill: Record<PlacementSkill, PlacementTaskType[]> = {
  grammar: [...placementTasksForSkill("grammar")],
  vocabulary: [...placementTasksForSkill("vocabulary")],
  reading: [...placementTasksForSkill("reading")],
  listening: [...placementTasksForSkill("listening")],
};
const defaultTaskBySkill: Record<PlacementSkill, PlacementTaskType> = {
  grammar: "selected_response",
  vocabulary: "word_in_context",
  reading: "read_and_select",
  listening: "listen_and_select",
};
const taskTypeLabels = Object.fromEntries(
  Object.entries(placementTaskMetadata).map(([task, metadata]) => [task, metadata.label]),
) as Record<PlacementTaskType, string>;
const taskTypeDescriptions = Object.fromEntries(
  Object.entries(placementTaskMetadata).map(([task, metadata]) => [task, metadata.description]),
) as Record<PlacementTaskType, string>;

function errorLines(error: unknown): string[] {
  if (!(error instanceof Error)) return ["The request failed. Please try again."];
  return error.message.split("\n").map(line => line.trim()).filter(Boolean);
}

function confirmPlacementResponseFormatChange(question: DraftQuestion, nextType: DraftQuestion["question_type"]): boolean {
  if (!hasAuthoredResponseDataBeforeTypeChange(question, nextType)) return true;
  const currentLabel = question.question_type.replaceAll("_", " ");
  const nextLabel = nextType.replaceAll("_", " ");
  const reducesMultipleAnswers = question.question_type === "multiple_select" && nextType === "single_choice"
    && ((question as DraftQuestion).options ?? []).filter(option => Boolean(option.is_correct)).length > 1;
  const additionalNote = reducesMultipleAnswers
    ? " Only the first correct option will remain selected in Single choice."
    : "";
  return window.confirm(
    `Change response format from ${currentLabel} to ${nextLabel}? The next saved revision stores only the selected response format. The current answers and settings will not be available after you save and reopen this revision.${additionalNote} Continue?`
  );
}

export default function PlacementTestDirectory({ centerSlug, studentId }: { centerSlug: string; studentId?: number }) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [tests, setTests] = useState<PlacementTest[]>([]);
  const [selected, setSelected] = useState<PlacementTest | null>(null);
  const [isCreating, setIsCreating] = useState(false);
  const [showQuestionValidation, setShowQuestionValidation] = useState(false);
  const [builderStep, setBuilderStep] = useState<BuilderStep>("details");
  const [activeSkill, setActiveSkill] = useState<PlacementSkill>("grammar");
  const [selectedSkillQuestionId, setSelectedSkillQuestionId] = useState<string | null | undefined>(undefined);
  const [questionToFocusId, setQuestionToFocusId] = useState<string | null>(null);
  const [newQuestionTaskBySkill, setNewQuestionTaskBySkill] = useState<Record<PlacementSkill, PlacementTaskType>>(defaultTaskBySkill);
  const [courses, setCourses] = useState<{ language_options: { id: number; name: string; code: string }[]; level_options: { id: number; name: string; code: string }[] }>({ language_options: [], level_options: [] });
  const [levelTemplates, setLevelTemplates] = useState<{ id: number; name: string; code: string }[]>([]);
  const [questions, setQuestions] = useState<DraftQuestion[]>([]);
  const [stimuli, setStimuli] = useState<PlacementStimulus[]>([]);
  const [results, setResults] = useState<PlacementResult[]>([]);
  const [title, setTitle] = useState("");
  const [instructions, setInstructions] = useState("");
  const [languageId, setLanguageId] = useState("");
  const [bands, setBands] = useState<ScoreBandDraft[]>([{ min_score: "", max_score: "", level_template_id: "" }]);
  const [serverApprovalAccepted, setServerApprovalAccepted] = useState(false);
  const [maxAttempts, setMaxAttempts] = useState("1");
  const [studentGrantMaxAttempts, setStudentGrantMaxAttempts] = useState("");
  const [studentGrantStartsAt, setStudentGrantStartsAt] = useState("");
  const [studentGrantEndsAt, setStudentGrantEndsAt] = useState("");
  const [timeLimitMinutes, setTimeLimitMinutes] = useState("60");
  const [availabilityMode, setAvailabilityMode] = useState<"always" | "single_date" | "date_range" | "duration">("always");
  const [availabilityDate, setAvailabilityDate] = useState("");
  const [availabilityStartDate, setAvailabilityStartDate] = useState("");
  const [availabilityEndDate, setAvailabilityEndDate] = useState("");
  const [availabilityStartsAt, setAvailabilityStartsAt] = useState("");
  const [availabilityDurationHours, setAvailabilityDurationHours] = useState("5");
  const [requirements, setRequirements] = useState<Record<string, SkillRequirement>>(() => Object.fromEntries(skills.map(skill => [skill, { required: true, min_questions: 1 }])));
  const [blueprintCells, setBlueprintCells] = useState<BlueprintCellDraft[]>([]);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      setTests(await listPlacementTests(centerSlug));
    } catch (error) { setErrors(errorLines(error)); }
  }, [centerSlug]);

  useEffect(() => {
    let active = true;
    Promise.all([
      apiGetMe(),
      apiGetCenterAdminCourses(centerSlug, { perPage: 100 }),
      getPlacementLevelTemplates(centerSlug),
    ]).then(([currentUser, options, templates]) => {
      if (!active) return;
      setCourses(options);
      setLevelTemplates(templates);
      setUser(currentUser);
    }).catch(error => {
      if (active) setErrors(errorLines(error));
    });
    return () => { active = false; };
  }, [centerSlug]);
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { if (user) void load(); }, [user, load]);

  const center = user ? resolveActiveCenter(user, centerSlug) : null;
  const allowed = Boolean(user && center && hasCenterRole(center, "center_admin"));
  const canReviewBlueprint = Boolean(center && hasCenterRole(center, "assessment_reviewer"));
  const skillCounts = useMemo(() => Object.fromEntries(skills.map(skill => [skill, questions.filter(question => ((question as SkillQuestion).assessment_skill ?? "grammar") === skill).length])), [questions]);
  const activeSkillQuestions = useMemo(() => questions.filter(question => ((question as SkillQuestion).assessment_skill ?? "grammar") === activeSkill), [questions, activeSkill]);
  const blueprintCoverageErrors = skills.flatMap(skill => {
    const requirement = requirements[skill] ?? { required: true, min_questions: 1 };
    const count = skillCounts[skill] ?? 0;
    const messages: string[] = [];
    if (!requirement.required) messages.push(`${skillNames[skill]} must remain a required domain.`);
    if (requirement.min_questions < 1) messages.push(`${skillNames[skill]} needs a positive minimum question count.`);
    if (count < requirement.min_questions) messages.push(`${skillNames[skill]} needs ${requirement.min_questions - count} more question(s) to meet its configured minimum.`);
    return messages;
  });
  const questionClassificationErrors = questions.flatMap((question, index) => {
    const item = question as SkillQuestion;
    const skill = item.assessment_skill ?? "grammar";
    const task = item.placement_task_type;
    if (!task) return [`Question ${index + 1} needs a task classification.`];
    if (!taskTypesBySkill[skill].includes(task)) return [`Question ${index + 1} has a task type that is not valid for ${skillNames[skill]}.`];
    if (!placementResponsesForTask(task).includes(question.question_type)) {
      return [`Question ${index + 1}: response type ${question.question_type.replaceAll("_", " ")} is not compatible with task ${task.replaceAll("_", " ")}.`];
    }
    return [];
  });
  const stimulusReadinessErrors = questions.flatMap((question, index) => {
    const classified = question as SkillQuestion;
    const stimulus = stimuli.find(item => item.id === classified.placement_stimulus_id);
    if (classified.assessment_skill === "reading") {
      const blocks = stimulus?.reading_content?.blocks ?? [];
      const hasValidPassage = stimulus?.kind === "reading_passage" && blocks.length > 0 && blocks.every(block =>
        block.type === "list" ? block.items.length > 0 && block.items.every(item => item.trim().length > 0) : block.text.trim().length > 0
      );
      return hasValidPassage ? [] : [`Reading question ${index + 1} needs a valid shared Reading passage with content.`];
    }
    if (classified.assessment_skill === "listening") {
      const hasActiveAudio = stimulus?.kind === "listening_audio" && stimulus.media_asset?.status === "active";
      return hasActiveAudio ? [] : [`Listening question ${index + 1} needs a shared Listening stimulus with active audio uploaded.`];
    }
    if ((classified.assessment_skill === "grammar" || classified.assessment_skill === "vocabulary") && classified.placement_stimulus_id) {
      return [`${skillNames[classified.assessment_skill]} question ${index + 1} cannot reference a Reading or Listening stimulus.`];
    }
    return [];
  });
  const matchesBlueprintCell = (question: DraftQuestion, cell: BlueprintCellDraft): boolean => {
    const item = question as SkillQuestion;
    const code = levelTemplates.find(level => level.id === item.target_cefr_level_template_id)?.code;
    const stimulus = stimuli.find(entry => entry.id === item.placement_stimulus_id);
    const policy = item.placement_stimulus_id == null ? "none" : stimulus?.kind ?? "missing";
    return item.assessment_skill === cell.skill && code?.toUpperCase() === cell.cefr_code.toUpperCase()
      && item.placement_task_type === cell.task_type && item.question_type === cell.question_type && policy === cell.stimulus_policy;
  };
  const blueprintCellErrors = [
    ...(blueprintCells.length === 0 ? ["Add at least one exact Blueprint v2 distribution cell."] : []),
    ...blueprintCells.flatMap((cell, index) => {
      if (!cell.cefr_code || !cell.target_count || Number(cell.target_count) < 1 || Number(cell.target_count) > 100) return [`Blueprint cell ${index + 1} needs a CEFR code and a positive target count.`];
      const actual = questions.filter(question => matchesBlueprintCell(question, cell)).length;
      return actual === Number(cell.target_count) ? [] : [`Blueprint cell ${index + 1} expects ${cell.target_count} matching question(s), but ${actual} match.`];
    }),
    ...questions.flatMap((question, index) => blueprintCells.some(cell => matchesBlueprintCell(question, cell)) ? [] : [`Question ${index + 1} does not match any Blueprint v2 cell.`]),
  ];
  const generateBlueprintFromQuestions = () => {
    if (questions.length === 0) {
      setErrors(["Add questions before generating the Blueprint distribution."]);
      return;
    }
    const grouped = new Map<string, BlueprintCellDraft>();
    const incomplete: number[] = [];
    questions.forEach((question, index) => {
      const item = question as SkillQuestion;
      const cefrCode = levelTemplates.find(level => level.id === item.target_cefr_level_template_id)?.code;
      const stimulus = item.placement_stimulus_id == null ? null : stimuli.find(entry => entry.id === item.placement_stimulus_id);
      const stimulusPolicy: BlueprintCellDraft["stimulus_policy"] | null = item.placement_stimulus_id == null
        ? "none"
        : stimulus?.kind === "reading_passage" || stimulus?.kind === "listening_audio" ? stimulus.kind : null;
      if (!item.assessment_skill || !item.placement_task_type || !cefrCode || !stimulusPolicy) {
        incomplete.push(index + 1);
        return;
      }
      const key = [item.assessment_skill, cefrCode.toUpperCase(), item.placement_task_type, question.question_type, stimulusPolicy].join("|");
      const existing = grouped.get(key);
      if (existing) {
        existing.target_count = String(Number(existing.target_count) + 1);
      } else {
        grouped.set(key, {
          skill: item.assessment_skill,
          cefr_code: cefrCode.toUpperCase(),
          task_type: item.placement_task_type,
          question_type: question.question_type,
          stimulus_policy: stimulusPolicy,
          target_count: "1",
        });
      }
    });
    if (incomplete.length > 0) {
      setErrors(["Complete the task type, CEFR target and valid shared material for question(s) " + incomplete.join(", ") + " before generating the Blueprint."]);
      return;
    }
    const ordered = Array.from(grouped.values()).sort((left, right) => {
      const skillOrder = skills.indexOf(left.skill) - skills.indexOf(right.skill);
      if (skillOrder !== 0) return skillOrder;
      const levelOrder = levelTemplates.findIndex(level => level.code.toUpperCase() === left.cefr_code)
        - levelTemplates.findIndex(level => level.code.toUpperCase() === right.cefr_code);
      if (levelOrder !== 0) return levelOrder;
      return left.task_type.localeCompare(right.task_type) || left.question_type.localeCompare(right.question_type);
    });
    setBlueprintCells(ordered);
    setErrors([]);
    setServerApprovalAccepted(false);
    setNotice("Generated " + ordered.length + " Blueprint cell(s) from " + questions.length + " authored question(s). Review the exact counts and adjust the distribution before approval.");
  };

  const bandErrors = useMemo(() => {
    const complete = bands.map((band, index) => ({ band, index })).filter(({ band }) => band.min_score !== "" || band.max_score !== "" || band.level_template_id !== "");
    const issues: string[] = [];
    complete.forEach(({ band, index }) => {
      const min = Number(band.min_score); const max = Number(band.max_score);
      if (band.min_score === "" || band.max_score === "" || band.level_template_id === "") issues.push(`Score band ${index + 1} is incomplete.`);
      else if (!Number.isFinite(min) || !Number.isFinite(max) || min < 0 || max > 100 || min > max) issues.push(`Score band ${index + 1} needs a valid range from 0 to 100 with minimum no greater than maximum.`);
    });
    const sorted = complete.filter(({ band }) => band.min_score !== "" && band.max_score !== "").map(({ band }) => ({ min: Number(band.min_score), max: Number(band.max_score), bandIndex: bands.indexOf(band) + 1 })).sort((a, b) => a.min - b.min);
    for (let i = 1; i < sorted.length; i += 1) if (sorted[i].min <= sorted[i - 1].max) issues.push(`Score bands ${sorted[i - 1].bandIndex} and ${sorted[i].bandIndex} overlap.`);
    return issues;
  }, [bands]);
  const readinessIssues = [
    ...(!title.trim() ? ["Add a test title."] : []),
    ...(!languageId ? ["Choose a language."] : []),
    ...(!questions.length ? ["Add at least one question."] : []),
    ...skills.filter(skill => (skillCounts[skill] ?? 0) < 1).map(skill => `Add at least one ${skillNames[skill]} question to cover the required domain.`),
    ...blueprintCoverageErrors,
    ...questionClassificationErrors,
    ...blueprintCellErrors,
    ...questions.flatMap((question, index) => (question as SkillQuestion).target_cefr_level_template_id
      ? []
      : [`Question ${index + 1} needs an explicit CEFR target before review and publication.`]),
    ...stimulusReadinessErrors,
    ...(bands.every(band => !band.min_score && !band.max_score && !band.level_template_id) ? ["Add the approved score bands."] : []),
    ...bandErrors,
  ];
  const publishReady = readinessIssues.length === 0 && serverApprovalAccepted;

  const clearEditor = () => {
    setSelected(null); setIsCreating(false); setShowQuestionValidation(false); setQuestionToFocusId(null); setBuilderStep("details"); setActiveSkill("grammar"); setSelectedSkillQuestionId(undefined); setTitle(""); setInstructions(""); setLanguageId(""); setMaxAttempts("1");
    setTimeLimitMinutes("60"); setAvailabilityMode("always"); setAvailabilityDate("");
    setAvailabilityStartDate(""); setAvailabilityEndDate(""); setAvailabilityStartsAt(""); setAvailabilityDurationHours("5");
    setServerApprovalAccepted(false); setRequirements({}); setBlueprintCells([]); setNewQuestionTaskBySkill(defaultTaskBySkill);
    setBands([{ min_score: "", max_score: "", level_template_id: "" }]); setQuestions([]); setStimuli([]); setResults([]); setErrors([]); setNotice("");
  };

  const begin = async (test: PlacementTest) => {
    setIsCreating(false); setShowQuestionValidation(false); setQuestionToFocusId(null); setSelected(test); setBuilderStep("skills"); setActiveSkill("grammar"); setSelectedSkillQuestionId(undefined); setTitle(test.title); setErrors([]); setNotice("Loading test details…");
    try {
      const [full, resultList, stimulusList] = await Promise.all([getPlacementTest(centerSlug, test.id), getPlacementResults(centerSlug, test.id), listPlacementStimuli(centerSlug, test.id)]);
      setSelected(full); setTitle(full.title); setInstructions(full.instructions ?? ""); setLanguageId(String(full.language_id));
      setServerApprovalAccepted(Boolean(full.draft_revision?.approved_at));
      setMaxAttempts(String(full.max_attempts));
      setTimeLimitMinutes(String(full.time_limit_minutes ?? 60));
      setAvailabilityMode(full.availability_mode ?? 'always');
      setAvailabilityDate(full.availability_date ?? '');
      setAvailabilityStartDate(full.availability_start_date ?? '');
      setAvailabilityEndDate(full.availability_end_date ?? '');
      setAvailabilityStartsAt(full.availability_starts_at ?? '');
      setAvailabilityDurationHours(String(Math.max(1, Math.ceil((full.availability_duration_minutes ?? 300) / 60))));
      setRequirements(Object.fromEntries(skills.map(skill => [skill, { required: true, min_questions: Math.max(1, Number(full.blueprint?.skills?.[skill]?.min_questions) || 1) }])));
      setBlueprintCells((full.blueprint?.cells ?? []).map(cell => ({ ...cell, target_count: String(cell.target_count) })));
      setBands((full.scoring_rules?.bands ?? []).map(band => ({ min_score: String(band.min_score), max_score: String(band.max_score), level_template_id: String(band.level_template_id) })));
      const taskDefaults = { ...defaultTaskBySkill };
      (full.questions ?? []).forEach(question => {
        const skill = question.assessment_skill;
        const task = question.placement_task_type;
        if (skill && task && taskTypesBySkill[skill].includes(task)) taskDefaults[skill] = task;
      });
      setNewQuestionTaskBySkill(taskDefaults);
      setQuestions((full.questions ?? []).map((question, index) => Object.assign(toDraftQuestion({
        id: question.id, prompt: question.prompt, question_type: question.question_type,
        answer_config: question.answer_config ?? null, explanation: question.explanation ?? null,
        points: question.points ?? 1, sort_order: question.sort_order ?? index,
        options: question.options.map((option, optionIndex) => ({ id: option.id, option_text: option.option_text, is_correct: option.is_correct ?? false, sort_order: option.sort_order ?? optionIndex })),
      } as AdminFullExercise["questions"][number]), { assessment_skill: question.assessment_skill, placement_task_type: question.placement_task_type ?? null, target_cefr_level_template_id: question.target_cefr_level_template_id ?? null, placement_stimulus_id: question.placement_stimulus_id ?? null })));
      setStimuli(stimulusList); setResults(resultList); setNotice("");
    } catch (error) { setErrors(errorLines(error)); setNotice(""); }
  };

  const payload = () => ({
    title: title.trim(), language_id: Number(languageId), instructions,
    max_attempts: Number(maxAttempts),
    time_limit_minutes: Number(timeLimitMinutes),
    availability_mode: availabilityMode,
    availability_date: availabilityMode === 'single_date' ? availabilityDate : null,
    availability_start_date: availabilityMode === 'date_range' ? availabilityStartDate : null,
    availability_end_date: availabilityMode === 'date_range' ? availabilityEndDate : null,
    availability_starts_at: availabilityMode === 'duration' ? availabilityStartsAt : null,
    availability_duration_minutes: availabilityMode === 'duration' ? Number(availabilityDurationHours) * 60 : null,
    scoring_rules: { bands: bands.filter(band => band.min_score !== "" && band.max_score !== "" && band.level_template_id !== "").map(band => ({ min_score: Number(band.min_score), max_score: Number(band.max_score), level_template_id: Number(band.level_template_id) })) },
    blueprint: { version: 2, skills: Object.fromEntries(skills.map(skill => [skill, { required: true, min_questions: requirements[skill]?.min_questions ?? 1 }])), cells: blueprintCells.filter(cell => cell.cefr_code && cell.target_count.trim() !== "").map(cell => ({ ...cell, target_count: Number(cell.target_count) })) },
    questions: questions.map((question, index) => {
      const skillQuestion = question as SkillQuestion;
      return {
        ...(question.id ? { id: question.id } : {}), prompt: question.prompt, question_type: question.question_type,
        assessment_skill: skillQuestion.assessment_skill ?? "grammar", placement_task_type: skillQuestion.placement_task_type ?? null, answer_config: question.answer_config,
        placement_stimulus_id: skillQuestion.placement_stimulus_id ?? null,
        target_cefr_level_template_id: skillQuestion.target_cefr_level_template_id ?? null,
        explanation: question.explanation, points: question.points ?? 1, sort_order: index,
        options: question.options.map((option, order) => ({ ...(option.id ? { id: option.id } : {}), option_text: option.option_text, is_correct: option.is_correct, sort_order: order })),
      };
    }),
  });

  const addPlacementQuestion = (stimulusId: number | null = null) => {
    const task = newQuestionTaskBySkill[activeSkill];
    const responseType = placementResponsesForTask(task)[0] ?? "single_choice";
    const draft = newAssessmentQuestion(responseType);
    const question = Object.assign({}, draft, {
      assessment_skill: activeSkill,
      placement_task_type: task,
      target_cefr_level_template_id: null,
      placement_stimulus_id: stimulusId,
    });
    setQuestions(previous => {
      const combined = [...previous, question];
      return skills.flatMap(skill => combined.filter(entry => ((entry as SkillQuestion).assessment_skill ?? "grammar") === skill))
        .map((entry, sort_order) => ({ ...entry, sort_order }));
    });
    setServerApprovalAccepted(false);
    return question.clientId;
  };

  const updateQuestionMetadata = (index: number, patch: Partial<SkillQuestion>) => {
    const currentQuestion = questions[index];
    const nextTask = patch.placement_task_type;
    if (currentQuestion && nextTask && !placementResponsesForTask(nextTask).includes(currentQuestion.question_type)) {
      const nextResponse = placementResponsesForTask(nextTask)[0];
      if (nextResponse && !confirmPlacementResponseFormatChange(currentQuestion, nextResponse)) return;
    }
    setQuestions(previous => previous.map((question, questionIndex) => {
      if (questionIndex !== index) return question;
      const nextTask = patch.placement_task_type;
      if (nextTask && !placementResponsesForTask(nextTask).includes(question.question_type)) {
        const nextResponse = placementResponsesForTask(nextTask)[0];
        if (nextResponse) {
          const current = question as SkillQuestion;
          const changed = switchDraftQuestionType(question, nextResponse);
          return Object.assign({}, changed, {
            assessment_skill: current.assessment_skill ?? activeSkill,
            placement_task_type: nextTask,
            target_cefr_level_template_id: current.target_cefr_level_template_id ?? null,
            placement_stimulus_id: current.placement_stimulus_id ?? null,
          });
        }
      }
      return Object.assign({}, question, patch);
    }));
    setServerApprovalAccepted(false);
  };


  const renderQuestionMetadata = (question: DraftQuestion, index: number) => {
    const globalIndex = questions.findIndex(entry => entry.clientId === question.clientId);
    if (globalIndex < 0) return null;
    const item = question as SkillQuestion;
    const skill = item.assessment_skill ?? activeSkill;
    const skillTasks = taskTypesBySkill[skill];
    const task = item.placement_task_type && skillTasks.includes(item.placement_task_type)
      ? item.placement_task_type
      : newQuestionTaskBySkill[skill];
    const allowedStimulusKind = skill === "reading" ? "reading_passage" : skill === "listening" ? "listening_audio" : null;
    const allowedStimuli = allowedStimulusKind ? stimuli.filter(stimulus => stimulus.kind === allowedStimulusKind) : [];

    return <section aria-label={`Question ${index + 1} assessment classification`} className="space-y-3 rounded-lg border border-teal-200 bg-teal-50/50 p-3">
      <div>
        <h3 className="text-sm font-black text-[#102b4c]">{skillNames[skill]} question settings</h3>
        <p className="mt-1 text-xs text-slate-600">Choose the task first. Its compatible response formats appear next; then set the CEFR target{allowedStimulusKind ? " and attach the shared material" : ""}.</p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">        <label className="block text-xs font-semibold">Task for this question
          <select aria-label={`Question ${index + 1} task type`} value={task} disabled={busy} onChange={event => updateQuestionMetadata(globalIndex, { placement_task_type: event.target.value as PlacementTaskType })} className="mt-1 min-h-10 w-full rounded border bg-white px-2">
            {skillTasks.map(option => <option key={option} value={option}>{taskTypeLabels[option]}</option>)}
          </select>
        </label>
        <label className="block text-xs font-semibold">Target CEFR
          <select aria-label={`Question ${index + 1} CEFR target`} value={item.target_cefr_level_template_id ?? ""} disabled={busy} onChange={event => updateQuestionMetadata(globalIndex, { target_cefr_level_template_id: event.target.value ? Number(event.target.value) : null })} className="mt-1 min-h-10 w-full rounded border bg-white px-2">
            <option value="">Select CEFR target</option>
            {levelTemplates.map(level => <option key={level.id} value={level.id}>{level.code}</option>)}
          </select>
        </label>
        {allowedStimulusKind && <label className="block text-xs font-semibold">{skill === "reading" ? "Passage for this question" : "Audio for this question"}
          <select aria-label={`Question ${index + 1} shared stimulus`} value={item.placement_stimulus_id ?? ""} disabled={busy} onChange={event => updateQuestionMetadata(globalIndex, { placement_stimulus_id: event.target.value ? Number(event.target.value) : null })} className="mt-1 min-h-10 w-full rounded border bg-white px-2">
            <option value="">{skill === "reading" ? "Select reading passage" : "Select listening audio"}</option>
            {allowedStimuli.map(stimulus => <option key={stimulus.id} value={stimulus.id}>{stimulus.title}</option>)}
          </select>
          <span className="mt-1 block text-[11px] font-normal leading-4 text-slate-600">Several questions can use the same {skill === "reading" ? "passage" : "audio clip"}. Add a separate {skill === "reading" ? "passage" : "audio clip"} above when a different set of questions needs its own material.</span>
        </label>}
      </div>
    </section>;
  };

  const save = async (nextStep?: BuilderStep) => {
    const isFirstSave = !selected;
    setShowQuestionValidation(builderStep === "skills" || builderStep === "blueprint");
    setBusy(true); setErrors([]); setNotice("");
    try {
      const saved = selected ? await updatePlacementTest(centerSlug, selected.id, payload()) : await createPlacementTest(centerSlug, payload());
      setSelected(saved); setIsCreating(false);
      if (isFirstSave) setBuilderStep("skills");
      else if (nextStep) setBuilderStep(nextStep);
      setServerApprovalAccepted(Boolean(saved.draft_revision?.approved_at));
      setNotice("Draft saved. Publication readiness is confirmed by the server after validating the blueprint and questions.");
      await load();
    } catch (error) { setErrors(errorLines(error)); }
    finally { setBusy(false); }
  };

  const publish = async () => {
    if (!selected) return;
    setShowQuestionValidation(true);
    setBusy(true); setErrors([]); setNotice("");
    try {
      const updated = await publishPlacementTest(centerSlug, selected.id);
      setSelected(updated); setServerApprovalAccepted(Boolean(updated.draft_revision?.approved_at));
      setNotice("Placement test published successfully."); await load();
    } catch (error) { setErrors(errorLines(error)); }
    finally { setBusy(false); }
  };

  const approveDraft = async () => {
    if (!selected?.draft_revision) return;
    setBusy(true); setErrors([]);
    try {
      await approvePlacementRevision(centerSlug, selected.id, selected.draft_revision.id);
      const refreshed = await getPlacementTest(centerSlug, selected.id);
      setSelected(refreshed); setServerApprovalAccepted(Boolean(refreshed.draft_revision?.approved_at));
      setNotice("This exact draft revision was approved by the assessment reviewer.");
    } catch (error) { setErrors(errorLines(error)); }
    finally { setBusy(false); }
  };

  if (!user) return <div className="p-8" aria-live="polite">Loading…</div>;
  if (!allowed) return <main className="p-8">Center administrator access required.</main>;

  return <DashboardLayout user={user} activeCenterSlug={centerSlug}><div className="mx-auto w-full min-w-0 max-w-7xl space-y-6 p-4 sm:p-8">
    <header className="flex flex-wrap items-end justify-between gap-3"><div><p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Assessment</p><h1 className="mt-1 text-3xl font-black text-[#102b4c]">Placement tests</h1><p className="mt-2 text-sm text-slate-600">Create diagnostic assessments for existing students.</p><Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/placement-item-bank`} className="mt-2 inline-flex rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold text-slate-700">Open shared item bank →</Link></div>{!studentId && !selected && !isCreating && <button onClick={() => { clearEditor(); setIsCreating(true); }} className="min-h-11 rounded-lg bg-[#092443] px-4 font-bold text-white">Create test</button>}</header>
    {errors.length > 0 && <section role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-rose-900"><h2 className="font-black">Please review these issues</h2><ul className="mt-2 list-inside list-disc space-y-1 text-sm">{errors.map((message, index) => <li key={`${index}-${message}`}>{message}</li>)}</ul></section>}
    {notice && <p role="status" className="rounded-xl bg-teal-50 p-4 text-sm text-teal-900">{notice}</p>}

    {studentId && <section className="rounded-2xl border bg-white p-5">
      <h2 className="text-lg font-black">Grant exam access to student #{studentId}</h2>
      <p className="mt-1 text-sm text-slate-600">Set the number of attempts and the exact access window in centre time. No schedule is assumed.</p>
      <div className="mt-4 grid gap-3 sm:grid-cols-3">
        <label className="text-sm font-semibold">Maximum attempts
          <input aria-label="Student maximum attempts" type="number" min="1" max="20" required value={studentGrantMaxAttempts} onChange={event => setStudentGrantMaxAttempts(event.target.value)} placeholder="Enter attempts" className="mt-1 min-h-11 w-full rounded-lg border px-3" />
        </label>
        <label className="text-sm font-semibold">Access starts at
          <input aria-label="Student access starts at" type="datetime-local" required value={studentGrantStartsAt} onChange={event => setStudentGrantStartsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border px-3" />
        </label>
        <label className="text-sm font-semibold">Access ends at
          <input aria-label="Student access ends at" type="datetime-local" required min={studentGrantStartsAt || undefined} value={studentGrantEndsAt} onChange={event => setStudentGrantEndsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border px-3" />
        </label>
      </div>
      <div className="mt-3 flex flex-wrap gap-2">{tests.filter(test => test.status === "published").map(test => <button key={test.id} disabled={busy || !studentGrantMaxAttempts || !studentGrantStartsAt || !studentGrantEndsAt} onClick={async () => { try {
        await assignPlacementTest(centerSlug, test.id, studentId, {
          max_attempts: Number(studentGrantMaxAttempts),
          access_starts_at: studentGrantStartsAt,
          access_ends_at: studentGrantEndsAt,
        });
        setStudentGrantMaxAttempts("");
        setStudentGrantStartsAt("");
        setStudentGrantEndsAt("");
        setNotice(`${test.title} access granted.`);
      } catch (error) { setErrors(errorLines(error)); } }} className="rounded-lg border px-4 py-2 text-sm font-bold">Grant access to {test.title}</button>)}</div>
      {tests.every(test => test.status !== "published") && <p className="mt-2 text-sm text-slate-500">Publish a test before it can be assigned.</p>}
    </section>}

    {!studentId && !selected && !isCreating && (tests.length > 0 ? <div className="grid gap-3 md:grid-cols-2">{tests.map(test => <article key={test.id} className="rounded-2xl border bg-white p-4 transition hover:border-teal-400 hover:shadow-sm">
        <button type="button" onClick={() => void begin(test)} className="w-full rounded-xl p-1 text-start">
          <div className="flex justify-between gap-3"><span className="font-black text-[#102b4c]">{test.title}</span><span className="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold">{test.status}</span></div>
          <p className="mt-2 text-sm text-slate-600">{test.language?.name ?? "Language " + test.language_id} · Blueprint v{test.blueprint_version} · {test.blueprint_approved ? "Approval attested" : "Approval not recorded"}</p>
        </button>
        {test.status === "published" && <Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/placement-tests/${test.id}/assignments`} className="mt-3 inline-flex min-h-10 items-center rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-sm font-bold text-teal-900">Manage student access →</Link>}
      </article>)}</div> : <section className="rounded-2xl border border-dashed bg-white px-6 py-12 text-center"><h2 className="text-lg font-black text-[#102b4c]">No placement tests yet</h2><p className="mt-2 text-sm text-slate-600">Create the first diagnostic test for this centre.</p><button onClick={() => { clearEditor(); setIsCreating(true); }} className="mt-4 min-h-11 rounded-lg bg-[#092443] px-4 font-bold text-white">Create first test</button></section>)}

    {!studentId && (selected || isCreating) && <><button onClick={clearEditor} className="text-sm font-bold text-teal-800 underline">← Test directory</button><div className="grid min-w-0 grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_300px]">
      <section className="min-w-0 space-y-6 rounded-2xl border bg-white p-5 sm:p-7">

        <div>
          <p className="text-xs font-bold uppercase tracking-widest text-teal-800">Placement test builder</p>
          <h2 className="mt-1 text-xl font-black text-[#102b4c]">{builderStep === "details" ? (selected ? "Test details & placement outcome" : "New placement test") : builderStep === "skills" ? "Build skill content" : "Blueprint & placement outcome"}</h2>
          <p className="mt-1 text-sm text-slate-600">{builderStep === "details" ? "Set the test identity, learner instructions and score bands. Score bands are required to create the draft; skill-specific questions come next." : builderStep === "skills" ? "Select a required skill first. The question editor and supporting materials adapt to that skill." : "Define exact skill coverage, CEFR distribution and placement score bands before independent review."}</p>
        </div>
        {selected && <nav aria-label="Test builder steps" className="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-2">
          <button type="button" aria-current={builderStep === "details" ? "step" : undefined} onClick={() => setBuilderStep("details")} className={`min-h-11 rounded-lg px-2 text-xs font-bold ${builderStep === "details" ? "bg-[#092443] text-white" : "border bg-white text-slate-700"}`}>1. Details</button>
          <button type="button" aria-current={builderStep === "skills" ? "step" : undefined} onClick={() => setBuilderStep("skills")} className={`min-h-11 rounded-lg px-2 text-xs font-bold ${builderStep === "skills" ? "bg-[#092443] text-white" : "border bg-white text-slate-700"}`}>2. Skills & questions</button>
          <button type="button" aria-label="Blueprint & placement outcome" aria-current={builderStep === "blueprint" ? "step" : undefined} onClick={() => setBuilderStep("blueprint")} className={`min-h-11 rounded-lg px-2 text-xs font-bold ${builderStep === "blueprint" ? "bg-[#092443] text-white" : "border bg-white text-slate-700"}`}>3. Blueprint</button>
        </nav>}

        {builderStep === "details" && <>
          <section aria-labelledby="placement-details-heading" className="space-y-4">
            <h3 id="placement-details-heading" className="font-black text-[#102b4c]">Test definition</h3>
            <div className="grid gap-4 md:grid-cols-2">
              <label className="block text-sm font-bold">Title<input value={title} onChange={event => setTitle(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border p-3" /></label>
              <label className="block text-sm font-bold">Language<select value={languageId} onChange={event => setLanguageId(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border p-3"><option value="">Select language</option>{courses.language_options.map(language => <option key={language.id} value={language.id}>{language.name} ({language.code})</option>)}</select></label>
            </div>
            <label className="block text-sm font-bold">Student instructions<textarea rows={4} value={instructions} onChange={event => setInstructions(event.target.value)} placeholder="Write clear instructions for students…" className="mt-1 w-full rounded-lg border p-3 font-normal leading-6" /><span className="mt-1 block text-xs font-normal text-slate-500">These instructions are shown before the student starts and in the preview.</span></label>
            <section aria-label="Exam delivery settings" className="space-y-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
              <h4 className="font-black text-[#102b4c]">Exam delivery settings</h4>
              <div className="grid gap-4 md:grid-cols-2">
                <label className="block text-sm font-bold">Time limit per attempt (minutes)
                  <input aria-label="Time limit per attempt (minutes)" type="number" min="1" max="1440" value={timeLimitMinutes} onChange={event => setTimeLimitMinutes(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  <span className="mt-1 block text-xs font-normal text-slate-500">The countdown starts when a student begins an attempt.</span>
                </label>
                <div className="space-y-2 text-sm">
                  <label className="flex min-h-11 items-center gap-2 font-bold">
                    <input type="checkbox" checked={Number(maxAttempts) > 1} onChange={event => setMaxAttempts(event.target.checked ? "2" : "1")} />
                    Allow students to retake the exam
                  </label>
                  {Number(maxAttempts) > 1 && <label className="block font-bold">Number of retakes after the first attempt
                    <input aria-label="Number of retakes after the first attempt" type="number" min="1" max="19" value={String(Number(maxAttempts) - 1)} onChange={event => {
                      const retries = Math.min(19, Math.max(1, Number(event.target.value) || 1));
                      setMaxAttempts(String(retries + 1));
                    }} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  </label>}
                  <p className="text-xs font-normal text-slate-500">The first attempt is not a retake. Disabling retakes means one attempt in total.</p>
                </div>
              </div>
              <div className="space-y-3 border-t border-slate-200 pt-4">
                <label className="block text-sm font-bold">Exam availability
                  <select value={availabilityMode} onChange={event => setAvailabilityMode(event.target.value as typeof availabilityMode)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3">
                    <option value="always">No scheduled window</option>
                    <option value="single_date">One calendar date</option>
                    <option value="date_range">Between two calendar dates</option>
                    <option value="duration">For a fixed number of hours</option>
                  </select>
                </label>
                {availabilityMode === "single_date" && <label className="block max-w-sm text-sm font-bold">Available on
                  <input aria-label="Available on" type="date" value={availabilityDate} onChange={event => setAvailabilityDate(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                </label>}
                {availabilityMode === "date_range" && <div className="grid gap-3 md:grid-cols-2">
                  <label className="block text-sm font-bold">First available date
                    <input aria-label="First available date" type="date" value={availabilityStartDate} onChange={event => setAvailabilityStartDate(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  </label>
                  <label className="block text-sm font-bold">Last available date
                    <input aria-label="Last available date" type="date" value={availabilityEndDate} onChange={event => setAvailabilityEndDate(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  </label>
                </div>}
                {availabilityMode === "duration" && <div className="grid gap-3 md:grid-cols-2">
                  <label className="block text-sm font-bold">Window starts at
                    <input aria-label="Window starts at" type="datetime-local" value={availabilityStartsAt} onChange={event => setAvailabilityStartsAt(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  </label>
                  <label className="block text-sm font-bold">Availability duration (hours)
                    <input aria-label="Availability duration (hours)" type="number" min="1" max="720" value={availabilityDurationHours} onChange={event => setAvailabilityDurationHours(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-white p-3" />
                  </label>
                </div>}
                <p className="text-xs text-slate-500">Dates and start times use the centre timezone. Starting before the availability window closes gives the student the separate time limit to finish.</p>
              </div>
            </section>
          </section>

          <section aria-labelledby="score-band-heading" className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/40 p-4"><div><p className="text-xs font-bold uppercase tracking-widest text-indigo-800">Placement outcome</p><h3 id="score-band-heading" className="mt-1 font-black text-[#102b4c]">Score bands</h3><p className="mt-1 text-sm leading-5 text-slate-600">Define the overall score-to-CEFR mapping used for the placement result. Use ranges validated for this assessment; skill-level Blueprint coverage is configured separately.</p></div>{bands.map((band, index) => <div key={index} className="grid gap-2 rounded-lg bg-white p-3 sm:grid-cols-[1fr_1fr_2fr_auto]"><label className="text-xs font-bold">Minimum %<input type="number" min="0" max="100" value={band.min_score} onChange={event => setBands(previous => previous.map((item, i) => i === index ? { ...item, min_score: event.target.value } : item))} className="mt-1 min-h-10 w-full rounded border p-2" /></label><label className="text-xs font-bold">Maximum %<input type="number" min="0" max="100" value={band.max_score} onChange={event => setBands(previous => previous.map((item, i) => i === index ? { ...item, max_score: event.target.value } : item))} className="mt-1 min-h-10 w-full rounded border p-2" /></label><label className="text-xs font-bold">Recommended level<select value={band.level_template_id} onChange={event => setBands(previous => previous.map((item, i) => i === index ? { ...item, level_template_id: event.target.value } : item))} className="mt-1 min-h-10 w-full rounded border p-2"><option value="">Choose CEFR level</option>{levelTemplates.map(level => <option key={level.id} value={level.id}>{level.name} ({level.code})</option>)}</select></label><button type="button" onClick={() => setBands(previous => previous.filter((_, i) => i !== index))} disabled={bands.length === 1} aria-label={`Remove score band ${index + 1}`} className="min-h-10 self-end rounded border px-3 py-2 disabled:opacity-40">Remove</button></div>)}<button type="button" onClick={() => setBands(previous => [...previous, { min_score: "", max_score: "", level_template_id: "" }])} className="rounded-lg border border-indigo-300 bg-white px-3 py-2 text-sm font-bold">Add score band</button>{bandErrors.length > 0 && <ul className="list-inside list-disc text-sm text-rose-800">{bandErrors.map(error => <li key={error}>{error}</li>)}</ul>}</section>
          <div className="flex justify-end border-t pt-4">
            <button disabled={busy || !title.trim() || !languageId} onClick={() => void save("skills")} className="min-h-11 rounded-lg bg-[#092443] px-5 font-bold text-white disabled:opacity-50">{busy ? "Saving…" : "Save draft and continue"}</button>
          </div>
        </>}

        {builderStep === "skills" && <>
          <section aria-labelledby="assessment-skills-heading" className="space-y-3">
            <div><h3 id="assessment-skills-heading" className="font-black text-[#102b4c]">Choose a skill before adding questions</h3><p className="mt-1 text-sm text-slate-600">All four skills are required for this diagnostic test. Each skill has its own task options and (where needed) shared reading or audio material.</p></div>
            <div role="group" aria-label="Assessment skills" className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {skills.map(skill => <button key={skill} type="button" aria-label={skillNames[skill]} aria-pressed={activeSkill === skill} onClick={() => { setSelectedSkillQuestionId(undefined); setQuestionToFocusId(null); setActiveSkill(skill); }} className={`min-h-20 rounded-xl border p-3 text-start ${activeSkill === skill ? "border-teal-700 bg-teal-50 ring-1 ring-teal-700" : "border-slate-200 bg-white"}`}>
                <span className="block text-sm font-black text-[#102b4c]">{skillNames[skill]}</span>
                <span className="mt-1 block text-xs text-slate-600">{skillCounts[skill] ?? 0} questions · required</span>
                <span className="mt-1 block text-[11px] text-slate-500">Minimum {requirements[skill]?.min_questions ?? 1}</span>
              </button>)}
            </div>
          </section>
          <section data-placement-active-skill={activeSkill} aria-labelledby={`placement-skill-heading-${activeSkill}`} className="space-y-4 rounded-xl border border-teal-200 p-4">
            <div>
              <h3 id={`placement-skill-heading-${activeSkill}`} className="font-black text-[#102b4c]">{skillNames[activeSkill]} question workspace</h3>
              <p className="mt-1 text-sm text-slate-600">{activeSkill === "grammar" ? "Assess grammatical forms and structures with compatible selection, true/false, gap-fill or short-answer tasks." : activeSkill === "vocabulary" ? "Assess meaning, word use in context and collocations with compatible response formats." : activeSkill === "reading" ? "Create or reuse a passage first, then attach one passage to each related question." : "Upload or reuse an audio recording first, then attach it to related listening questions. Staff transcripts remain private."}</p>
            </div>
            <section className="rounded-lg border border-teal-200 bg-teal-50/40 p-3" aria-label="Choose task for new questions">
              <label className="block text-sm font-bold text-[#102b4c]">Default for next question
                <select aria-label="New question task type" value={newQuestionTaskBySkill[activeSkill]} disabled={busy} onChange={event => setNewQuestionTaskBySkill(previous => ({ ...previous, [activeSkill]: event.target.value as PlacementTaskType }))} className="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm">
                  {taskTypesBySkill[activeSkill].map(task => <option key={task} value={task}>{taskTypeLabels[task]}</option>)}
                </select>
              </label>
              <p className="mt-2 text-xs leading-5 text-slate-600">{taskTypeDescriptions[newQuestionTaskBySkill[activeSkill]]} New questions in this skill will start with this task. You can still change the task on an individual question.</p>
            </section>
            {(activeSkill === "reading" || activeSkill === "listening") && selected && <PlacementStimulusAuthoring centerSlug={centerSlug} testId={selected.id} allowedKind={activeSkill === "reading" ? "reading_passage" : "listening_audio"} disabled={busy} linkedQuestionCounts={Object.fromEntries(stimuli.map(stimulus => [stimulus.id, questions.filter(question => (question as SkillQuestion).placement_stimulus_id === stimulus.id).length]))} onAddQuestionForStimulus={stimulusId => { const questionId = addPlacementQuestion(stimulusId); setSelectedSkillQuestionId(questionId); setQuestionToFocusId(questionId); }} onChanged={() => { setServerApprovalAccepted(false); setNotice("Shared material updated. Review and approve the new draft revision before publishing."); void Promise.all([getPlacementTest(centerSlug, selected.id), listPlacementStimuli(centerSlug, selected.id)]).then(([fresh, items]) => { setSelected(fresh); setStimuli(items); }).catch(error => setErrors(errorLines(error))); }} />}
            {activeSkill === "reading" && !stimuli.some(item => item.kind === "reading_passage") && <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">Add a Reading passage above before saving questions for this skill.</p>}
            {activeSkill === "listening" && !stimuli.some(item => item.kind === "listening_audio" && item.media_asset?.status === "active") && <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">Upload a valid Listening audio file above before saving questions for this skill.</p>}
            <ExerciseQuestionAuthoring
              key={activeSkill}
              questions={activeSkillQuestions}
              onChange={next => {
                const normalized = next.map(question => {
                  const item = question as SkillQuestion;
                  const compatible = taskTypesBySkill[activeSkill].filter(task => placementResponsesForTask(task).includes(question.question_type));
                  const selectedTask = item.placement_task_type && compatible.includes(item.placement_task_type) ? item.placement_task_type : compatible[0] ?? "other";
                  return Object.assign({}, question, { assessment_skill: activeSkill, placement_task_type: selectedTask });
                });
                setQuestions(previous => {
                  const merged = [...previous.filter(question => ((question as SkillQuestion).assessment_skill ?? "grammar") !== activeSkill), ...normalized];
                  const ordered = skills.flatMap(skill => merged.filter(question => ((question as SkillQuestion).assessment_skill ?? "grammar") === skill));
                  return ordered.map((question, sort_order) => ({ ...question, sort_order }));
                });
                setServerApprovalAccepted(false);
              }}
              onAddQuestion={addPlacementQuestion}
              selectedQuestionId={selectedSkillQuestionId}
              focusQuestionId={questionToFocusId}
              onSelectQuestion={questionId => { setSelectedSkillQuestionId(questionId); if (questionId !== questionToFocusId) setQuestionToFocusId(null); }}
              questionTypeOptions={question => {
                const item = question as SkillQuestion;
                return placementResponsesForTask(item.placement_task_type ?? newQuestionTaskBySkill[item.assessment_skill ?? activeSkill]);
              }}
              questionTypeLabel="Response format"
              showValidationErrors={showQuestionValidation}
              onChangeQuestionType={(index, type) => {
                const localQuestion = activeSkillQuestions[index];
                const globalIndex = localQuestion ? questions.findIndex(question => question.clientId === localQuestion.clientId) : -1;
                if (globalIndex < 0) return;
                const currentQuestion = questions[globalIndex];
                if (!currentQuestion || !confirmPlacementResponseFormatChange(currentQuestion, type)) return;
                setQuestions(previous => previous.map((question, questionIndex) => {
                  if (questionIndex !== globalIndex) return question;
                  const item = question as SkillQuestion;
                  const questionSkill = item.assessment_skill ?? activeSkill;
                  const compatible = taskTypesBySkill[questionSkill].filter(option => placementResponsesForTask(option).includes(type));
                  const selectedTask = item.placement_task_type && compatible.includes(item.placement_task_type) ? item.placement_task_type : compatible[0] ?? "other";
                  const changed = switchDraftQuestionType(question, type);
                  return Object.assign({}, changed, {
                    assessment_skill: questionSkill, placement_task_type: selectedTask,
                    target_cefr_level_template_id: item.target_cefr_level_template_id ?? null,
                    placement_stimulus_id: item.placement_stimulus_id ?? null,
                  });
                }));
                setServerApprovalAccepted(false);
              }}
              renderQuestionMetadata={renderQuestionMetadata}
              previewTitle={title || "Placement test"}
              previewInstructions={instructions || "Student preview."}
              passingScore={0}
              showPreview={false}
            />

          </section>
          <PlacementTestPreviewButton questions={questions} title={title} instructions={instructions} stimuli={stimuli} centerSlug={centerSlug} testId={selected?.id} />
          <div className="flex flex-wrap justify-between gap-3 border-t pt-4">
            <button type="button" onClick={() => setBuilderStep("details")} className="min-h-11 rounded-lg border px-4 font-bold">Back to details</button>
            <div className="flex flex-wrap gap-2">
              <button disabled={busy} onClick={() => void save()} className="min-h-11 rounded-lg border px-4 font-bold disabled:opacity-50">{busy ? "Saving…" : "Save draft"}</button>
              <button disabled={busy} onClick={() => void save("blueprint")} className="min-h-11 rounded-lg bg-[#092443] px-4 font-bold text-white disabled:opacity-50">Save draft and continue to Blueprint</button>
            </div>
          </div>
        </>}

        {builderStep === "blueprint" && <>
          <div className="space-y-4">
        
                  <section aria-labelledby="blueprint-heading" className="space-y-4 rounded-xl border border-teal-200 bg-teal-50/40 p-4"><div><p className="text-xs font-bold uppercase tracking-widest text-teal-800">Question distribution</p><h3 id="blueprint-heading" className="mt-1 font-black text-[#102b4c]">Skill coverage requirements</h3><p className="mt-1 text-sm leading-5 text-slate-600">All four domains are mandatory. Set each positive minimum from the approved assessment blueprint; minimum counts describe coverage and do not define score bands.</p></div><label className="flex items-start gap-3 rounded-lg border bg-white p-3 text-sm"><input type="checkbox" checked={serverApprovalAccepted} disabled className="mt-1 h-4 w-4 accent-teal-700" /><span><b>Reviewer approval status</b><span className="mt-1 block text-xs font-normal text-slate-600">Approval is server-authorized and tied to the saved draft revision. Server confirmation: <strong>{serverApprovalAccepted ? "accepted" : "not yet accepted"}</strong>.</span></span></label><div className="grid gap-3 sm:grid-cols-2">{skills.map(skill => <div key={skill} className="rounded-xl border bg-white p-3"><div className="flex items-start justify-between gap-2"><span className="text-sm font-bold">{skillNames[skill]} <span className="text-rose-700">· required</span></span><span className={`rounded-full px-2 py-1 text-xs font-bold ${(skillCounts[skill] ?? 0) >= (requirements[skill]?.min_questions ?? 1) ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-900"}`}>{skillCounts[skill] ?? 0} / {requirements[skill]?.min_questions ?? 1}</span></div><label className="mt-3 flex items-center justify-between gap-3 text-xs font-semibold text-slate-700">Minimum questions<input aria-label={`${skillNames[skill]} minimum questions`} type="number" min="1" max="100" value={requirements[skill]?.min_questions ?? 1} onChange={event => { setRequirements(previous => ({ ...previous, [skill]: { required: true, min_questions: Math.max(1, Number(event.target.value) || 1) } })); setServerApprovalAccepted(false); }} className="min-h-9 w-24 rounded border px-2" /></label></div>)}</div>
          <div className="space-y-3 rounded-xl border bg-white p-3">
            <div className="flex flex-wrap items-center justify-between gap-2"><div><h4 className="font-bold text-sm">Exact Blueprint v2 cells</h4><p className="text-xs text-slate-600">Start from the questions you authored. Cells are grouped by skill, CEFR, task, response format and shared material. Review each exact count before approval.</p></div><div className="flex flex-wrap gap-2"><button type="button" onClick={generateBlueprintFromQuestions} disabled={questions.length === 0} className="rounded-lg border border-teal-700 bg-teal-50 px-3 py-2 text-xs font-bold text-teal-900 disabled:opacity-50">Generate from questions</button><button type="button" onClick={() => setBlueprintCells(previous => [...previous, { skill: "grammar", cefr_code: "", task_type: "selected_response", question_type: "single_choice", stimulus_policy: "none", target_count: "" }])} className="rounded-lg border px-3 py-2 text-xs font-bold">Add distribution cell</button></div></div>
            {blueprintCells.map((cell, index) => <div key={index} className="grid min-w-0 gap-3 rounded-lg border bg-slate-50 p-3 sm:grid-cols-2 xl:grid-cols-3">
              <label className="min-w-0 text-xs font-semibold">Skill<select value={cell.skill} onChange={event => {
                const skill = event.target.value as PlacementSkill;
                const task = taskTypesBySkill[skill][0];
                const response = placementResponsesForTask(task)[0] ?? "single_choice";
                setBlueprintCells(previous => previous.map((item, i) => i === index ? { ...item, skill, task_type: task, question_type: response, stimulus_policy: skill === "reading" ? "reading_passage" : skill === "listening" ? "listening_audio" : "none" } : item));
              }} className="mt-1 min-h-10 w-full rounded border bg-white px-2">{skills.map(option => <option key={option} value={option}>{skillNames[option]}</option>)}</select></label>
              <label className="min-w-0 text-xs font-semibold">CEFR<select value={cell.cefr_code} onChange={event => setBlueprintCells(previous => previous.map((item, i) => i === index ? { ...item, cefr_code: event.target.value } : item))} className="mt-1 min-h-9 w-full rounded border bg-white px-2"><option value="">Choose level</option>{levelTemplates.map(level => <option key={level.id} value={level.code}>{level.code}</option>)}</select></label>
              <label className="min-w-0 text-xs font-semibold">Task type<select value={cell.task_type} onChange={event => {
                const task = event.target.value as PlacementTaskType;
                const responses = placementResponsesForTask(task);
                setBlueprintCells(previous => previous.map((item, i) => i === index ? { ...item, task_type: task, question_type: responses.includes(item.question_type) ? item.question_type : responses[0] ?? "single_choice" } : item));
              }} className="mt-1 min-h-10 w-full rounded border bg-white px-2">{taskTypesBySkill[cell.skill].map(option => <option key={option} value={option}>{taskTypeLabels[option]}</option>)}</select></label>
              <label className="min-w-0 text-xs font-semibold">Response format<select value={cell.question_type} onChange={event => setBlueprintCells(previous => previous.map((item, i) => i === index ? { ...item, question_type: event.target.value as DraftQuestion["question_type"] } : item))} className="mt-1 min-h-10 w-full rounded border bg-white px-2">{placementResponsesForTask(cell.task_type).map(option => <option key={option} value={option}>{option.replaceAll("_", " ")}</option>)}</select></label>
              <label className="min-w-0 text-xs font-semibold">Stimulus policy<input readOnly value={cell.stimulus_policy.replaceAll("_", " ")} className="mt-1 min-h-9 w-full rounded border bg-slate-100 px-2" /></label>
              <div className="flex min-w-0 items-end gap-2"><label className="min-w-0 flex-1 text-xs font-semibold">Exact count<input type="number" min="1" max="100" value={cell.target_count} onChange={event => setBlueprintCells(previous => previous.map((item, i) => i === index ? { ...item, target_count: event.target.value } : item))} className="mt-1 min-h-9 w-full rounded border bg-white px-2" /></label><button type="button" aria-label={`Remove Blueprint cell ${index + 1}`} onClick={() => setBlueprintCells(previous => previous.filter((_, i) => i !== index))} className="min-h-9 rounded border px-2 text-xs">Remove</button></div>
            </div>)}
            {blueprintCellErrors.length > 0 && <ul className="list-inside list-disc text-xs text-rose-800">{blueprintCellErrors.map(error => <li key={error}>{error}</li>)}</ul>}
          </div>
        </section>
          </div>
          <div className="flex flex-wrap justify-between gap-3 border-t pt-4">
            <button type="button" onClick={() => setBuilderStep("skills")} className="min-h-11 rounded-lg border px-4 font-bold">Back to skills & questions</button>
            <div className="flex flex-wrap gap-2">
              <button disabled={busy || !title.trim() || !languageId} onClick={() => void save()} className="min-h-11 rounded-lg border px-4 font-bold disabled:opacity-50">{busy ? "Saving…" : "Save draft"}</button>
              {selected && canReviewBlueprint && selected.draft_revision && !selected.draft_revision.approved_at && <button disabled={busy || readinessIssues.length > 0} onClick={() => void approveDraft()} className="min-h-11 rounded-lg border border-indigo-700 px-4 font-bold text-indigo-800 disabled:opacity-50">Approve this draft revision</button>}
              {selected && <button disabled={busy || !publishReady} onClick={() => void publish()} className="min-h-11 rounded-lg bg-teal-700 px-5 font-bold text-white disabled:opacity-50">Publish test</button>}
            </div>
          </div>
        </>}
      </section>

      <aside className="min-w-0">
        <details open={builderStep === "blueprint"} className="rounded-2xl border bg-white p-5 shadow-sm">
          <summary className="cursor-pointer list-none">
            <span className="text-xs font-bold uppercase tracking-widest text-teal-800">Server-validated state</span>
            <span className="mt-1 flex items-center justify-between gap-3"><span className="font-black text-[#102b4c]">Publication readiness</span><span className="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold text-slate-700">{readinessIssues.length === 0 ? "Checks clear" : readinessIssues.length + " to resolve"}</span></span>
            <span className="mt-2 block text-xs text-slate-500">Status: {selected?.status ?? "New draft"} · {questions.length} question(s)</span>
            <span className="mt-2 block text-xs font-semibold text-teal-800">{builderStep === "blueprint" ? "Review the full checklist" : "Expand for details"}</span>
          </summary>
          <div className="mt-4 border-t border-slate-100 pt-4">
            <p className="text-sm">Blueprint approval: <b>{serverApprovalAccepted ? "Approved by authorized reviewer" : "Not approved by authorized reviewer"}</b></p>
            {readinessIssues.length ? <><h3 className="mt-4 text-sm font-bold">Items to resolve</h3><ul className="mt-2 list-inside list-disc space-y-1 text-xs text-amber-900">{readinessIssues.map((issue, index) => <li key={String(index) + "-" + issue}>{issue}</li>)}</ul></> : <p className="mt-3 rounded-lg bg-emerald-50 p-3 text-sm font-semibold text-emerald-900">Local checks are complete. The server must still validate readiness before publication.</p>}
            <p className="mt-3 text-xs leading-5 text-slate-500">Only a successful server publish response marks this test published. Skill coverage requirements and score bands are validated independently.</p>
          </div>
        </details>
      </aside>
    </div>
    {selected && (selected.status === "published" || results.length > 0) && <section data-testid="placement-results-inbox" aria-labelledby="placement-results-inbox-heading" className="space-y-4 rounded-2xl border bg-white p-5 sm:p-6">
      <header className="flex flex-wrap items-end justify-between gap-2">
        <div><p className="text-xs font-bold uppercase tracking-widest text-teal-800">Student placement review</p><h2 id="placement-results-inbox-heading" className="mt-1 text-xl font-black text-[#102b4c]">Results inbox</h2><p className="mt-1 text-sm text-slate-600">Review submitted attempts, compare skill evidence and confirm the placement level. Each result remains separate from the test-authoring workflow.</p></div>
        <span className="rounded-full bg-slate-100 px-3 py-1 text-sm font-bold text-slate-700">{results.length} result(s)</span>
      </header>
      {results.length ? <div className="grid gap-4 2xl:grid-cols-2">{results.map(result => <ReviewCard key={result.id} result={result} levels={levelTemplates} onReview={async (level, note) => { try { const updated = await reviewPlacementResult(centerSlug, selected.id, result.id, { confirmed_cefr_level_template_id: level, review_note: note || undefined }); setResults(previous => previous.map(item => item.id === updated.id ? updated : item)); setErrors([]); setNotice("Result review saved. Student enrollment and cohort were not changed."); } catch (error) { setErrors(errorLines(error)); } }} />)}</div> : <p className="rounded-xl border border-dashed p-5 text-sm text-slate-500">No submitted results to review for this test yet.</p>}
    </section>}
  </>}
    {!studentId && !selected && !isCreating && tests.length > 0 && <PlacementPilotWorkspace centerSlug={centerSlug} tests={tests} />}
    <p><Link href={`/admin/centers/${encodeURIComponent(centerSlug)}/students`} className="text-sm font-bold text-teal-800 underline">Student directory</Link></p>
  </div></DashboardLayout>;
}

function ReviewCard({ result, levels, onReview }: { result: PlacementResult; levels: { id: number; name: string; code: string }[]; onReview: (level: number, note: string) => Promise<void> }) {
  const [level, setLevel] = useState(String(result.recommended_level?.id ?? ""));
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const questionsBySkill = new Map<string, number>();
  result.exercise_attempt?.questions.forEach(question => { if (question.assessment_skill) questionsBySkill.set(question.assessment_skill, (questionsBySkill.get(question.assessment_skill) ?? 0) + 1); });
  const skillEntries = skills.map(skill => {
    const score = result.skill_scores[skill];
    const requirement = result.blueprint_snapshot?.skills?.[skill];
    const questionCount = questionsBySkill.get(skill) ?? 0;
    const minimum = requirement?.min_questions ?? 0;
    const requiredForCoverage = Boolean(requirement?.required || minimum > 0);
    const adequate = requiredForCoverage && questionCount >= minimum;
    const hasScore = score !== undefined && score.percentage !== null;
    const percent = hasScore ? Math.max(0, Math.min(100, Number(score.percentage))) : 0;
    return { skill, score, requirement, questionCount, minimum, adequate, requiredForCoverage, hasScore, percent };
  });

  const answerText = (question: NonNullable<PlacementResult["exercise_attempt"]>["questions"][number]) => {
    if (question.selected_option_ids?.length) return question.selected_option_ids.map(id => question.options.find(option => option.id === id)?.option_text ?? String(id)).join(", ");
    if (question.selected_option_id) return question.options.find(option => option.id === question.selected_option_id)?.option_text ?? String(question.selected_option_id);
    if (question.text_answer) return question.text_answer;
    if (question.blank_answers) return Object.entries(question.blank_answers).map(([blank, value]) => `${blank}: ${value}`).join("; ");
    return "No answer";
  };

  return <article data-testid="placement-result-review-card" data-result-id={result.id} data-review-status={result.review_status} data-confirmed-level={result.confirmed_level?.code ?? ""} className="min-w-0 rounded-xl border p-4 text-sm"><div className="flex flex-wrap items-center justify-between gap-2"><p className="font-bold">{result.student_name}</p><span className="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold">{result.review_status.replaceAll("_", " ")}</span></div>
    <p className="mt-3 rounded-lg border bg-slate-50 p-3 text-xs font-semibold text-slate-700">Overall weighted score: {result.overall_percentage === null ? (result.manual_review_required ? "Manual review required — no usable overall score" : "Not recorded for this legacy result") : Number(result.overall_percentage).toFixed(1) + "% · 25% per skill"}</p>
    <p className="mt-2 text-xs text-slate-600">Skill-score spread: {result.skill_score_spread_percentage_points === null || result.skill_score_spread_percentage_points === undefined ? "Unavailable (one or more domains have no scorable responses)" : `${Number(result.skill_score_spread_percentage_points).toFixed(1)} percentage points · descriptive only`}</p>
     <div className="mt-3 grid gap-3 sm:grid-cols-2"><LevelBadge label="Recommended level · provisional" level={result.recommended_level} emptyText={result.manual_review_required ? "Manual review required" : "Not set"} tone="amber" /><LevelBadge label="Confirmed level" level={result.confirmed_level} emptyText="Not confirmed" tone="teal" /></div>
    <section className="mt-4"><h3 className="font-black text-[#102b4c]">Skill results</h3><div className="mt-2 grid gap-2 sm:grid-cols-2">{skillEntries.map(({ skill, score, questionCount, minimum, adequate, requiredForCoverage, hasScore, percent }) => <article key={skill} className="rounded-xl border bg-white p-3"><div className="flex items-start justify-between gap-2"><h4 className="font-bold">{skillNames[skill]}</h4><span className={`rounded-full px-2 py-1 text-[11px] font-bold ${!requiredForCoverage ? "bg-slate-100 text-slate-700" : adequate ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-900"}`}>{!requiredForCoverage ? "Not required" : adequate ? "Adequate coverage" : "Insufficient coverage"}</span></div><p className="mt-1 text-xs text-slate-600">{questionCount} question{questionCount === 1 ? "" : "s"} · {minimum} required</p>{hasScore && score ? <><div className="mt-3 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label={`${skillNames[skill]} score`} aria-valuenow={Math.round(percent)} aria-valuemin={0} aria-valuemax={100}><div className="h-full rounded-full bg-teal-600" style={{ width: `${percent}%` }} /></div><p className="mt-1 text-xs font-semibold text-slate-700">{percent.toFixed(1)}% · {score.score} / {score.max_score}</p></> : <p className="mt-3 text-xs text-slate-500">No scorable responses for this skill.</p>}</article>)}</div></section>
    {result.exercise_attempt && <details className="mt-4 rounded-lg border p-3"><summary className="cursor-pointer font-bold">Attempt answers and item results</summary><ol className="mt-3 space-y-2">{result.exercise_attempt.questions.map((question, index) => <li key={question.id} className="rounded-lg bg-slate-50 p-3"><p className="font-semibold">{index + 1}. {question.prompt}</p><p className="mt-1 text-xs text-slate-600">Skill: {question.assessment_skill ? skillNames[question.assessment_skill as PlacementSkill] ?? question.assessment_skill : "Unclassified"}</p><p className="mt-1">Student response: {answerText(question)}</p>{question.result_status && <p className="text-xs">Item status: {question.result_status}{question.points_awarded !== undefined ? ` · ${question.points_awarded} points` : ""}</p>}</li>)}</ol></details>}
    {!result.confirmed_level && <><label className="mt-4 block text-xs font-bold">Confirm level<select aria-label="Confirm level" value={level} onChange={event => setLevel(event.target.value)} className="mt-1 min-h-10 w-full rounded border p-2"><option value="">Select level</option>{levels.map(item => <option key={item.id} value={item.id}>{item.name} ({item.code})</option>)}</select></label><label className="mt-3 block text-xs font-bold">Review note / override reason<textarea value={note} onChange={event => setNote(event.target.value)} className="mt-1 w-full rounded border p-2" /></label><p className="mt-1 text-xs text-slate-500">A reason is required when changing the provisional recommendation.</p><button disabled={busy || !level || (Number(level) !== result.recommended_level?.id && !note.trim())} onClick={async () => { setBusy(true); try { await onReview(Number(level), note); } finally { setBusy(false); } }} className="mt-3 min-h-10 rounded bg-slate-900 px-3 py-2 text-xs font-bold text-white disabled:opacity-50">{busy ? "Saving…" : "Save review"}</button></>}
  </article>;
}

function LevelBadge({ label, level, emptyText, tone }: { label: string; level: { name: string; code: string } | null; emptyText: string; tone: "amber" | "teal" }) {
  const style = tone === "teal" ? "border-teal-200 bg-teal-50 text-teal-950" : "border-amber-200 bg-amber-50 text-amber-950";
  return <div className={`rounded-xl border p-3 ${style}`}><p className="text-[11px] font-bold uppercase tracking-wide">{label}</p><p className="mt-1 font-black">{level ? `${level.name} (${level.code})` : emptyText}</p></div>;
}
