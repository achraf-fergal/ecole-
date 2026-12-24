# Student Placement Result Contract

## Purpose

Give a learner a clear explanation of the outcome that the centre has reviewed, without exposing the assessment engine's internal scoring or treating a small four-domain diagnostic as a full CEFR proficiency certification.

This contract applies to the student assignment detail endpoint and the confirmed-result experience in the learner interface.

## State and disclosure rules

| Result state | Student-visible outcome |
|---|---|
| No attempt yet | Assignment and attempt instructions only |
| Attempt in progress | The current attempt state; no answer key, score bands, skill score, or placement recommendation |
| Submitted / pending review | Submission status and date; confirmed_level is null and performance_summary is null |
| Confirmed by an authorised centre reviewer | Confirmed centre placement level and the sanitised attempt-performance summary |

The server must derive the summary from the stored result snapshot, not from mutable current questions or current test settings. The summary is disclosed only after an authorised review has recorded a confirmed global CEFR level.

## Sanitised response shape

After review, latest_result.performance_summary contains only:

- overall_percentage: the stored overall percentage for this attempt, or null when the scoring engine could not calculate an overall percentage;
- skills.grammar, skills.vocabulary, skills.reading, and skills.listening;
- for each scorable skill: points_earned, points_available, and percentage;
- for a skill with no scorable items: null.

The points preserve the precision configured by the source questions. A test may award 1 point for one item and 0.01 points for another; the presentation layer must not round these values into a different scoring model. Percentages are calculated from the skill's earned points divided by the points available for that skill.

## Explicitly excluded from the student contract

Never include in this response:

- answer keys, correct options, private explanations, or staff-only transcripts;
- the skill-score map used internally by the scoring engine;
- per-skill weight percentages or scoring-rule snapshots;
- score bands, minimum/maximum CEFR boundaries, or unpublished blueprint configuration;
- automated recommended level, manual-review reason, reviewer note, reviewer identity, or internal audit metadata.

An internal recommendation is not a separately established CEFR level for every skill. The interface therefore reports observed performance by domain, not an A1/A2/B1 label per domain.

## Interpretation and user-facing caveat

The summary describes the learner's performance on this specific attempt and on the questions included in this test revision. It is not a calibrated subskill scale, does not establish an independent CEFR level for each domain, and is not an official proficiency certificate.

The current Placement product assesses Grammar, Vocabulary, Reading, and Listening only. It does not directly assess productive Writing or Speaking.

Score bands and the equal 25% domain weighting remain provisional configuration inputs until qualified measurement specialists document standard setting and external validation. A descriptive skill percentage must not be presented as proof that the test has been psychometrically validated.

## Verification coverage

The automated contract is covered by:

- PlacementTestTest::test_center_admin_can_assign_and_review_existing_student_without_course_enrollment, which asserts that the student receives no performance summary before review and receives only the safe summary after confirmation;
- frontend/tests/placement-lifecycle.mjs, which verifies that the confirmed student result renders the global outcome, four domain performance values and the non-certification caveat at browser level;
- the desktop and 390px full-page screenshots captured by the Playwright workflow.

These tests demonstrate privacy rules, deterministic data mapping and browser presentation. They do not demonstrate item validity, measurement reliability, fairness, or CEFR cut-score calibration.