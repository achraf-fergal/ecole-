"use client";

import { useCallback, useEffect, useReducer } from "react";
import { authFetch } from "@/lib/auth";
import {
  normalizeCertificateLocale,
  type CertificateLocale,
} from "@/lib/certificate-locale.mjs";
import {
  certificateVerificationReducer,
  createInitialCertificateVerificationState,
} from "./certificate-verification-state.mjs";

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
  locale: localeValue = "en",
}: {
  token: string;
  locale?: CertificateLocale;
}) {
  const locale = normalizeCertificateLocale(localeValue);
  const french = locale === "fr";
  const arabic = locale === "ar";

  const tr = useCallback(
    (english: string, francais: string, arabe: string) =>
      arabic ? arabe : french ? francais : english,
    [arabic, french]
  );

  const [verification, dispatch] = useReducer(
    certificateVerificationReducer<Verification>,
    createInitialCertificateVerificationState<Verification>()
  );

  useEffect(() => {
    let active = true;
    dispatch({ type: "start", token });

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
              "Certificat introuvable.",
              "الشهادة غير موجودة."
            )
          );
        }

        if (!payload.data) {
          throw new Error(
            tr(
              "Could not verify certificate.",
              "Impossible de vérifier le certificat.",
              "تعذّر التحقق من الشهادة."
            )
          );
        }

        if (active) {
          dispatch({ type: "success", token, data: payload.data });
        }
      })
      .catch((cause: unknown) => {
        if (!active) return;

        dispatch({
          type: "error",
          token,
          error: cause instanceof Error
            ? cause.message
            : tr(
                "Could not verify certificate.",
                "Impossible de vérifier le certificat.",
                "تعذّر التحقق من الشهادة."
              ),
        });
      });

    return () => {
      active = false;
    };
  }, [token, tr]);

  const currentRequest = verification.token === token;
  const loading = !currentRequest || verification.loading;
  const data = currentRequest ? verification.data : null;
  const error = currentRequest ? verification.error : "";
  const issueDate = data
    ? new Date(`${data.issued_at}T00:00:00`).toLocaleDateString(locale)
    : "";

  return (
    <main
      lang={locale}
      dir={arabic ? "rtl" : "ltr"}
      className="mx-auto flex min-h-screen max-w-3xl items-center px-4 py-10"
    >
      <section className="w-full rounded-3xl border border-slate-200 bg-white p-7 shadow-sm sm:p-10">
        <p className="text-xs font-extrabold uppercase tracking-widest text-teal-800">
          {tr(
            "Certificate verification",
            "Vérification du certificat",
            "التحقق من الشهادة"
          )}
        </p>

        {loading && (
          <p className="mt-5 text-sm text-slate-500">
            {tr(
              "Verifying certificate…",
              "Vérification du certificat…",
              "جارٍ التحقق من الشهادة…"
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
                        "Certificat valide",
                        "شهادة صالحة"
                      )
                    : tr(
                        "Revoked certificate",
                        "Certificat révoqué",
                        "شهادة ملغاة"
                      )}
                </h1>

                <p className="mt-1 text-xs">
                  {data.valid
                    ? tr(
                        "This certificate is authentic and currently valid.",
                        "Ce certificat est authentique et actuellement valide.",
                        "هذه الشهادة أصلية وسارية المفعول حاليًا."
                      )
                    : tr(
                        "This certificate has been revoked and is no longer valid.",
                        "Ce certificat a été révoqué et n'est plus valide.",
                        "أُلغيت هذه الشهادة ولم تعد صالحة."
                      )}
                </p>
              </div>
            </div>

            <dl className="mt-7 grid gap-5 sm:grid-cols-2">
              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Student", "Étudiant", "الطالب")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.student_name}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Course", "Formation", "الدورة")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.course_title}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Issuing center", "Centre émetteur", "المركز المُصدر")}
                </dt>
                <dd className="mt-1 break-words text-sm font-semibold text-slate-900">
                  {data.center_name}
                </dd>
              </div>

              <div>
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Issue date", "Date de délivrance", "تاريخ الإصدار")}
                </dt>
                <dd className="mt-1 text-sm font-semibold text-slate-900">
                  {issueDate}
                </dd>
              </div>

              <div className="sm:col-span-2">
                <dt className="text-xs font-bold text-slate-500">
                  {tr("Certificate number", "Numéro du certificat", "رقم الشهادة")}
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
