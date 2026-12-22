import type { LearningExercise } from "@/lib/learning";

export default function TeacherExercisePreview({ exercise }: { exercise: LearningExercise | null }) {
  if (!exercise) {
    return <p className="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">This published exercise has no available prompt data.</p>;
  }

  return <article className="rounded-2xl border border-indigo-100 bg-white p-5 sm:p-7">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <h3 className="text-lg font-black text-[#102b4c]">{exercise.title}</h3>
      <span className="rounded-full bg-indigo-50 px-3 py-1 text-[10px] font-extrabold uppercase tracking-wide text-indigo-800">Teacher preview · read only</span>
    </div>
    {exercise.instructions && <p className="mt-3 whitespace-pre-wrap text-sm leading-6 text-slate-600">{exercise.instructions}</p>}
    <ol className="mt-5 space-y-4">
      {exercise.questions.map((question, index) => <li key={question.id} className="rounded-xl border border-slate-200 bg-slate-50 p-4">
        <p className="text-[10px] font-bold uppercase tracking-wide text-slate-500">Question {index + 1} · {question.question_type.replaceAll("_", " ")}</p>
        <p className="mt-2 whitespace-pre-wrap text-sm font-semibold leading-6 text-[#102b4c]">{question.prompt}</p>
        {question.options.length > 0 && <ul className="mt-3 space-y-2">{question.options.map((option) => <li key={option.id} className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">{option.option_text}</li>)}</ul>}
      </li>)}
    </ol>
    <p className="mt-4 text-xs text-slate-500">Student attempts and answer keys are not available in this view.</p>
  </article>;
}
