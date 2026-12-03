import { Suspense } from "react";
import { notFound } from "next/navigation";
import CertificateVerificationClient from "@/components/certificates/certificate-verification-client";
import { normalizeCertificateLocale } from "@/lib/certificate-locale.mjs";

async function VerifyCertificateContent({
  params,
  searchParams,
}: PageProps<"/certificates/verify/[token]">) {
  const [{ token }, query] = await Promise.all([
    params,
    searchParams,
  ]);

  if (!/^[a-fA-F0-9]{64}$/.test(token)) {
    notFound();
  }

  const locale = normalizeCertificateLocale(query?.locale);

  return (
    <CertificateVerificationClient
      token={token}
      locale={locale}
    />
  );
}

export default function VerifyCertificatePage(
  props: PageProps<"/certificates/verify/[token]">
) {
  return (
    <Suspense fallback={<main className="mx-auto flex min-h-screen max-w-3xl items-center px-4 py-10 text-sm text-slate-500">Loading certificate verification…</main>}>
      <VerifyCertificateContent {...props} />
    </Suspense>
  );
}
