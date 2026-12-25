"use client";

import { useEffect, useId, useState, type SetStateAction } from "react";
import { createPlacementStimulus, getPlacementAudioPreview, listPlacementStimuli, updatePlacementStimulus, uploadPlacementAudio, type PlacementStimulus } from "@/lib/placement-tests";

type Draft = Omit<PlacementStimulus, "id" | "media_asset"> & Pick<PlacementStimulus, "media_asset">;
type ReadingBlock = NonNullable<PlacementStimulus["reading_content"]>["blocks"][number];
type StimulusEditing = number | "new-reading" | "new-listening" | null;
type StimulusEditorState = {
  kind: PlacementStimulus["kind"];
  editing: StimulusEditing;
  draft: Draft;
  readingBlocks: ReadingBlock[];
  audioFile: File | null;
  previewUrl: string;
  error: string;
};
const emptyEditorState = (kind: PlacementStimulus["kind"]): StimulusEditorState => ({
  kind, editing: null, draft: emptyDraft(kind), readingBlocks: [], audioFile: null, previewUrl: "", error: "",
});
const emptyDraft = (kind: PlacementStimulus["kind"]): Draft => ({ kind, title: "", reading_content: kind === "reading_passage" ? { blocks: [] } : null, transcript: "", source_url: "", attribution: "", content_license: "" });

function isOptionalHttpsUrl(value: string): boolean {
  const candidate = value.trim();
  if (!candidate) return true;
  try {
    return new URL(candidate).protocol === "https:";
  } catch {
    return false;
  }
}

