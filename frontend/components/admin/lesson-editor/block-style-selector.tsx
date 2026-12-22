"use client";

import { useEffect, useId, useRef, useState, type KeyboardEvent } from "react";
import type { Editor } from "@tiptap/core";
import {
  applyBlockStyle,
  getActiveBlockStyle,
  getBlockStyleOptions,
  getBlockStyleTriggerLabel,
  type BlockStyleId,
} from "@/lib/rich-text-block-styles";

interface BlockStyleSelectorProps {
  editor: Editor;
  disabled?: boolean;
  locale?: "en" | "fr";
}

export default function BlockStyleSelector({
  editor,
  disabled = false,
  locale = "en",
}: BlockStyleSelectorProps) {
  const [open, setOpen] = useState(false);
  const [focusedIndex, setFocusedIndex] = useState(0);
  const containerRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const optionRefs = useRef<Array<HTMLButtonElement | null>>([]);
  const listboxId = useId();

  const options = getBlockStyleOptions(locale);
  const activeStyle = getActiveBlockStyle(editor);
  const triggerLabel = getBlockStyleTriggerLabel(activeStyle, locale);
  const selectorAriaLabel = locale === "fr" ? "Style de bloc" : "Block style";

  useEffect(() => {
    if (!open) return;

    function handlePointerDown(event: PointerEvent) {
      if (!containerRef.current?.contains(event.target as Node)) {
        setOpen(false);
      }
    }

    document.addEventListener("pointerdown", handlePointerDown);
    return () => document.removeEventListener("pointerdown", handlePointerDown);
  }, [open]);

  function openMenu() {
    if (disabled) return;
    const currentIndex = Math.max(
      0,
      options.findIndex((opt) => opt.id === activeStyle)
    );
    setFocusedIndex(currentIndex);
    setOpen(true);
    requestAnimationFrame(() => {
      optionRefs.current[currentIndex]?.focus();
    });
  }

  function handleSelect(styleId: BlockStyleId) {
    if (disabled) return;
    applyBlockStyle(editor, styleId);
    setOpen(false);
  }

  function handleTriggerKeyDown(event: KeyboardEvent<HTMLButtonElement>) {
    if (disabled) return;
    if (event.key === "ArrowDown" || event.key === "ArrowUp" || event.key === "Enter" || event.key === " ") {
      event.preventDefault();
      openMenu();
    } else if (event.key === "Escape" && open) {
      event.preventDefault();
      setOpen(false);
    }
  }

  function handleOptionKeyDown(event: KeyboardEvent<HTMLButtonElement>, index: number) {
    if (event.key === "ArrowDown") {
      event.preventDefault();
      const next = (index + 1) % options.length;
      setFocusedIndex(next);
      optionRefs.current[next]?.focus();
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      const prev = (index - 1 + options.length) % options.length;
      setFocusedIndex(prev);
      optionRefs.current[prev]?.focus();
    } else if (event.key === "Home") {
      event.preventDefault();
      setFocusedIndex(0);
      optionRefs.current[0]?.focus();
    } else if (event.key === "End") {
      event.preventDefault();
      const last = options.length - 1;
      setFocusedIndex(last);
      optionRefs.current[last]?.focus();
    } else if (event.key === "Escape") {
      event.preventDefault();
      setOpen(false);
      triggerRef.current?.focus();
    } else if (event.key === "Tab") {
      setOpen(false);
    }
  }

  return (
    <div ref={containerRef} className="relative">
      <button
        ref={triggerRef}
        type="button"
        aria-label={`${selectorAriaLabel}: ${triggerLabel}`}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={open ? listboxId : undefined}
        disabled={disabled}
        onMouseDown={(event) => event.preventDefault()}
        onClick={() => (open ? setOpen(false) : openMenu())}
        onKeyDown={handleTriggerKeyDown}
        className="inline-flex min-h-9 min-w-36 items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-[#102b4c] transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0e8988] disabled:cursor-not-allowed disabled:opacity-40"
      >
        <span className="truncate">{triggerLabel}</span>
        <span aria-hidden="true" className="text-[10px] text-slate-400">
          {open ? "▲" : "▼"}
        </span>
      </button>

      {open && (
        <div
          id={listboxId}
          role="listbox"
          aria-label={selectorAriaLabel}
          className="absolute start-0 top-full z-30 mt-1.5 max-h-72 w-64 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg"
        >
          {options.map((option, index) => {
            const isSelected = activeStyle === option.id;
            return (
              <button
                key={option.id}
                ref={(el) => {
                  optionRefs.current[index] = el;
                }}
                type="button"
                role="option"
                aria-selected={isSelected}
                tabIndex={focusedIndex === index ? 0 : -1}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => handleSelect(option.id)}
                onKeyDown={(event) => handleOptionKeyDown(event, index)}
                className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-start transition focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[#0e8988] ${
                  isSelected
                    ? "bg-teal-50 text-teal-900"
                    : "text-slate-700 hover:bg-slate-50"
                }`}
              >
                <span
                  aria-hidden="true"
                  className={`inline-flex h-6 w-7 shrink-0 items-center justify-center rounded border text-[10px] font-bold ${
                    isSelected
                      ? "border-teal-300 bg-white text-teal-800"
                      : "border-slate-200 bg-slate-50 text-slate-500"
                  }`}
                >
                  {option.tagLabel}
                </span>
                <span className="min-w-0 flex-1">
                  <span className={`block truncate leading-tight ${option.previewClassName}`}>
                    {option.label}
                  </span>
                  <span className="mt-0.5 block truncate text-[11px] font-normal text-slate-500">
                    {option.description}
                  </span>
                </span>
                {isSelected && (
                  <span aria-hidden="true" className="text-xs font-bold text-teal-700">
                    ✓
                  </span>
                )}
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}
