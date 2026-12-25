# Placement Assessment Validation Plan

**Status:** Planned validation programme. This document is not evidence that CEFR alignment, score boundaries, or psychometric quality have already been established.

## 1. Intended use and claims

Release 1 is a four-domain Core Skills placement diagnostic covering Grammar, Vocabulary, Reading, and Listening. Its intended use is internal course placement and diagnostic discussion by a language centre.

It is not a complete language-proficiency certificate: Speaking and productive Writing are not assessed. It must not be marketed as an official CEFR certificate or as a Council of Europe-approved examination.

The CEFR is a descriptive, non-prescriptive framework. The Council of Europe explicitly states that it does not verify or validate the quality of the link between an individual examination and CEFR levels. Responsibility for the evidence and fairness of a local test remains with its developer and users.

## 2. What the current automated evidence establishes

The current Playwright lifecycle proves that the software can:
- create a four-domain test through the centre-admin UI;
- create and attach shared Reading and Listening stimuli;
- save an exact Blueprint v2 distribution;
- require independent item approvals before pilot/publication;
- publish, assign, start, save, resume, submit, and retake;
- calculate the configured score and preserve separate skill scores;
- route a score in an uncovered band to manual review;
- keep provisional internal results hidden from the student;
- record a reviewer-confirmed level and audit note;
- report first attempts, retakes, incomplete attempts, usage, and attempt-level exposure separately;
- block post-pilot item review while linked attempts are still in progress.

These are software and workflow claims. The synthetic E2E fixture uses one question per skill; it is not a representative candidate sample and cannot establish reliable skill sub-scores, CEFR cut scores, or population-level item quality.

The 25% / 50% / 100% scores and 0-20 / 50-100 score bands used in the E2E fixture are deliberately synthetic test values. They are not proposed operational CEFR boundaries.

## 3. Validation model

Use a cyclical programme rather than a one-time sign-off. The programme should progress through specification, familiarisation, expert review, pretesting, piloting, standard setting, empirical validation, operational monitoring, and revision.

### Gate A — Construct and use specification

Before writing operational items, record:
- target population, age range, language background, educational context, and intended course-placement decisions;
- what each of the four domains means in this test and what it does not measure;
- intended CEFR range and which boundaries the test is expected to distinguish;
- test length and expected administration time;
- task families, response interactions, stimuli, content domains, and cognitive processes;
- how each skill score and the overall profile will be reported;
- consequences of a borderline or incomplete result and when manual review is required.

Do not assume that a percentage score is itself a CEFR level. Define the score interpretation and evidence required for each intended use.

### Gate B — Item-writing specifications and CEFR familiarisation

Every operational item should have a reviewable specification containing:
- skill and target CEFR level;
- one or more relevant CEFR scale/descriptor references and a rationale for the mapping;
- learning objective and intended communicative competence or language knowledge;
- task type, response interaction, and stimulus policy;
- expected cognitive process (for example, locating explicit information, inference, lexical discrimination, grammatical form selection);
- target text/audio characteristics, vocabulary range, length, accent/register, and topic assumptions where relevant;
- answer key, distractor rationale, scoring rule, expected difficulty, and expected time;
- source, attribution, licence, and provenance of text/audio content;
- accessibility and fairness considerations, including construct-irrelevant background knowledge.

Authors and reviewers need familiarisation with the CEFR descriptors and the test specifications. Familiarisation should use anchor descriptors and reviewed sample items before operational approval. A target code alone is not evidence of alignment.

### Gate C — Independent content review

Keep the existing two-person independent review rule. The reviewers must not be the item author and must record item-level decisions and notes.

The existing checklist categories should be interpreted consistently:
1. content accuracy;
2. CEFR/construct alignment;
3. task validity and clarity;
4. answer key/scoring correctness;
5. distractor quality;
6. language quality;
7. fairness and accessibility;
8. source rights and attribution.

For every item, reviewers should answer:
- What specific descriptor or construct is being assessed?
- Does the task actually elicit evidence for that descriptor?
- Could a learner answer correctly through a cue, test-wiseness, or background knowledge unrelated to the target?
- Are distractors plausible and unambiguous?
- Is the stimulus appropriate in language level, length, register, accent, and cultural assumptions?
- Is the scoring rule reproducible?

Store the original item, each review decision, requested revision, final approved version, reviewer identity, date, and rationale. Any material change to an item must trigger another review of the revised content.

### Gate D — Cognitive try-out and pretest

Before a statistical pilot, test draft items with learners who resemble the intended population. Use think-aloud or short cognitive interviews to identify:
- confusing instructions or UI language;
- unexpected interpretations of prompts;
- unfamiliar vocabulary or cultural knowledge unrelated to the construct;
- audio playback or stimulus-access problems;
- distractors that are ambiguous or accidentally reveal the key;
- timing and navigation issues.

These sessions are qualitative diagnostics, not a substitute for a representative quantitative pilot. Record the candidate profile, item version, observed issue, and decision to retain, revise, or remove each item.

### Gate E — Quantitative pilot and item analysis

Recruit a pilot population that resembles the actual candidates. Plan the sample around the intended score interpretation and the precision required for each analysis. Include candidates across the intended proficiency range and enough representation near each proposed boundary. Record sampling limitations and missing or incomplete attempts.

Do not hard-code a universal sample-size rule. The ALTE Manual illustrates why: for an item facility estimate of 0.81, its example 95% confidence interval is approximately 0.59-0.93 at n=20, versus 0.75-0.86 at n=200. For an estimated point-biserial correlation of 0.30, its example interval is approximately 0.03-0.53 at n=50 and 0.22-0.38 at n=500. These are illustrations of uncertainty, not universal minimum sample sizes.

