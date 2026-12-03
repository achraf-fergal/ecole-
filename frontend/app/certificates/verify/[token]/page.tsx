import { notFound } from "next/navigation";
import CertificateVerificationClient from "@/components/certificates/certificate-verification-client";

export default async function VerifyCertificatePage({ params }: PageProps<"/certificates/verify/[token]">) {
  const { token } = await params;
  if (!/^[a-fA-F0-9]{64}$/.test(token)) notFound();
  return <CertificateVerificationClient token={token} />;
}
