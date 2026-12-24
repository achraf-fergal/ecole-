"use client";

import { useCallback, useEffect, useState } from "react";
import {
  createPlacementItemReview, createPlacementPilotRun, getPlacementPilotCoverage, getPlacementPilotReport,
  linkPlacementPilotAssignments, listPlacementAssignments, listPlacementPilotRuns, updatePlacementPilotRun,
  type PlacementAssignment, type PlacementPilotCoverage, type PlacementPilotReport, type PlacementPilotRun,
  type PlacementTest,
} from "@/lib/placement-tests";

const checklistLabels: Record<string, string> = {
  target_alignment: "Target skill and CEFR alignment", objective_alignment: "Descriptor or objective alignment",
  linguistic_clarity: "Linguistic correctness and clarity", answer_key: "Answer key and ambiguity",
  distractors: "Distractor quality", fairness_accessibility: "Population fit, fairness and accessibility",
  stimulus_rights_quality: "Reading/listening stimulus source, rights and quality",
};
const decisions = { pre_pilot: ["approved_for_pilot", "needs_revision", "rejected"], post_pilot: ["retain", "revise", "retire", "insufficient_evidence"] } as const;
const initialChecklist = () => Object.fromEntries(Object.keys(checklistLabels).map(key => [key, ""]));

