# Placement Assessment Foundations

## Scope

This implementation keeps the existing shared Exercise, Question, QuestionOption, ExerciseAttempt, ExerciseAttemptAnswer, grader, authoring, and response-rendering infrastructure. Placement remains a separate domain for immutable revisions, assignments, results, stimuli, controlled pilots, and item reviews.

The product is a four-domain Core Skills placement diagnostic: Grammar, Vocabulary, Reading, and Listening. It does not assess Speaking or productive Writing and must not be described as a complete four-skill language proficiency certificate.

## Blueprint and CEFR targets

Every question in a revision submitted for approval or publication must reference an active global CEFR LevelTemplate. Draft authoring can remain incomplete, but the server blocks approval and publication until the target is present and active.

The existing skill-level minimum counts remain the hard coverage rules. The pilot coverage report shows CEFR-by-skill cells, including empty cells. Numeric per-level quotas are deliberately not fabricated: a defensible matrix needs a language-assessment specialist to define the target population, test length, level range, and content specifications. The question's response type is not a substitute for a pedagogical task-type taxonomy.

Reading and Listening continue to use revision-pinned shared stimuli. Grammar and Vocabulary cannot be attached to Reading or Listening stimuli.

## Scoring

The raw ExerciseAttempt score remains available as an operational points total. Placement recommendations use the mean of the four normalized skill percentages with equal 25% domain weights. A domain with no scorable items makes the overall percentage unavailable and routes the result to manual review rather than silently redistributing its weight.

The normalized scoring snapshot records the four 25% weights. Legacy attempts without an explicit weight map use the same equal-weight default. The result stores overall_percentage separately from total_score.

Score bands must be within 0–100, must not overlap, and must increase strictly in CEFR order as score ranges increase. Bands may contain gaps, because an uncovered score deliberately results in manual review.

The band boundaries are configuration inputs, not empirically calibrated CEFR cut scores. Do not claim that the boundaries are validated until a documented standard-setting exercise and external validation evidence exist.

## Item review and pilot evidence

Every question must have two distinct authorized assessment reviewers, other than the test creator, whose latest pre-pilot decisions are approved_for_pilot before a pilot run can open. The test creator is excluded as a conservative author proxy because question-level authorship is not yet persisted. Every recorded reviewer decision must remain approved; a later needs_revision or rejected decision blocks opening.

Pilot analytics report two facility views: all completed first attempts, with omissions scored as zero; and answered responses only, excluding omitted items. Omission count and proportion remain separately visible.

The coverage report distinguishes no completed pilot attempts from descriptive pilot data. Neither status means calibrated or validated. CTT statistics are descriptive evidence for expert review. No minimum sample-size or item-retention threshold is hard-coded here. Correlations, confidence intervals, and item decisions require an assessment specialist to interpret them in context.

## Operational constraints

- Published revisions and attempts remain immutable and pinned.
- Student payloads do not disclose answer keys, CEFR targets, scoring bands, or provisional skill scores.
- Staff result review remains center-scoped and requires a reason when overriding the recommendation.
- No adaptive testing (CAT/IRT), shared cross-test item bank, automatic student certification, or AI semantic grading is introduced in this change.

## External design references

- EnglishScore Core Skills: https://www.englishscore.com/test/core-skills — four domains, adaptive pathways, separate Speaking and Writing tests, and individual skill reporting. We borrow the four-domain framing and skill profile, not the adaptive algorithm.
- EnglishScore Core Skills validity report (February 2026): https://www.englishscore.com/wp-content/uploads/2026/02/ES-Core-Skills-Validity-report-Feb-2026.pdf — test design, constructs, and evidence documentation. This reinforces that an adaptive design cannot be copied without its item bank and validation evidence.
- Cambridge English Placement Test question types: https://support.cambridgeenglish.org/hc/en-gb/articles/360000241043-Cambridge-English-Placement-Test-CEPT-Types-of-CEPT-Questions — reading and listening task formats, including gapped sentences, open gap-fill, extended reading, listen-and-select, and extended listening.
- Moodle Question Bank: https://docs.moodle.org/501/en/Question_Bank — reusable item organization, versions, peer review, usage tracking, facility and discrimination statistics. The current project does not yet have a standalone cross-test item bank; the existing Exercise question model is retained.
- Concerto / Cambridge Psychometrics Centre: https://www.psychometrics.cam.ac.uk/newconcerto — open adaptive-testing and IRT platform. This is a future research reference, not a dependency for the fixed-blueprint release.
- Council of Europe: Relating examinations to the CEFR: https://www.coe.int/en/web/common-european-framework-reference-languages/relating-examinations-to-the-cefr — transparent procedures and cumulative evidence are required; a CEFR label alone does not validate an exam.

## Validation boundary

Automated tests can verify scoring arithmetic, snapshot immutability, authorization, review workflow, API contracts, and reporting calculations. They cannot establish content validity, reliability, CEFR standard setting, fairness across populations, or adequate pilot sample size. Those require representative data and qualified human review.
