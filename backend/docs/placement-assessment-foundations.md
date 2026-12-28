# Placement Assessment Foundations

## Scope

This implementation keeps the existing shared Exercise, Question, QuestionOption, ExerciseAttempt, ExerciseAttemptAnswer, grader, authoring, and response-rendering infrastructure. Placement remains a separate domain for immutable revisions, assignments, results, stimuli, controlled pilots, and item reviews.

The product is a four-domain Core Skills placement diagnostic: Grammar, Vocabulary, Reading, and Listening. It does not assess Speaking or productive Writing and must not be described as a complete four-skill language proficiency certificate.

## Blueprint and CEFR targets

Every question in a revision submitted for approval or publication must reference an active global CEFR LevelTemplate. Draft authoring can remain incomplete, but the server blocks approval and publication until the target is present and active.

Blueprint v1 preserves the earlier per-skill minimum contract for existing revisions. New tests use Blueprint v2: the matrix is an explicit list of cells, each keyed by \`skill\`, \`cefr_code\`, \`task_type\`, \`question_type\` (the response interaction), and \`stimulus_policy\`, with an exact \`target_count\`. The sum of v2 cell targets must equal the complete test question count; every question must match exactly one declared cell and every cell must reach its exact count before approval or publication. A draft can be saved with no cells while the specification is in progress, but cannot be approved or published until the matrix is complete.

The v2 task taxonomy includes \`selected_response\`, \`true_false\`, \`gap_fill\`, \`open_gap_fill\`, \`word_in_context\`, \`collocation_choice\`, \`read_and_select\`, \`listen_and_select\`, \`extended_reading\`, \`short_listening\`, \`extended_listening\`, \`short_answer\`, and \`other\`, restricted by skill. The UI does not invent numeric level quotas. A defensible matrix needs an assessment specialist to define the target population, test length, level range, task allocation, and content specifications. The pedagogical task type and the response interaction remain separate concepts.

Reading and Listening continue to use revision-pinned shared stimuli. Grammar and Vocabulary cannot be attached to Reading or Listening stimuli.

## Scoring

The raw ExerciseAttempt score remains available as an operational points total. Placement recommendations use the mean of the four normalized skill percentages with equal 25% domain weights. A domain with no scorable items makes the overall percentage unavailable and routes the result to manual review rather than silently redistributing its weight.

The normalized scoring snapshot records the four interim 25% weights. Legacy attempts without an explicit weight map use the same equal-weight default. The result stores overall_percentage separately from total_score. A separate \`skill_score_spread_percentage_points\` is reported as max skill percentage minus min skill percentage only when all four domains have scorable results; it is descriptive and does not alter placement.

Score bands must be within 0–100, must not overlap, and must increase strictly in CEFR order as score ranges increase. Bands may contain gaps, because an uncovered score deliberately results in manual review.

The band boundaries are configuration inputs, not empirically calibrated CEFR cut scores. Do not claim that the boundaries are validated until a documented standard-setting exercise and external validation evidence exist.

## Item review and pilot evidence

Every question must have two distinct authorized assessment reviewers, other than that question's author, whose latest pre-pilot decisions are approved_for_pilot before a pilot run can open. Item-bank imports pin the source revision author into the immutable Placement Test revision snapshot; directly authored and legacy questions conservatively use the test creator as author fallback. An item author cannot submit either a pre-pilot or post-pilot review for that item. Every independent reviewer's latest decision must remain approved; a later needs_revision or rejected decision blocks opening.

Pilot analytics report two facility views: all completed first attempts, with omissions scored as zero; and answered responses only, excluding omitted items. Omission count and proportion remain separately visible.

The coverage report distinguishes no completed pilot attempts from descriptive pilot data. Neither status means calibrated or validated. CTT statistics are descriptive evidence for expert review. No minimum sample-size or item-retention threshold is hard-coded here. Correlations, confidence intervals, and item decisions require an assessment specialist to interpret them in context.

## Operational constraints

- Published revisions and attempts remain immutable and pinned.
- Student payloads do not disclose answer keys, CEFR targets, scoring bands, or provisional skill scores.
- Staff result review remains center-scoped and requires a reason when overriding the recommendation.
- No adaptive testing (CAT/IRT), automatic student certification, or AI semantic grading is introduced in this fixed-blueprint placement release. The item bank is included in this same consolidated Stage 2 delivery, but remains a separately governed authoring domain.

## External design references

- EnglishScore Core Skills: https://www.englishscore.com/test/core-skills — four domains, adaptive pathways, separate Speaking and Writing tests, and individual skill reporting. We borrow the four-domain framing and skill profile, not the adaptive algorithm.
- EnglishScore Core Skills validity report (February 2026): https://www.englishscore.com/wp-content/uploads/2026/02/ES-Core-Skills-Validity-report-Feb-2026.pdf — test design, constructs, and evidence documentation. This reinforces that an adaptive design cannot be copied without its item bank and validation evidence.
- Cambridge English Placement Test question types: https://support.cambridgeenglish.org/hc/en-gb/articles/360000241043-Cambridge-English-Placement-Test-CEPT-Types-of-CEPT-Questions — reading and listening task formats, including gapped sentences, open gap-fill, extended reading, listen-and-select, and extended listening.
- Moodle Question Bank: https://docs.moodle.org/501/en/Question_Bank — reusable item organization, versions, peer review, usage tracking, facility and discrimination statistics. The shared bank in phase 2 follows the stable-entry/version distinction while retaining the existing Exercise question model as the delivery engine.
- Concerto / Cambridge Psychometrics Centre: https://www.psychometrics.cam.ac.uk/newconcerto — open adaptive-testing and IRT platform. This is a future research reference, not a dependency for the fixed-blueprint release.
- Council of Europe: Relating examinations to the CEFR: https://www.coe.int/en/web/common-european-framework-reference-languages/relating-examinations-to-the-cefr — transparent procedures and cumulative evidence are required; a CEFR label alone does not validate an exam.

## Validation boundary

Automated tests can verify scoring arithmetic, snapshot immutability, authorization, review workflow, API contracts, and reporting calculations. They cannot establish content validity, reliability, CEFR standard setting, fairness across populations, or adequate pilot sample size. Those require representative data and qualified human review.


## Shared placement item bank (phase 2)

The item bank is a center-scoped authoring and governance layer over the existing Question and ExerciseAttempt engine. It does not introduce a second question renderer or grader.

### Item identity, versioning, and provenance

- \`placement_item_bank_entries\` represent the stable bank item identity: center, language, title, creator, and lifecycle status.
- \`placement_item_bank_revisions\` preserve versioned item metadata and a content snapshot: assessment domain, target CEFR template, response type, task type, learning objective, CEFR descriptor, prompt, answer configuration, options, stimulus, source/attribution, rights, and accessibility notes.
- \`placement_item_bank_reviews\` is an append-only, revision-specific reviewer history with reviewer identity, round, checklist, decision, note, and timestamp.
- Each imported Question stores \`source_placement_item_bank_revision_id\`. The Placement Test revision snapshot also retains the source revision ID, so later changes to the bank cannot rewrite the provenance of an earlier test.
- The bank keeps source licensing and attribution as author-provided records; the software does not determine whether a license claim is legally valid. The item display title is also frozen into each revision snapshot so later title changes do not rewrite the label of historical versions.

### Approval and reuse lifecycle

An item starts as a draft. The author cannot review their own item. Two distinct assessment reviewers must review the same exact revision, and the latest decision from each must be approval. An approval decision is blocked while any checklist criterion is marked as needing attention. Editing creates a new draft revision; approved/superseded/retired revision content is immutable. Retiring an entry prevents future reuse but keeps its history.

The latest approved revision for an active entry remains reusable while a newer draft is being authored or reviewed. When the newer revision passes the same approval gate, it becomes the latest approved version and the former approved version is marked superseded. Only the latest approved revision and a matching test language can be imported. Import is limited to a draft placement test. It copies the item into the existing Exercise Question model, retains the source revision ID, and clones the stimulus into destination-owned storage. Identical normalized stimulus content is reused across both one import batch and later import batches into the same draft Exercise. Listening audio is copied into destination-owned private storage once per distinct stimulus, and the copy is re-verified with SHA-256 before the question is linked. This avoids test-to-test media coupling. Imported questions remain editable as part of the draft test; the source bank revision remains unchanged.

The usage count currently counts destination Question records referencing that source revision. It is not a student exposure count, last-used timestamp, or item security/leakage metric. Item-bank browsing is currently bounded to 200 entries rather than cursor-paginated; before the bank grows beyond that operational envelope, the API and UI should adopt server-side filters plus cursor/page metadata.

Stimulus content is version-pinned inside each item revision rather than represented by an independent bank-level Stimulus identity. During import, identical stimulus revisions are deduplicated into one test-owned stimulus within the destination Exercise, including across later import requests. Independent editing/versioning of a passage used by many bank items remains a future schema enhancement.

### Comparison with external assessment systems

- Moodle's question-bank design separates a stable bank entry from versioned question content and distinguishes questions from their placement/reference inside an assessment. This implementation follows that separation conceptually, but keeps its initial domain-specific schema smaller and center-scoped. It does not yet implement Moodle's full category, tag, random-question, or cross-context behavior.
- 1EdTech QTI 3.0 provides an interoperability model for assessment items, tests, results, and stimulus/interaction content. This phase uses the application's existing native Question schema and JSON snapshots; QTI import/export is deliberately not claimed. A QTI 3.0 exchange adapter is a separate integration milestone, with mapping tests for item body, response declaration, response processing, shared stimulus, media, and accessibility metadata.
- Cambridge/Pearson-style assessment development treats review, field testing, item statistics, and expert decisions as connected but distinct stages. The bank's two-reviewer workflow is a content-quality gate, not psychometric certification. Facility and item-rest metrics remain descriptive pilot evidence; no automatic retention threshold, difficulty calibration, DIF analysis, IRT parameter, or adaptive selection is inferred from them.
- Council of Europe CEFR linking guidance requires a transparent documented linking process. The bank stores a target CEFR template and an authored descriptor to make the intended construct visible; neither field independently proves alignment or establishes a validated score cut.

### Deliberate scope limits

- No real operational content is seeded. Demo fixtures and test cases are not a language assessment item bank.
- The CEFR descriptor is a working author specification, not a copied official descriptor catalogue or validated level assignment.
- No QTI import/export, Moodle interoperability, CAT/IRT, automatic test assembly, semantic search, duplicate detection, DIF/bias analysis, student exposure security, or automated content generation is included.
- The first editor supports the shared engine's current question types. Short-answer and cloze response configurations are entered as JSON using the existing grader contract; a visual structured editor and item preview are usability improvements for a later increment.
- Task-type classification describes the assessment activity, while \`question_type\` describes the machine-scored response interaction. The pair is stored in the question snapshot and used in blueprint conformance and pilot breakdowns.
- Listening audio is stored privately, validated by MIME/extension/size and SHA-256 integrity before approval, and previewed through short-lived signed URLs.
- Speaking and productive Writing remain outside this four-domain release.

### Operational acceptance

The automated acceptance suite covers independent-review quorum, author exclusion, immutable revision history, cross-center isolation, current approved revision imports, and source provenance. CI must also exercise both SQLite test migrations and the MySQL 8 production-acceptance migration path. These checks prove workflow and persistence contracts, not assessment validity or fairness.