export default function PlacementPilotWorkspace({ centerSlug, tests }: { centerSlug: string; tests: PlacementTest[] }) {
  const published = tests.filter(test => test.published_revision?.id);
  const [testId, setTestId] = useState("");
  const [runs, setRuns] = useState<PlacementPilotRun[]>([]);
  const [runId, setRunId] = useState("");
  const [report, setReport] = useState<PlacementPilotReport | null>(null);
  const [assignments, setAssignments] = useState<PlacementAssignment[]>([]);
  const [selectedAssignments, setSelectedAssignments] = useState<number[]>([]);
  const [coverage, setCoverage] = useState<PlacementPilotCoverage | null>(null);
  const [name, setName] = useState("");
  const [purpose, setPurpose] = useState("");
  const [populationNotes, setPopulationNotes] = useState("");
  const [stage, setStage] = useState<"pre_pilot" | "post_pilot">("pre_pilot");
  const [round, setRound] = useState("1");
  const [decision, setDecision] = useState<string>(decisions.pre_pilot[0]);
  const [checklist, setChecklist] = useState<Record<string, string>>(initialChecklist);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const selectedTest = published.find(test => String(test.id) === testId);
  const selectedRun = runs.find(run => String(run.id) === runId);

  const loadReport = useCallback(async (id: number) => {
    const value = await getPlacementPilotReport(centerSlug, id);
    setReport(value);
  }, [centerSlug]);
  const loadRuns = useCallback(async (id: number) => {
    const [items, available] = await Promise.all([listPlacementPilotRuns(centerSlug, id), listPlacementAssignments(centerSlug, id)]);
    setRuns(items); setAssignments(available);
    const nextRunId = items.some(item => String(item.id) === runId) ? runId : items[0] ? String(items[0].id) : "";
    setRunId(nextRunId);
    if (nextRunId) await loadReport(Number(nextRunId)); else setReport(null);
  }, [centerSlug, loadReport, runId]);

  useEffect(() => { void getPlacementPilotCoverage(centerSlug).then(setCoverage).catch(() => setCoverage(null)); }, [centerSlug]);

  const runAction = async (action: () => Promise<unknown>, message: string) => {
    setBusy(true); setError(""); setNotice("");
    try { await action(); setNotice(message); if (selectedTest) await loadRuns(selectedTest.id); if (selectedRun) await loadReport(selectedRun.id); }
    catch (caught) { setError(caught instanceof Error ? caught.message : "Pilot request failed."); }
    finally { setBusy(false); }
  };

  async function createRun() {
    if (!selectedTest?.published_revision?.id || !name.trim() || !purpose.trim()) return;
    setBusy(true); setError("");
    try {
      const created = await createPlacementPilotRun(centerSlug, selectedTest.id, { revision_id: selectedTest.published_revision.id, name, purpose, target_population_notes: populationNotes || undefined });
      setName(""); setPurpose(""); setPopulationNotes("");
      setRunId(String(created.id)); await loadRuns(selectedTest.id); await loadReport(created.id); setNotice("Draft pilot run created for the published revision.");
    } catch (caught) { setError(caught instanceof Error ? caught.message : "Could not create pilot run."); }
    finally { setBusy(false); }
  }

  async function saveReview(questionId: number) {
    if (!selectedTest || !selectedRun) return;
    const note = (notes[questionId] ?? "").trim();
    const checklistComplete = Object.keys(checklistLabels).every(key => ["satisfied", "needs_attention", "not_applicable"].includes(checklist[key]));
    if (!note || !checklistComplete || !Number.isInteger(Number(round)) || Number(round) < 1) {
      setError("Add a review note and choose a response for every checklist criterion.");
      return;
    }
    setBusy(true); setError("");
    try {
      await createPlacementItemReview(centerSlug, selectedTest.id, selectedRun.revision_id, { question_id: questionId, stage, round: Number(round), decision, checklist, note });
      setChecklist(initialChecklist()); setNotes(previous => ({ ...previous, [questionId]: "" }));
      setNotice("Item review appended to this exact revision."); await loadReport(selectedRun.id);
    } catch (caught) { setError(caught instanceof Error ? caught.message : "Could not save item review."); }
    finally { setBusy(false); }
  }

  return <section className="min-w-0 w-full max-w-full space-y-5 rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:p-6">
    <header><p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Controlled pilot & item quality</p><h2 className="mt-1 text-xl font-black text-[#102b4c]">Pilot workspace</h2><p className="mt-1 text-sm text-slate-600">Runs pin one published revision. Aggregate item analysis stays separate from individual student placement review.</p></header>
    {error && <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-900">{error}</p>}{notice && <p role="status" className="rounded-lg bg-teal-50 p-3 text-sm text-teal-900">{notice}</p>}
    <div className="grid min-w-0 w-full max-w-full gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
      <section className="min-w-0 max-w-full rounded-xl border bg-white p-4">
        <label className="block text-sm font-bold">Published placement test<select value={testId} onChange={event => { const value = event.target.value; setTestId(value); setRunId(""); setReport(null); if (value) void loadRuns(Number(value)).catch(caught => setError(caught instanceof Error ? caught.message : "Could not load pilot runs.")); else { setRuns([]); setAssignments([]); } }} className="mt-1 min-h-11 w-full rounded-lg border p-2"><option value="">Choose a test</option>{published.map(test => <option key={test.id} value={test.id}>{test.title} · revision {test.published_revision?.version_number}</option>)}</select></label>
        {selectedTest && <>
          <div className="mt-4 grid gap-3 md:grid-cols-2"><label className="text-xs font-bold">Pilot name<input value={name} onChange={event => setName(event.target.value)} className="mt-1 min-h-10 w-full rounded border p-2" /></label><label className="text-xs font-bold">Purpose<textarea value={purpose} onChange={event => setPurpose(event.target.value)} className="mt-1 min-h-10 w-full rounded border p-2" /></label><label className="text-xs font-bold md:col-span-2">Target population notes<textarea value={populationNotes} onChange={event => setPopulationNotes(event.target.value)} className="mt-1 w-full rounded border p-2" placeholder="Teacher-estimated range, recruitment notes, known considerations" /></label></div>
          <button disabled={busy || !name.trim() || !purpose.trim()} onClick={() => void createRun()} className="mt-3 min-h-10 rounded-lg bg-[#092443] px-4 text-sm font-bold text-white disabled:opacity-50">Create draft pilot run</button>
          <label className="mt-5 block text-sm font-bold">Pilot run<select value={runId} onChange={event => { const value = event.target.value; setRunId(value); if (value) void loadReport(Number(value)).catch(caught => setError(caught instanceof Error ? caught.message : "Could not load pilot report.")); else setReport(null); }} className="mt-1 min-h-11 w-full rounded border p-2"><option value="">Choose a run</option>{runs.map(run => <option key={run.id} value={run.id}>{run.name} · {run.status} · rev {run.revision_id}</option>)}</select></label>
          {selectedRun && <div className="mt-3 flex flex-wrap gap-2">{selectedRun.status === "draft" && <button disabled={busy} onClick={() => void runAction(() => updatePlacementPilotRun(centerSlug, selectedRun.id, "open"), "Pilot run opened.")} className="min-h-10 rounded bg-teal-700 px-3 text-sm font-bold text-white">Open run</button>}{selectedRun.status === "open" && <button disabled={busy} onClick={() => void runAction(() => updatePlacementPilotRun(centerSlug, selectedRun.id, "closed"), "Pilot run closed.")} className="min-h-10 rounded bg-slate-800 px-3 text-sm font-bold text-white">Close run</button>}<span className="self-center text-xs text-slate-600">{selectedRun.assignment_count} linked assignments · revision {selectedRun.revision_id}</span></div>}
          {selectedRun?.status === "open" && <div className="mt-4 rounded-lg border border-slate-200 p-3"><h3 className="font-bold">Link assignments pinned to revision {selectedRun.revision_id}</h3>{assignments.filter(item => item.revision_id === selectedRun.revision_id && !item.pilot_run_id).length === 0 ? <p className="mt-2 text-sm text-slate-500">No unlinked assignments for this revision. Create assignments from the published test first.</p> : <><div className="mt-2 max-h-44 space-y-1 overflow-auto">{assignments.filter(item => item.revision_id === selectedRun.revision_id && !item.pilot_run_id).map(item => <label key={item.id} className="flex gap-2 text-sm"><input type="checkbox" checked={selectedAssignments.includes(item.id)} onChange={event => setSelectedAssignments(previous => event.target.checked ? [...previous, item.id] : previous.filter(id => id !== item.id))} />Assignment {item.id} · Student #{item.student_profile_id}</label>)}</div><button disabled={busy || selectedAssignments.length === 0} onClick={() => void runAction(async () => { await linkPlacementPilotAssignments(centerSlug, selectedRun.id, selectedAssignments); setSelectedAssignments([]); }, "Assignments linked.")} className="mt-2 min-h-10 rounded border px-3 text-sm font-bold disabled:opacity-50">Link selected assignments</button></>}</div>}
        </>}
      </section>
      <section className="min-w-0 max-w-full rounded-xl border bg-white p-4"><h3 className="font-black text-[#102b4c]">CEFR × skill coverage</h3><p className="mt-1 text-xs text-slate-500">Counts reflect each actual revision. Zero-count cells remain visible; review, pilot and retained states are separate.</p>{coverage ? <div className="mt-3 max-h-[470px] min-w-0 max-w-full overflow-auto"><table className="w-full text-left text-xs"><thead><tr><th className="p-1">Level / skill</th><th className="p-1">Items</th><th className="p-1">Draft</th><th className="p-1">Reviewed</th><th className="p-1">Completed N</th><th className="p-1">Evidence</th><th className="p-1">Retained</th></tr></thead><tbody>{coverage.rows.map(row => <tr key={`${row.language_id}-${row.revision_id}-${row.cefr_code}-${row.skill}`} className="border-t"><td className="p-1">{row.cefr_code} · {row.skill}<span className="block text-slate-500">lang {row.language_id} / rev {row.revision_id}</span></td><td className="p-1">{row.question_count}</td><td className="p-1">{row.draft_count}</td><td className="p-1">{row.reviewed_count}</td><td className="p-1">{row.completed_student_count ?? 0}</td><td className="p-1">{row.evidence_status === "descriptive_only" ? "Descriptive only" : "No completed attempts"}</td><td className="p-1">{row.retained_count}</td></tr>)}</tbody></table></div> : <p className="mt-3 text-sm text-slate-500">Coverage is loading or unavailable.</p>}</section>
    </div>
    {report && selectedRun && <>
      <section className="min-w-0 max-w-full rounded-xl border bg-white p-4"><h3 className="font-black text-[#102b4c]">Aggregate pilot report · {report.pilot_run.name}</h3><p className="mt-1 text-xs text-slate-500">Language {report.pilot_run.language?.name ?? report.pilot_run.language_id} · revision {report.pilot_run.revision_id}</p><div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">{[["Assigned", String(report.population.assigned_students)], ["Completed attempts", String(report.population.completed_attempts)], ["First attempt", `${report.population.first_attempt_students}${report.population.first_attempt_mean_percentage === null ? "" : ` · mean ${report.population.first_attempt_mean_percentage.toFixed(1)}%`}`], ["Retakes (separate)", `${report.population.retake_attempts}${report.population.retake_mean_percentage === null ? "" : ` · mean ${report.population.retake_mean_percentage.toFixed(1)}%`}`], ["Incomplete", String(report.population.incomplete_attempts)], ["Completion", report.population.completion_rate === null ? "—" : `${(report.population.completion_rate * 100).toFixed(1)}%`]].map(([label, value]) => <div key={label} className="rounded-lg bg-slate-50 p-3"><p className="text-xs text-slate-600">{label}</p><p className="mt-1 font-black">{value}</p></div>)}</div><p className="mt-3 text-xs text-slate-600">{report.selection_rule}</p><ul className="mt-2 list-inside list-disc text-xs text-amber-900">{report.warnings.map(warning => <li key={warning}>{warning}</li>)}</ul></section>
      <section className="grid min-w-0 grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">{Object.entries(report.breakdowns.skill).map(([skill, group]) => <article key={skill} className="min-w-0 rounded-xl border bg-white p-4"><h4 className="font-bold">{skill} aggregate</h4><p className="mt-1 text-xs text-slate-600">{group.question_count} items · N={group.student_n_per_item} per item · {group.student_item_observations} student-item observations</p><p className="mt-1 text-sm">All completed first attempts (omissions = 0): {group.mean_item_facility === null ? "—" : `${(group.mean_item_facility * 100).toFixed(1)}%`}</p><p className="mt-1 text-sm">Answered only: {group.mean_answered_item_facility == null ? "—" : `${(group.mean_answered_item_facility * 100).toFixed(1)}%`}</p></article>)}{Object.entries(report.breakdowns.target_cefr).map(([key, group]) => <article key={key} className="min-w-0 rounded-xl border bg-white p-4"><h4 className="font-bold">{group.target_cefr_code ?? "Unclassified"} · {group.skill}</h4><p className="mt-1 text-xs text-slate-600">{group.question_count} items · N={group.student_n_per_item} per item</p><p className="mt-1 text-sm">All completed first attempts (omissions = 0): {group.mean_item_facility === null ? "—" : `${(group.mean_item_facility * 100).toFixed(1)}%`}</p><p className="mt-1 text-sm">Answered only: {group.mean_answered_item_facility == null ? "—" : `${(group.mean_answered_item_facility * 100).toFixed(1)}%`}</p></article>)}{report.breakdowns.shared_stimulus.map(group => <article key={`${group.stimulus.id}-${group.target_cefr_code}-${group.skill}`} className="min-w-0 rounded-xl border bg-white p-4"><h4 className="font-bold">Shared stimulus · {group.stimulus.title}</h4><p className="mt-1 text-xs text-slate-600">{group.skill} · {group.target_cefr_code ?? "Unclassified"} · {group.question_count} items · N={group.student_n_per_item} per item</p><p className="mt-1 text-sm">All completed first attempts (omissions = 0): {group.mean_item_facility === null ? "—" : `${(group.mean_item_facility * 100).toFixed(1)}%`}</p><p className="mt-1 text-sm">Answered only: {group.mean_answered_item_facility == null ? "—" : `${(group.mean_answered_item_facility * 100).toFixed(1)}%`}</p></article>)}</section>
      <section className="min-w-0 max-w-full overflow-x-auto rounded-xl border bg-white p-4"><h3 className="font-black text-[#102b4c]">Revision-specific item statistics</h3><p className="mt-1 text-xs text-slate-500">For multiple-select questions, each option proportion is an independent selection rate; option percentages may total more than 100%.</p><table className="mt-3 min-w-[1100px] w-full text-left text-xs"><thead><tr className="border-b"><th className="p-2">Question</th><th className="p-2">Skill / target</th><th className="p-2">Facility (N)</th><th className="p-2">Corrected within-skill item-rest</th><th className="p-2">Omission</th><th className="p-2">Bank usage</th><th className="p-2">Candidate exposure</th><th className="p-2">Option selections</th></tr></thead><tbody>{report.items.map(item => <tr key={item.identity.question_id} className="border-b align-top"><td className="max-w-xs p-2"><p className="font-semibold">{item.prompt}</p>{item.stimulus && <p className="mt-1 text-slate-500">Shared stimulus: {item.stimulus.title}</p>}</td><td className="p-2">{item.skill}<br />{item.target_cefr_code ?? "No target"}</td><td className="p-2">{item.facility ? <>{(item.facility.value * 100).toFixed(1)}% (N={item.n}){item.facility.ci95 && <span className="block">95% Wilson: {(item.facility.ci95.lower * 100).toFixed(1)}–{(item.facility.ci95.upper * 100).toFixed(1)}%</span>}{!item.facility.ci95 && item.facility.ci_reason && <span className="block text-slate-500">CI omitted: {item.facility.ci_reason}</span>}</> : `No completed responses (N=${item.n})`}</td><td className="p-2">{item.corrected_item_rest.value === null ? `Undefined (N=${item.corrected_item_rest.n}): ${item.corrected_item_rest.reason}` : <>{item.corrected_item_rest.value.toFixed(3)} (N={item.corrected_item_rest.n}){item.corrected_item_rest.ci95 && <span className="block">95% Fisher z: {item.corrected_item_rest.ci95.lower.toFixed(3)}–{item.corrected_item_rest.ci95.upper.toFixed(3)}</span>}{!item.corrected_item_rest.ci95 && item.corrected_item_rest.ci_reason && <span className="block text-slate-500">CI omitted: {item.corrected_item_rest.ci_reason}</span>}</>}</td><td className="p-2">{item.unanswered_count} / {item.n} · {item.omission_proportion === null ? "—" : `${(item.omission_proportion * 100).toFixed(1)}%`}</td><td className="p-2">{item.usage.bank_import_count} imports{item.usage.source_bank_revision_id ? <span className="block text-slate-500">Source rev #{item.usage.source_bank_revision_id}</span> : <span className="block text-slate-500">Directly authored</span>}</td><td className="p-2">{item.candidate_exposure.attempt_exposure_count} attempt deliveries · {item.candidate_exposure.distinct_candidate_count} candidates<span className="block text-slate-500">{item.candidate_exposure.incomplete_attempt_exposure_count} incomplete deliveries</span></td><td className="p-2">{item.options.length ? item.options.map(option => <span key={option.option_id} className="mb-1 block">{option.is_correct ? "Correct option" : "Distractor"}: {option.text} · {option.selected_count}/{option.n} ({option.proportion_of_completed === null ? "—" : `${(option.proportion_of_completed * 100).toFixed(1)}%`})</span>) : "Not an option item"}</td></tr>)}</tbody></table></section>
      <section className="min-w-0 max-w-full space-y-3 rounded-xl border bg-white p-4"><h3 className="font-black text-[#102b4c]">Item review history · revision {selectedRun.revision_id}</h3><div className="grid gap-3 md:grid-cols-3"><label className="text-xs font-bold">Review stage<select value={stage} onChange={event => { const value = event.target.value as "pre_pilot" | "post_pilot"; setStage(value); setDecision(decisions[value][0]); }} className="mt-1 min-h-10 w-full rounded border p-2"><option value="pre_pilot">Before pilot</option><option value="post_pilot">After pilot</option></select></label><label className="text-xs font-bold">Decision<select value={decision} onChange={event => setDecision(event.target.value)} className="mt-1 min-h-10 w-full rounded border p-2">{decisions[stage].map(value => <option key={value} value={value}>{value.replaceAll("_", " ")}</option>)}</select></label><label className="text-xs font-bold">Review round<input type="number" min="1" max="65535" value={round} onChange={event => setRound(event.target.value)} className="mt-1 min-h-10 w-full rounded border p-2" /></label></div>{report.items.map(item => <article key={item.identity.question_id} className="min-w-0 rounded-lg border p-3"><p className="font-bold">{item.skill} · {item.target_cefr_code ?? "untargeted"} · #{item.identity.question_id}</p><p className="mt-1 text-sm">{item.prompt}</p>{item.reviews.map(review => <div key={review.id} className="mt-2 rounded bg-slate-50 p-2 text-xs"><b>{review.stage.replaceAll("_", " ")} · round {review.round} · {review.decision}</b><p>Reviewer #{review.reviewer_user_id} · {review.reviewed_at}</p><p>{review.note}</p><pre className="mt-1 whitespace-pre-wrap">{Object.entries(review.checklist).map(([key, value]) => `${checklistLabels[key] ?? key}: ${value}`).join(" · ")}</pre></div>)}<details className="mt-2"><summary className="cursor-pointer text-sm font-bold">Add reviewer record</summary><div className="mt-2 grid gap-2 sm:grid-cols-2">{Object.entries(checklistLabels).map(([key, label]) => <label key={key} className="text-xs">{label}<select value={checklist[key]} onChange={event => setChecklist(previous => ({ ...previous, [key]: event.target.value }))} className="mt-1 min-h-9 w-full rounded border p-1"><option value="">Choose a response</option><option value="satisfied">Satisfied</option><option value="needs_attention">Needs attention</option><option value="not_applicable">Not applicable</option></select></label>)}</div><label className="mt-2 block text-xs font-bold">Review note<textarea required aria-required="true" value={notes[item.identity.question_id] ?? ""} onChange={event => setNotes(previous => ({ ...previous, [item.identity.question_id]: event.target.value }))} className="mt-1 min-h-16 w-full rounded border p-2 text-sm" placeholder="Required review note" /></label><button disabled={busy || Number(round) < 1 || !Number.isInteger(Number(round)) || !(notes[item.identity.question_id] ?? "").trim() || !Object.keys(checklistLabels).every(key => ["satisfied", "needs_attention", "not_applicable"].includes(checklist[key]))} onClick={() => void saveReview(item.identity.question_id)} className="mt-2 min-h-9 rounded bg-[#092443] px-3 text-xs font-bold text-white disabled:opacity-50">Append review</button></details></article>)}</section>
    </>}
  </section>;
}
