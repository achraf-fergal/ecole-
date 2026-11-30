"use client";

import { useEffect, useRef, useState } from "react";
import type { Editor } from "@tiptap/core";
import { TEXT_COLORS, safeTextColor } from "@/lib/rich-text-style-options";

export default function TextColorPicker({
  editor,
  disabled = false,
  locale = "en",
}: {
  editor: Editor;
  disabled?: boolean;
  locale?: "en" | "fr";
}) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const current = safeTextColor(editor.getAttributes("textStyle").color);
  const title = locale === "fr" ? "Couleur du texte" : "Text color";
  const reset = locale === "fr" ? "Couleur par défaut" : "Default color";

  useEffect(() => {
    if (!open) return;
    const onPointer = (e: PointerEvent) => {
      if (!ref.current?.contains(e.target as Node)) setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("pointerdown", onPointer);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("pointerdown", onPointer);
      document.removeEventListener("keydown", onKey);
    };
  }, [open]);

  return (
    <div ref={ref} className="relative">
      <button
        type="button"
        title={title}
        aria-label={title}
        aria-haspopup="true"
        aria-expanded={open}
        disabled={disabled}
        onMouseDown={(e) => e.preventDefault()}
        onClick={() => setOpen((o) => !o)}
        className="inline-flex h-8 min-w-8 flex-col items-center justify-center rounded-md border border-transparent px-2 text-slate-600 hover:border-slate-200 hover:bg-white disabled:cursor-not-allowed disabled:opacity-40"
      >
        <span aria-hidden="true" className="text-sm font-bold leading-none">A</span>
        <span
          aria-hidden="true"
          className="mt-0.5 h-1 w-4 rounded-full"
          style={{ backgroundColor: current ?? "#102b4c" }}
        />
      </button>

      {open && (
        <div
          role="group"
          aria-label={title}
          className="absolute start-0 top-full z-30 mt-1.5 w-52 rounded-xl border border-slate-200 bg-white p-2 shadow-lg"
        >
          <div className="grid grid-cols-4 gap-1.5">
            {TEXT_COLORS.map((c) => (
              <button
                key={c.value}
                type="button"
                title={c.label[locale]}
                aria-label={c.label[locale]}
                aria-pressed={current === c.value}
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => {
                  editor.chain().focus().setColor(c.value).run();
                  setOpen(false);
                }}
                className="flex h-9 items-center justify-center rounded-md border border-slate-200 text-xs font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[#0e8988]"
                style={{ backgroundColor: c.value }}
              >
                {current === c.value ? "✓" : ""}
              </button>
            ))}
          </div>
          <button
            type="button"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => {
              editor.chain().focus().unsetColor().run();
              setOpen(false);
            }}
            className="mt-2 w-full rounded-md border border-slate-200 px-2 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
          >
            {reset}
          </button>
        </div>
      )}
    </div>
  );
}
