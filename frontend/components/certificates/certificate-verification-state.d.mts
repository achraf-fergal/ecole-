export interface CertificateVerificationState<T> {
  token: string | null;
  loading: boolean;
  data: T | null;
  error: string;
}

export type CertificateVerificationAction<T> =
  | { type: "start"; token: string }
  | { type: "success"; token: string; data: T }
  | { type: "error"; token: string; error: string };

export function createInitialCertificateVerificationState<T>(): CertificateVerificationState<T>;

export function certificateVerificationReducer<T>(
  state: CertificateVerificationState<T>,
  action: CertificateVerificationAction<T>
): CertificateVerificationState<T>;
