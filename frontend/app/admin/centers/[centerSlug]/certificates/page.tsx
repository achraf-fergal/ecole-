import { Suspense } from "react";
import { notFound } from "next/navigation";
import CertificateDirectoryClient from "@/components/admin/certificates/certificate-directory-client";

interface PageProps { params: Promise<{ centerSlug: string }> }

async function CenterCertificatesRoute({ params }: PageProps) {
  const { centerSlug } = await params;
  if (!/^[\w-]{1,150}$/.test(centerSlug)) notFound();
  return <CertificateDirectoryClient key={centerSlug} centerSlug={centerSlug} />;
}

export default function CenterCertificatesPage(props: PageProps) {
  return <Suspense fallback={<div className="flex min-h-screen items-center justify-center text-sm text-slate-500">Loading certificates…</div>}><CenterCertificatesRoute {...props} /></Suspense>;
}
