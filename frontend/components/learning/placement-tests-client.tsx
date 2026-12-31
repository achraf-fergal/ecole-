"use client";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { listStudentPlacementAssignments, type PlacementAssignment } from "@/lib/placement-tests";
import { apiGetMe } from "@/lib/auth";

export default function PlacementTestsClient() {
  const [items, setItems] = useState<Array<{ center: string; assignment: PlacementAssignment }>>([]); const [error, setError] = useState("");
  const load = useCallback(async () => { try { const user = await apiGetMe(); if (!user) { setItems([]); return; } const centers = user.centers.filter(c => c.roles.some(r => r.key === "student")); const result = await Promise.all(centers.map(async c => (await listStudentPlacementAssignments(c.slug)).map(assignment => ({ center: c.slug, assignment })))); setItems(result.flat()); setError(""); } catch (e) { setError(e instanceof Error ? e.message : "Could not load assigned tests."); } }, []);
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { void load(); }, [load]);
  return <section className="mt-10" aria-labelledby="placement-heading"><div className="mb-4"><p className="text-xs font-extrabold uppercase tracking-widest text-teal-700">Assessment</p><h2 id="placement-heading" className="mt-1 text-2xl font-black text-[#102b4c]">Placement tests</h2><p className="mt-1 text-sm text-slate-600">These tests help your center understand your current skills. They are not pass or fail exams.</p></div>{error && <p role="alert" className="rounded-xl border border-rose-200 bg-white p-4 text-sm text-rose-800">{error} <button onClick={() => void load()} className="underline">Retry</button></p>}{items.length === 0 && !error ? <p className="rounded-xl border border-dashed bg-white p-5 text-sm text-slate-600">No placement tests assigned yet.</p> : <div className="grid gap-3 md:grid-cols-2">{items.map(({ center, assignment }) => <article key={`${center}-${assignment.id}`} className="rounded-2xl border bg-white p-5"><p className="text-xs font-bold text-teal-800">{assignment.placement_test?.language?.name}</p><h3 className="mt-1 text-lg font-black text-[#102b4c]">{assignment.placement_test?.title ?? "Placement test"}</h3><Link className="mt-4 inline-flex min-h-11 items-center rounded-lg bg-[#092443] px-4 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-teal-700" href={`/my-learning/placement-tests/${assignment.id}?center=${encodeURIComponent(center)}`}>Open test</Link></article>)}</div>}</section>;
}