The analysis report should include:
- item facility with confidence intervals;
- item-rest/point-biserial discrimination with confidence intervals;
- option/distractor endorsement by performance group;
- omissions and unanswered-response patterns;
- first-attempt analysis separately from retakes;
- candidate exposure separately from bank usage and completed responses;
- skill-level score distributions and overall-score distribution;
- reliability estimates appropriate to the test design and their standard errors/limitations;
- classification consistency or uncertainty around score boundaries;
- DIF/fairness checks when the sample and group sizes support them;
- version, sample, exclusions, missingness, and analysis code/procedure.

Do not interpret a single item's 100% facility in a synthetic E2E test as evidence that it is easy or valid. With one question per skill, the skill percentage can only be 0% or 100%; the E2E test is verifying data flow and scoring logic, not estimating a stable ability score. Operational skill subscores require multiple suitable items per domain and adequate measurement precision.

Do not choose Cronbach's alpha automatically without considering whether its assumptions and the test structure make it appropriate. The reliability method must be selected and justified by an assessment specialist.

### Gate F — Standard setting and external validation

The current score bands are configuration inputs and must remain labelled provisional until justified by evidence.

For each skill component, convene qualified language-assessment experts who are familiar with the target CEFR descriptors, the test construct, the item specifications, and the intended use. Select and document an appropriate standard-setting method for the item and response formats (for example, a suitable Angoff or Bookmark procedure for objective items, or a contrasting-groups approach where defensible). Record:
- expert recruitment and qualifications;
- familiarisation and training materials;
- independent first-round judgements;
- discussion, empirical feedback, and subsequent rounds;
- rationale for each cut score and uncertainty around the decision;
- differences between component-level standards and the overall placement policy.

Set standards for skill components separately before deciding how to summarise an uneven skill profile. The product's interim equal 25% weighting is a policy choice, not a validated psychometric fact. The overall level policy must be justified, documented, and tested for cases where skills differ materially.

Seek external evidence using an established aligned assessment, appropriately trained expert judgements, and/or other relevant criterion evidence. Evaluate whether the local test's score interpretations behave as expected for the actual target population and intended placement decisions.

Do not claim CEFR alignment merely because items are tagged A1, B1, etc. Do not claim certification or official endorsement.

### Gate G — Operational monitoring and revision

After operational release:
- monitor score distributions, item facility, discrimination, omissions, exposure, and review outcomes by immutable revision;
- watch changes by centre, cohort, language background, delivery device, and relevant demographic groups where lawful and ethically appropriate;
- investigate item drift, possible DIF, unusual response patterns, and score-boundary instability;
- monitor manual-review frequency and reviewer agreement;
- retain the evidence and rationale for every item revision and every change to score boundaries;
- repeat validation work when the construct, population, task format, scoring, test length, or intended use changes materially.

## 4. Reporting policy

Every report should distinguish:
- raw score and percentage;
- separate skill profile;
- automated recommendation, if any;
- manual-review-required state;
- reviewer-confirmed level and audit note, if reviewed;
- revision/version and score-band policy used;
- intended use and limitations.

An uncovered score band, insufficient evidence, or incomplete attempt must not be silently converted into a CEFR level. The result should remain pending/manual-review-required until the authorised process resolves it.

Candidate exposure in the current product refers to an attempt-level delivery snapshot. It does not mean that the candidate visibly viewed, listened to, or spent time on each question. Do not label it as view-time or dwell-time analytics.

## 5. Release gates

A test revision may move through these evidence states:
- **Draft:** specification and authoring are in progress.
- **Content-reviewed:** required independent item reviews are complete.
- **Pilot-ready:** blueprint and governance requirements pass; pilot population and analysis plan are approved.
- **Pilot-complete:** pilot data, exclusions, item statistics, uncertainty, and reviewer decisions are documented.
- **Operationally approved for placement use:** standard setting, external validation, fairness review, and reporting policy have been reviewed and approved by qualified humans.

Passing CI, Playwright, or item-review workflow gates does not automatically satisfy the operational approval gate. A small synthetic browser fixture cannot be used as psychometric evidence.

## 6. Roles and deliverables

- **Language assessment / CEFR specialists:** construct definition, descriptor mapping, item review, familiarisation, and content decisions.
- **Psychometric / measurement specialist:** sample design, reliability, uncertainty, item analysis, standard setting, and external validation.
- **Centre academic lead:** intended use, course placement consequences, target population, and operational approval.
- **Engineering / QA:** immutable provenance, reproducible scoring, privacy, test delivery, auditability, and evidence capture.
- **Accessibility / fairness reviewer:** device and assistive-technology checks, language accessibility, and bias/fairness concerns.

Required deliverables are the approved construct/specification, item review records, pretest notes, pilot dataset and analysis report, standard-setting record, external-validation summary, and signed operational-use decision.

## 7. References

- Council of Europe, CEFR framework and disclaimer about examination/CEFR linkage: https://www.coe.int/en/web/common-european-framework-reference-languages/introduction-and-context
- Council of Europe / ALTE, *Manual for Language Test Development and Examining* (March 2026): https://www.coe.int/en/web/common-european-framework-reference-languages/language-test-development-manual
- Cambridge English Research Group, test development cycle and validity/validation: https://www.cambridgeenglish.org/english-research-group/validity-and-validation/testcycle.aspx
- Cambridge English Placement Test overview: https://www.cambridgeenglish.org/find-a-centre/exam-centres/support-for-centres/placing-students-in-the-right-exam/
- AERA, APA, and NCME, *Standards for Educational and Psychological Testing*: https://www.testingstandards.net/
