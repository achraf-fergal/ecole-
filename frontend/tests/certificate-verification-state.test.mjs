import test from "node:test";
import assert from "node:assert/strict";

import {
  certificateVerificationReducer,
  createInitialCertificateVerificationState,
} from "../components/certificates/certificate-verification-state.mjs";
import { normalizeCertificateLocale } from "../lib/certificate-locale.mjs";

test("changing tokens clears the old certificate and a later failure stays clear", () => {
  const oldCertificate = { certificate_number: "LC-OLD" };
  const stateForOldToken = certificateVerificationReducer(
    createInitialCertificateVerificationState(),
    { type: "start", token: "old-token" }
  );
  const oldSuccess = certificateVerificationReducer(stateForOldToken, {
    type: "success",
    token: "old-token",
    data: oldCertificate,
  });

  const stateForNewToken = certificateVerificationReducer(oldSuccess, {
    type: "start",
    token: "new-token",
  });

  assert.equal(stateForNewToken.loading, true);
  assert.equal(stateForNewToken.data, null);
  assert.equal(stateForNewToken.error, "");

  const newFailure = certificateVerificationReducer(stateForNewToken, {
    type: "error",
    token: "new-token",
    error: "Certificate not found.",
  });

  assert.equal(newFailure.loading, false);
  assert.equal(newFailure.data, null);
  assert.equal(newFailure.error, "Certificate not found.");
});

test("a stale response cannot overwrite the latest token state", () => {
  const latestState = certificateVerificationReducer(
    createInitialCertificateVerificationState(),
    { type: "start", token: "new-token" }
  );

  const staleResponse = certificateVerificationReducer(latestState, {
    type: "success",
    token: "old-token",
    data: { certificate_number: "LC-OLD" },
  });

  assert.equal(staleResponse, latestState);
});

test("certificate locales normalize to the supported English, French, and Arabic codes", () => {
  assert.equal(normalizeCertificateLocale("en-US"), "en");
  assert.equal(normalizeCertificateLocale("fr-CA"), "fr");
  assert.equal(normalizeCertificateLocale("ar-EG"), "ar");
  assert.equal(normalizeCertificateLocale("unknown"), "en");
});