export default function PlacementStimulusAuthoring({ centerSlug, testId, disabled, allowedKind, onChanged, linkedQuestionCounts, onAddQuestionForStimulus }: { centerSlug: string; testId: number; disabled?: boolean; allowedKind?: PlacementStimulus["kind"]; onChanged: () => void; linkedQuestionCounts?: Record<number, number>; onAddQuestionForStimulus?: (stimulusId: number) => void }) {
  const headingId = useId();
  const [items, setItems] = useState<PlacementStimulus[]>([]);
  const [editor, setEditor] = useState<StimulusEditorState>(() => emptyEditorState(allowedKind ?? "reading_passage"));
  const activeKind = allowedKind ?? editor.kind;
  const currentEditor = editor.kind === activeKind ? editor : emptyEditorState(activeKind);
  const { editing, draft, readingBlocks, audioFile, previewUrl, error } = currentEditor;
  const [busy, setBusy] = useState(false);
  const [loadError, setLoadError] = useState("");

  function updateEditorField<K extends keyof StimulusEditorState>(field: K, value: SetStateAction<StimulusEditorState[K]>) {
    setEditor(previous => {
      const current = previous.kind === activeKind ? previous : emptyEditorState(activeKind);
      const nextValue = typeof value === "function"
        ? (value as (currentValue: StimulusEditorState[K]) => StimulusEditorState[K])(current[field])
        : value;
      return { ...current, [field]: nextValue };
    });
  }
  const setEditing = (value: SetStateAction<StimulusEditing>) => updateEditorField("editing", value);
  const setDraft = (value: SetStateAction<Draft>) => updateEditorField("draft", value);
  const setReadingBlocks = (value: SetStateAction<ReadingBlock[]>) => updateEditorField("readingBlocks", value);
  const setAudioFile = (value: SetStateAction<File | null>) => updateEditorField("audioFile", value);
  const setPreviewUrl = (value: SetStateAction<string>) => updateEditorField("previewUrl", value);
  const setError = (value: SetStateAction<string>) => updateEditorField("error", value);

  useEffect(() => {
    let active = true;
    void listPlacementStimuli(centerSlug, testId).then(result => {
      if (active) setItems(result);
    }).catch((caught: unknown) => {
      if (active) setLoadError(caught instanceof Error ? caught.message : "Could not load stimuli.");
    });
    return () => { active = false; };
  }, [centerSlug, testId]);

  const beginNew = (kind: PlacementStimulus["kind"]) => {
    setEditor({
      ...emptyEditorState(kind),
      editing: kind === "reading_passage" ? "new-reading" : "new-listening",
    });
  };
  const beginEdit = (item: PlacementStimulus) => {
    setEditor({
      ...emptyEditorState(item.kind),
      draft: { ...item, reading_content: item.reading_content },
      readingBlocks: item.reading_content?.blocks.map(block => block.type === "list" ? { type: "list" as const, items: [...block.items] } : { type: block.type, text: block.text }) ?? [],
      editing: item.id,
    });
  };
  const visibleItems = allowedKind ? items.filter(item => item.kind === allowedKind) : items;
  const activeAudioAlreadyAttached = draft.media_asset?.status === "active";
  const readingContentReady = draft.kind !== "reading_passage" || readingBlocks.some(block =>
    block.type === "list" ? block.items.some(item => item.trim().length > 0) : block.text.trim().length > 0
  );
  const audioContentReady = draft.kind !== "listening_audio" || Boolean(audioFile || activeAudioAlreadyAttached);
  const requiredMetadataReady = Boolean(draft.title.trim() && draft.attribution.trim() && draft.content_license.trim());
  const sourceUrlValid = isOptionalHttpsUrl(draft.source_url ?? "");
  const canSaveStimulus = !disabled && !busy && requiredMetadataReady && sourceUrlValid && readingContentReady && audioContentReady;

  const save = async () => {
    if (!canSaveStimulus) return;
    setBusy(true); setError("");
    try {
      const blocks: ReadingBlock[] = [];
      for (const block of readingBlocks) {
        if (block.type === "list") {
          const items = block.items.map(item => item.trim()).filter(Boolean);
          if (items.length) blocks.push({ type: "list", items });
        } else {
          const text = block.text.trim();
          if (text) blocks.push({ type: block.type, text });
        }
      }
      const payload: Draft = { ...draft, reading_content: draft.kind === "reading_passage" ? { blocks } : null, source_url: draft.source_url || null };
      const saved = typeof editing === "number"
        ? await updatePlacementStimulus(centerSlug, testId, editing, payload)
        : await createPlacementStimulus(centerSlug, testId, payload);
      // Persist the stimulus ID before upload so a failed audio transfer can be retried
      // against the same record rather than creating a duplicate Listening stimulus.
      setEditing(saved.id);
      setDraft(saved);
      setItems(previous => [...previous.filter(item => item.id !== saved.id), saved]);
      let final = saved;
      if (audioFile && saved.kind === "listening_audio") final = await uploadPlacementAudio(centerSlug, testId, saved.id, audioFile);
      setItems(previous => [...previous.filter(item => item.id !== final.id), final]);
      setEditing(null); setAudioFile(null); setPreviewUrl(""); onChanged();
    } catch (caught) { setError(caught instanceof Error ? caught.message : "Could not save stimulus."); }
    finally { setBusy(false); }
  };

  return <section data-placement-stimulus-kind={allowedKind ?? "all"} className="space-y-3 rounded-xl border border-slate-200 p-4" aria-labelledby={headingId}>
    {loadError && <p role="alert" className="text-sm text-rose-800">{loadError}</p>}
    <div className="flex flex-wrap items-center justify-between gap-2"><div><h3 id={headingId} className="font-black text-[#102b4c]">{allowedKind === "reading_passage" ? "Shared Reading passages" : allowedKind === "listening_audio" ? "Shared Listening audio" : "Shared Reading and Listening materials"}</h3><p className="text-xs leading-5 text-slate-600">Save each distinct passage or recording as its own material. One material can be shared by multiple questions; use its card to add a linked question and jump to the prompt editor. Add another card for a different passage or audio clip.</p></div><div className="flex gap-2">{(!allowedKind || allowedKind === "reading_passage") && <button type="button" disabled={disabled} onClick={() => beginNew("reading_passage")} className="min-h-9 rounded-lg border px-3 text-xs font-bold disabled:opacity-50">Add Reading passage</button>}{(!allowedKind || allowedKind === "listening_audio") && <button type="button" disabled={disabled} onClick={() => beginNew("listening_audio")} className="min-h-9 rounded-lg border px-3 text-xs font-bold disabled:opacity-50">Add Listening audio</button>}</div></div>
    {visibleItems.length > 0 && <ul className="grid gap-2 sm:grid-cols-2">{visibleItems.map(item => {
      const linkedQuestionCount = linkedQuestionCounts?.[item.id] ?? 0;
      return <li key={item.id} className="rounded-lg bg-slate-50 p-3">
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <p className="text-xs font-bold uppercase text-teal-800">{item.kind === "reading_passage" ? "Reading passage" : "Listening audio"}</p>
            <p className="break-words font-semibold">{item.title}</p>
            <p className="mt-1 text-xs text-slate-600">{item.kind === "reading_passage" ? `${item.reading_content?.blocks.length ?? 0} content blocks` : item.media_asset?.original_filename ?? "Audio not uploaded"}</p>
          </div>
          <button type="button" disabled={disabled} onClick={() => beginEdit(item)} className="min-h-8 shrink-0 rounded border px-2 text-xs font-bold">Edit</button>
        </div>
        <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
          <p className="text-xs font-semibold text-slate-600">{linkedQuestionCount === 0 ? "No questions linked yet" : `${linkedQuestionCount} linked question${linkedQuestionCount === 1 ? "" : "s"}`}</p>
          <button type="button" disabled={disabled || !onAddQuestionForStimulus} aria-label={`Add question for ${item.title}`} onClick={() => onAddQuestionForStimulus?.(item.id)} className="min-h-9 rounded-lg border border-teal-700 bg-white px-3 text-xs font-bold text-teal-900 disabled:opacity-50">Add question for this {item.kind === "reading_passage" ? "passage" : "audio"}</button>
        </div>
      </li>;
    })}</ul>}
    {visibleItems.length === 0 && editing === null && <p className="rounded-lg border border-dashed p-3 text-xs text-slate-600">No {allowedKind === "reading_passage" ? "Reading passages" : allowedKind === "listening_audio" ? "Listening audio files" : "shared materials"} yet. Add one here to attach it to related questions.</p>}
    {editing !== null && <div className="space-y-3 rounded-xl border border-teal-200 bg-teal-50/40 p-3">
      <p className="text-sm font-black">{editing === "new-reading" ? "New Reading passage" : editing === "new-listening" ? "New Listening stimulus" : "Edit stimulus"}</p>
      <label className="block text-xs font-bold">Title<input value={draft.title} onChange={event => setDraft(previous => ({ ...previous, title: event.target.value }))} className="mt-1 min-h-10 w-full rounded border bg-white p-2" /></label>
      {draft.kind === "reading_passage" ? <div className="space-y-3" aria-label="Reading content blocks">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="text-xs font-bold">Reading content blocks</p>
          <div className="flex flex-wrap gap-2">
            <button type="button" disabled={busy || disabled} onClick={() => setReadingBlocks(previous => [...previous, { type: "heading", text: "" }])} className="min-h-8 rounded border bg-white px-2 text-xs font-bold disabled:opacity-50">Add heading</button>
            <button type="button" disabled={busy || disabled} onClick={() => setReadingBlocks(previous => [...previous, { type: "paragraph", text: "" }])} className="min-h-8 rounded border bg-white px-2 text-xs font-bold disabled:opacity-50">Add paragraph</button>
            <button type="button" disabled={busy || disabled} onClick={() => setReadingBlocks(previous => [...previous, { type: "list", items: [""] }])} className="min-h-8 rounded border bg-white px-2 text-xs font-bold disabled:opacity-50">Add list</button>
          </div>
        </div>
        {readingBlocks.length === 0 && <p className="rounded border border-dashed bg-white p-3 text-xs text-slate-600">Add a heading, paragraph or list to build the passage in the order students will read it.</p>}
        {readingBlocks.map((block, blockIndex) => <section key={blockIndex} aria-label={"Reading block " + (blockIndex + 1)} className="space-y-2 rounded-lg border bg-white p-3">
          <div className="flex flex-wrap items-center gap-2">
            <label className="min-w-40 flex-1 text-xs font-semibold">Block type
              <select aria-label={"Reading block " + (blockIndex + 1) + " type"} value={block.type} disabled={busy || disabled} onChange={event => {
                const nextType = event.target.value as ReadingBlock["type"];
                setReadingBlocks(previous => previous.map((current, index) => {
                  if (index !== blockIndex) return current;
                  if (current.type === "list") {
                    const text = current.items.join("\n");
                    return nextType === "list" ? current : { type: nextType, text };
                  }
                  if (nextType === "list") {
                    const items = current.text.split(/\n/).map(item => item.trim()).filter(Boolean);
                    return { type: "list", items: items.length ? items : [""] };
                  }
                  return { type: nextType, text: current.text };
                }));
              }} className="mt-1 min-h-9 w-full rounded border px-2">
                <option value="heading">Heading</option>
                <option value="paragraph">Paragraph</option>
                <option value="list">List</option>
              </select>
            </label>
            <button type="button" aria-label={"Move reading block " + (blockIndex + 1) + " up"} disabled={busy || disabled || blockIndex === 0} onClick={() => setReadingBlocks(previous => {
              const target = blockIndex - 1;
              const next = [...previous];
              [next[target], next[blockIndex]] = [next[blockIndex], next[target]];
              return next;
            })} className="mt-4 min-h-9 rounded border px-2 text-xs font-bold disabled:opacity-40">Move up</button>
            <button type="button" aria-label={"Move reading block " + (blockIndex + 1) + " down"} disabled={busy || disabled || blockIndex === readingBlocks.length - 1} onClick={() => setReadingBlocks(previous => {
              const target = blockIndex + 1;
              const next = [...previous];
              [next[blockIndex], next[target]] = [next[target], next[blockIndex]];
              return next;
            })} className="mt-4 min-h-9 rounded border px-2 text-xs font-bold disabled:opacity-40">Move down</button>
            <button type="button" aria-label={"Remove reading block " + (blockIndex + 1)} disabled={busy || disabled} onClick={() => setReadingBlocks(previous => previous.filter((_, index) => index !== blockIndex))} className="mt-4 min-h-9 rounded border px-2 text-xs font-bold text-rose-700 disabled:opacity-40">Remove block</button>
          </div>
          {block.type === "list" ? <div className="space-y-2">
            {block.items.map((item, itemIndex) => <div key={itemIndex} className="flex items-center gap-2">
              <input aria-label={"Reading block " + (blockIndex + 1) + " list item " + (itemIndex + 1)} value={item} disabled={busy || disabled} onChange={event => setReadingBlocks(previous => previous.map((current, index) => index !== blockIndex || current.type !== "list" ? current : { ...current, items: current.items.map((value, position) => position === itemIndex ? event.target.value : value) }))} className="min-h-10 min-w-0 flex-1 rounded border px-3 text-sm" />
              <button type="button" aria-label={"Remove list item " + (itemIndex + 1) + " from block " + (blockIndex + 1)} disabled={busy || disabled || block.items.length === 1} onClick={() => setReadingBlocks(previous => previous.map((current, index) => index !== blockIndex || current.type !== "list" ? current : { ...current, items: current.items.filter((_, position) => position !== itemIndex) }))} className="min-h-9 rounded border px-2 text-xs font-bold disabled:opacity-40">Remove</button>
            </div>)}
            <button type="button" disabled={busy || disabled} onClick={() => setReadingBlocks(previous => previous.map((current, index) => index !== blockIndex || current.type !== "list" ? current : { ...current, items: [...current.items, ""] }))} className="min-h-8 rounded border px-3 text-xs font-bold">Add list item</button>
          </div> : <label className="block text-xs font-semibold">{block.type === "heading" ? "Heading text" : "Paragraph text"}
            <textarea aria-label={"Reading block " + (blockIndex + 1) + " text"} value={block.text} disabled={busy || disabled} onChange={event => setReadingBlocks(previous => previous.map((current, index) => index === blockIndex && current.type !== "list" ? { ...current, text: event.target.value } : current))} rows={block.type === "heading" ? 2 : 5} className="mt-1 w-full rounded border p-3 text-sm leading-6" />
          </label>}
        </section>)}
        <p className="text-xs font-normal text-slate-600">Use headings, paragraphs and lists in reading order. Content is plain text; HTML is not accepted.</p>
      </div> : <>
        <label className="block text-xs font-bold">Private transcript for authorized staff<textarea value={draft.transcript ?? ""} onChange={event => setDraft(previous => ({ ...previous, transcript: event.target.value }))} rows={4} className="mt-1 w-full rounded border bg-white p-3" /></label>
        <label className="block text-xs font-bold">Audio file (MP3, M4A, OGG, WAV or WebM)<input type="file" disabled={disabled || busy} accept="audio/mpeg,audio/mp4,audio/ogg,audio/wav,audio/webm,.mp3,.m4a,.ogg,.oga,.wav,.webm" onChange={event => setAudioFile(event.target.files?.[0] ?? null)} className="mt-1 block min-h-10 w-full rounded border bg-white p-2" /></label>
        {audioFile && <p className="text-xs font-semibold text-teal-900">Selected audio: {audioFile.name}</p>}
        {audioFile && <p className="text-xs text-slate-600">{audioFile.type || "Detected MIME will be checked by the server"} · {(audioFile.size / 1024 / 1024).toFixed(2)} MB</p>}
        {draft.media_asset && <p className="text-xs text-slate-600">Current private media: {draft.media_asset.original_filename} · {draft.media_asset.mime_type} · {draft.media_asset.size_bytes} bytes</p>}
        <p className="text-xs text-slate-500">The transcript is private staff reference material; it is not delivered to students. Audio is stored privately and served through an authorized, time-limited access route.</p>
        {typeof editing === "number" && draft.media_asset && <button type="button" onClick={async () => { try { const access = await getPlacementAudioPreview(centerSlug, testId, editing); setPreviewUrl(access.url); } catch (caught) { setError(caught instanceof Error ? caught.message : "Preview unavailable."); } }} className="min-h-9 rounded border px-3 text-xs font-bold">Load authorized preview</button>}
        {previewUrl && <audio controls preload="none" src={previewUrl} className="w-full" aria-label="Authorized Listening preview">Audio preview is not supported by this browser.</audio>}
      </>}
      <div className="grid gap-2 sm:grid-cols-3"><label className="block text-xs font-bold">Source URL (HTTPS)<input type="url" pattern="https://.+" title="Enter an HTTPS URL." placeholder="https://example.org/source" value={draft.source_url ?? ""} onChange={event => setDraft(previous => ({ ...previous, source_url: event.target.value }))} className="mt-1 min-h-10 w-full rounded border bg-white p-2" /></label><label className="block text-xs font-bold">Attribution<input value={draft.attribution} onChange={event => setDraft(previous => ({ ...previous, attribution: event.target.value }))} placeholder="Author, publisher or rights holder" className="mt-1 min-h-10 w-full rounded border bg-white p-2" /></label><label className="block text-xs font-bold">Content license<input value={draft.content_license} onChange={event => setDraft(previous => ({ ...previous, content_license: event.target.value }))} placeholder="Licence name or written permission reference" className="mt-1 min-h-10 w-full rounded border bg-white p-2" /></label></div>
      {error && <p role="alert" className="text-sm text-rose-800">{error}</p>}
      {!sourceUrlValid && <p role="alert" className="text-sm text-rose-800">Source URL must be a valid HTTPS address or left blank.</p>}
      {!canSaveStimulus && sourceUrlValid && <p className="text-xs text-amber-800">Complete the title, attribution and content license. Listening also requires an audio file; Reading requires passage text.</p>}
      <div className="flex gap-2"><button type="button" disabled={!canSaveStimulus} onClick={() => void save()} className="min-h-10 rounded bg-teal-800 px-4 text-sm font-bold text-white disabled:opacity-50">{busy ? "Saving…" : "Save stimulus and create revision"}</button><button type="button" disabled={busy || disabled} onClick={() => { setEditing(null); setError(""); setAudioFile(null); }} className="min-h-10 rounded border px-4 text-sm font-bold">Cancel</button></div>
    </div>}
  </section>;
}
