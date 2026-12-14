import { authFetch } from "@/lib/auth";
import type { PaginatedResponse } from "@/lib/admin";
export type CertificatePeriod="7d"|"30d"|"90d";
export interface CenterAdminCertificateRecord {id:number;certificate_number:string;student_name:string;student_code:string|null;student_id:number|null;course_title:string;course_slug:string|null;status:"issued"|"revoked";issued_at:string|null;revoked_at:string|null;}
export interface CenterAdminCertificatesResponse {center:{id:number;name:string;slug:string};certificates:PaginatedResponse<CenterAdminCertificateRecord>;}
export async function apiGetCenterAdminCertificates(centerSlug:string,filters:{search?:string;status?:"issued"|"revoked";courseId?:number;period?:CertificatePeriod;page?:number;perPage?:number}={}):Promise<CenterAdminCertificatesResponse>{
 const q=new URLSearchParams();if(filters.search?.trim())q.set("search",filters.search.trim());if(filters.status)q.set("status",filters.status);if(filters.courseId)q.set("course_id",String(filters.courseId));if(filters.period)q.set("period",filters.period);if(filters.page)q.set("page",String(filters.page));if(filters.perPage)q.set("per_page",String(filters.perPage));
 const suffix=q.size?"?"+q.toString():"";const response=await authFetch("/api/centers/"+encodeURIComponent(centerSlug)+"/admin/certificates"+suffix);const payload=await response.json().catch(()=>null);if(!response.ok)throw new Error(payload?.message||"Failed to load center certificates.");return payload as CenterAdminCertificatesResponse;
}

export async function apiRevokeCenterAdminCertificate(
  centerSlug: string,
  certificateId: number,
  reason?: string
): Promise<{ data: { id: number; status: "revoked"; revoked_at: string | null } }> {
  const response = await authFetch(
    \`/api/centers/\${encodeURIComponent(centerSlug)}/admin/certificates/\${certificateId}/revoke\`,
    {
      method: "PATCH",
      body: JSON.stringify({ reason: reason?.trim() || null }),
    }
  );
  const payload = await response.json().catch(() => null);
  if (!response.ok) {
    throw new Error(payload?.message || "Failed to revoke certificate.");
  }
  return payload as { data: { id: number; status: "revoked"; revoked_at: string | null } };
}
