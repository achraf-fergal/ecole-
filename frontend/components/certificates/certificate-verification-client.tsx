"use client";

import { useEffect, useState } from "react";
import { authFetch } from "@/lib/auth";

interface Verification {
  status: "issued" | "revoked";
  valid: boolean;
  student_name: string;
  course_title: string;
  center_name: string;
  issued_at: string;
  certificate_number: string;
}

export default function CertificateVerificationClient({ token }: { token: string }) {
  const [data, setData] = useState<Verification | null>(null);
  const [error, setError] = useState("");
  useEffect(() => {
    let active = true;
    void authFetch(`/api/public/certificates/${encodeURIComponent(token)}`).then(async (response) => {
      const payload = await response.json().catch(() => ({})) as { data?: Verification; message?: string };
      if (!response.ok) throw new Error(payload.message ?? "Certificate not found.");
      if (active) setData(payload.data ?? null);
    }).catch((cause: unknown) => { if (active) setError(cause instanceof Error ? cause.message : "Could not verify certificate."); });
    return () => { active = false; };
  }, [token]);

  return <main className="mx-auto flex min-h-screen max-w-3xl items-center px-4 py-10">
    <section className="w-full rounded-3xl border border-slate-200 bg-white p-7 shadow-sm sm:p-10">
      <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">Certificate verification</p>
      {error && <div role="alert" className="mt-5 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">{error}</div>}
      {!error && !data && <p className="mt-5 text-sm text-slate-500">Verifying certificate…</p>}
      {data && <>
        <h1 className={`mt-3 text-2xl font-black ${data.valid ? "text-emerald-800" : "text-rose-800"}`}>{data.valid ? "Valid certificate" : "Revoked certificate"}</h1>
        <dl className="mt-6 grid gap-4 sm:grid-cols-2">
          <div><dt className="text-xs font-bold text-slate-500">Student</dt><dd className="mt-1 text-sm font-semibold text-slate-900">{data.student_name}</dd></div>
          <div><dt className="text-xs font-bold text-slate-500">Course</dt><dd className="mt-1 text-sm font-semibold text-slate-900">{data.course_title}</dd></div>
          <div><dt className="text-xs font-bold text-slate-500">Issuing center</dt><dd className="mt-1 text-sm font-semibold text-slate-900">{data.center_name}</dd></div>
          <div><dt className="text-xs font-bold text-slate-500">Issue date</dt><dd className="mt-1 text-sm font-semibold text-slate-900">{data.issued_at}</dd></div>
          <div className="sm:col-span-2"><dt className="text-xs font-bold text-slate-500">Certificate number</dt><dd className="mt-1 font-mono text-sm text-slate-900">{data.certificate_number}</dd></div>
        </dl>
      </>}
    </section>
  </main>;
}
