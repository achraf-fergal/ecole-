import type { AuthUser } from "@/lib/auth";
import type {
  AcceptStudentInvitationResponse,
  StudentInvitationPreview,
} from "@/lib/student-invitations";

export const INVITATION_REDIRECT_STORAGE_KEY: string;

export type InvitationAcceptanceViewState =
  | "loading"
  | "not_found_or_invalid"
  | "expired"
  | "cancelled"
  | "already_accepted"
  | "auth_required"
  | "email_verification_required"
  | "email_mismatch"
  | "ready_to_accept"
  | "accepted_success";

export function buildInvitationAcceptPath(token: string): string;
export function sanitizeInvitationRedirect(raw: string | null | undefined): string | null;
export function savePendingInvitationRedirect(token: string, storage: Storage | null | undefined): void;
export function readPendingInvitationRedirect(storage: Storage | null | undefined): string | null;
export function clearPendingInvitationRedirect(storage: Storage | null | undefined): void;
export function normalizeEmail(email: string | null | undefined): string;

export function resolveInvitationAcceptanceViewState(params: {
  loading?: boolean;
  loadError?: string;
  invitation?: StudentInvitationPreview | null;
  user?: AuthUser | null;
  acceptResult?: AcceptStudentInvitationResponse | null;
}): InvitationAcceptanceViewState;
