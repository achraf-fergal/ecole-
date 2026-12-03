"use client";

import { useCallback, useEffect, useState } from "react";
import { authFetch } from "@/lib/auth";

type Locale = "en" | "fr";

interface Verification {
  status: "issued" | "revoked";
  valid: boolean;
  student_name: string;
  course_title: string;
  center_name: string;
  issued_at: string;
  certificate_number: string;
}

export default function CertificateVerificationClient({
  token,
  locale = "en",
}: {
  token: string;
  locale?: Locale;
}) {
  const french = locale === "fr";

  const tr = useCallback(
    (english: string, francais: string) => french ? francais : english,
    [french]
  );

  const [data, setData] = useState<Verification | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let active = true;

    void authFetch(
      `/api/public/certificates/${encodeURIComponent(token)}`
    )
      .then(async (response) => {
        const payload = await response.json().catch(() => ({})) as {
          data?: Verification;
          message?: string;
        };

        if (!response.ok) {
          throw new Error(
            tr(
              "Certificate not found.",
              "Certificat introuvable."
            )
          );
        }

        if (!payload.data) {
          throw new Error(
            tr(
              "Could not verify certificate.",
              "Impossible de vérifier le certificat."
            )
          );
        }

        if (active) {
          setData(payload.data);
        }
      })
      .catch((cause: unknown) => {
        if (!active) return;

        setError(
          cause instanceof Error
            ? cause.message
            : tr(
                "Could not verify certificate.",
                "Impossible de vérifier le certificat."
              )
        );
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [token, tr]);

  const issueDate = data
    ? new Date(`${data.issued_at}T00:00:00`).toLocaleDateString(
        french ? "fr-FR" : "en-US"
      )
    : "";

  return (
    <main
      lang={locale}
      className="mx-auto flex min-h-screen max-w-3xl items-center px-4 py-10"
    >
      <section className="w-full rounded-3xl border border-slate-200 bg-white p-7 shadow-sm sm:p-10">
        <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">
          {tr(
            "Certificate verification",
            "Vérification du certificat"
          )}
        </p>

        {loading && (
          <p className="mt-5 text-sm text-slate-500">
            {tr(
              "Verifying certificate…",
              "Vérification du certificat…"
            )}
          </p>
        )}

        {error && (
          <div
            role="alert"
            className="mt-5 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"
          >
            {error}
          </div>
        )}

        {data && (
          <>
            <div
              className={`mt-5 flex items-center gap-3 rounded-xl p-4 ${
                data.valid
                  ? "bg-emerald-50 text-emerald-800"
                  : "bg-rose-50 text-rose-800"
              }`}
            >
              <span className="text-2xl">
                {data.valid ? "✓" : "!"}
              </span>

              <div>
                <h1 className="text-xl font-black">
                  {data.valid
                    ? tr(
                        "Valid certificate",
                        "Certificat valide"
                      )
                    : tr(
                        "Revoked certificate",
                        "Certificat révoqué"
                      )}
                </h1>

                <p className="mt-1 text-xs">
                  {data.valid
                    ? tr(
                        "This certificate is authentic and currently valid.",
                        "Ce certificat est authentique et actuellement valide."
                      )
                    : tr(
                        "This certificate has been revoked and is no longer valid.",
                        "Ce certificat a été révoqué et n'est plus valide."
                      )}
                </p>
              </div>
            </div>

            <dl className="mt-7 grid gap-5 sm:grid-cols-2">
              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Student", "Étudiant")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.student_name}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Course", "Formation")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.course_title}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Issuing center", "Centre émetteur")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.center_name}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Issue date", "Date de délivrance")}
                </dt>
                <dd className="mt-1 text-sm font-semibold text-slate-900">
                  {issueDate}
                </dd>
              </div>

              <div className="sm:col-span-2">
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Certificate number", "Numéro du certificat")}
                </dt>

                <dd className="mt-1 break-all font-mono text-sm text-slate-900">
                  {data.certificate_number}
                </dd>
              </div>
            </dl>
          </>
        )}
      </section>
    </main>
  );
}
