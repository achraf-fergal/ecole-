import { Suspense } from "react";

import AdminPaymentsClient from "@/components/admin/payments/admin-payments-client";

export default function AdminPaymentsPage() {
  return (
    <Suspense fallback={<div className="p-10 text-center">Loading payments...</div>}>
      <AdminPaymentsClient />
    </Suspense>
  );
}
