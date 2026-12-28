# English A1–A2 Placement Content — Internal Pre-review (v0.2.0)

**Status:** Internal desk review only — NOT an item approval, expert review, cognitive try-out, pilot, or CEFR validation.  
**Content source:** `backend/database/content/placement/english-core-skills-a1-a2-pilot-draft-v0.2.json`  
**Review basis:** Static inspection of the 16 prompts, keys, distractors, skill/task labels, CEFR working references, and four stimuli. No learner data, audio files, or independent language-assessment reviewer decisions were available for this review.

## 1. Executive decision

**Decision: retain the pack in Draft; do not publish or use it for operational placement.**

The pack is structurally coherent as a first authoring tranche. It contains 16 single-choice items: four per skill, with two A1 and two A2 target hypotheses per skill. The four Reading/Listening stimulus objects embedded in the items match their top-level shared-stimulus definitions in the current JSON. Each item has an objective, a working CEFR reference, a keyed answer, an explanation, and a distractor rationale.

The major limitation is construct coverage, not JSON consistency. This is a small content prototype, not a representative test form. Grammar/Vocabulary are measured through selected-response recognition; Reading items mainly locate explicit details; Listening items mainly retrieve stated details. There is no Speaking or productive Writing evidence, no operational scoring policy, no validated cut score, no recorded Listening audio, and no human approval record for the exact immutable item revisions.

No key has been changed by this desk review. A suggested revision below is a question for the item author and independent reviewers, not an instruction to mutate approved content.

## 2. Structural checks

| Check | Result | Interpretation |
|---|---|---|
| Total item count | 16 | Matches pack blueprint |
| Grammar / Vocabulary / Reading / Listening | 4 each | Balanced by count only |
| A1 / A2 within each skill | 2 each | Two items per cell are not enough for stable skill-level measurement |
| Response interaction | 16 single-choice items | Consistent, but narrow |
| Unique keyed option | 1 per item | JSON structure is valid; answer key still needs independent verification |
| Shared Reading/Listening stimuli | 4 | Two questions are linked to each stimulus |
| Embedded vs top-level stimulus content | 8/8 match | No static content divergence detected |
| Listening asset state | Both `not_recorded` | Listening cannot yet be reviewed as delivered audio |
| Operational scoring | Not defined in pack | No percentage, pass mark, or cut score may be inferred from this pack |
| Human approvals | Not evidenced | All items remain Draft |

## 3. Item-by-item desk review

The labels below are provisional review prompts. Only a qualified independent reviewer can mark an item Satisfied, Needs attention, or Not applicable in the Item Bank.

### Grammar

| Item | Initial observation | Risk to investigate | Recommended reviewer action |
|---|---|---|---|
| EN-G-A1-001 — A1 possessive determiner | The key “my” is syntactically defensible before “school bag”. “Mine”, “me”, and “I” represent distinct form/role confusions. | “me” and “I” may be too obviously incompatible; performance may depend on noticing the gap position rather than applying a meaningful grammar choice. | Confirm that the distractors reflect plausible learner errors for the actual target population. During the cognitive try-out, ask what each option means and why it was rejected. |
| EN-G-A1-002 — A1 present form of *be* | “The children” gives a clear plural subject and “are” is the only grammatical option. | “am” and “be” may be low-functioning distractors; the item may provide little diagnostic information beyond basic agreement recognition. | Check distractor plausibility and whether the target is appropriate at the intended A1 boundary. Inspect option selection in a later pretest. |
| EN-G-A2-001 — A2 past simple | “Last Sunday” creates a clear past-time context; “visited” is correct. | The explicit time marker plus a regular verb may make the item easier than the A2 target claim suggests. The alternatives mostly test verb-form recognition. | Ask reviewers whether the item elicits the intended A2 grammatical control or only recognition of an obvious tense cue. Do not raise difficulty merely for variety; match the specified construct. |
| EN-G-A2-002 — A2 quantifier | “Water” is uncountable in this context; “much” is correct. | The item tests a narrow countability contrast. “Few” and “several” may be implausible in this sentence; the distractor set could make the answer obvious. | Verify that language in all options is accessible and that the item reflects the intended A2 specification. Review distractor behaviour empirically later. |

### Vocabulary

| Item | Initial observation | Risk to investigate | Recommended reviewer action |
|---|---|---|---|
| EN-V-A1-001 — A1 *ticket* | The station context is familiar and the alternatives distinguish related concepts. | “A pass that allows you to travel by train” may be interpreted as a travel pass rather than an individual ticket. The definition may be narrower or broader than the target word depending on local usage. | Have reviewers check whether “ticket” is the uniquely defensible term in the specified context and whether the definition should refer to permission/evidence for one journey rather than a pass. Check local varieties of English. |
| EN-V-A1-002 — A1 *next to* | “Beside” is a clear synonym; other options describe distinct spatial relations. | The item is extremely short and may test synonym matching rather than interpretation in context. | Confirm that this is intentional for the early A1 tranche. A later form should vary task demands only if the construct blueprint requires it. |
| EN-V-A2-001 — A2 *make an appointment* | The collocation is conventional and the dentist context is familiar. | The alternatives “do / take / put” may be obviously wrong in this exact phrase; an item may measure collocation recognition, but not necessarily broad vocabulary range. | Confirm the task is explicitly classified as collocation knowledge, and inspect whether distractors represent realistic learner confusions. |
| EN-V-A2-002 — A2 *refund* | The hotel-cancellation context is a plausible everyday transaction; the key is clear. | The phrase “refund your money” makes the meaning relatively transparent. The definition answer may be a paraphrase-recognition task rather than deeper contextual inference. | Keep the intended claim modest: common transactional vocabulary recognition. Ask reviewers whether the prompt supplies enough but not excessive semantic support. |

### Reading

| Item | Initial observation | Risk to investigate | Recommended reviewer action |
|---|---|---|---|
| EN-R-A1-001 — A1 personal message: place | The item asks for a stated meeting location in a short personal message. The key matches the stimulus. | The correct option repeats almost the same phrase as the stimulus; this is a direct location scan, not a broader reading process. | Confirm that the target is the CEFR Reading correspondence descriptor cited. Record whether the question tests locating explicit information rather than a broader reading claim. |
| EN-R-A1-002 — A1 personal message: requested object | The message distinguishes the notebook Anna already has from the English book Lena should bring. | The question is answerable by locating one explicit request. The notebook is a useful near-miss distractor, but the remaining objects are not strongly grounded in the text. | In cognitive try-out, verify that learners correctly distinguish “I have your notebook” from “Please bring the English book”. Confirm distractors do not depend on outside knowledge. |
| EN-R-A2-001 — A2 course notice: schedule change | The notice states Tuesday instead of Monday, with a clear change. | The phrase “instead of Monday” makes the answer direct and the text is short. It is not an extended-reading task. | Retain `read_and_select` rather than `extended_reading`. Review whether the item fits the intended A2 overall-reading descriptor and candidate population. |
| EN-R-A2-002 — A2 course notice: requirement | The question asks for a practical item to bring; the computer option is a meaningful distractor because computers are provided. | “Bring your own headphones” is directly stated. The item relies on locating one explicit instruction in a short notice. | Confirm the cognitive demand and the status of “headphones” for the intended population. Test whether the wording is understood without translation or facilitator help. |

### Listening

| Item | Initial observation | Risk to investigate | Recommended reviewer action |
|---|---|---|---|
| EN-L-A1-001 — A1 room number | The transcript includes a single room number in a short personal message. | Transcript inspection cannot establish intelligibility, number discrimination, accent, pace, audio quality, or whether the recording inadvertently stresses the key. | Do not approve from transcript alone. Review the actual licensed recording and transcript parity; test through the intended player and replay policy. |
| EN-L-A1-002 — A1 requested object | The message requests a notebook and the distractors are familiar study objects. | Audio comprehension is untested because the recording does not yet exist. “Notebook” pronunciation and signal clarity must be checked. | Record the audio, verify every spoken word, then run a learner try-out without interrupting playback. |
| EN-L-A2-001 — A2 reason for bus-stop change | “Because of road works” is the stated reason in the announcement. | The answer option repeats the spoken phrase; this is direct detail retrieval. The actual announcement could include prosody or emphasis that gives away the key. | Review the recording at normal delivery speed. Ensure the speaker does not unnaturally stress the answer and that no second cause is implied. |
| EN-L-A2-002 — A2 delay | The question targets a precise time quantity stated in the same announcement. | The item may primarily test number recognition; the transcript cannot show whether “ten” is audible or confused with another number. | Verify number intelligibility, recording speed, and distractor plausibility in audio review and cognitive try-out. |

## 4. Cross-item and construct findings

### 4.1 The current tranche is not a complete placement test

Four items per skill, with only two at each target level, cannot support stable estimates of separate skill ability or reliable A1/A2 classification. A learner's single response can change a skill percentage by 50 percentage points in this tranche. The content brief already warns against interpreting these items as operational scores.

**Action:** define the intended decision and level range before expanding the bank. Use a content blueprint that specifies constructs, tasks, stimuli, item counts, timing, and level coverage. Do not add arbitrary quotas or inflate item counts without a measurement rationale.

### 4.2 Skill coverage is narrower than the domain labels may suggest

- Grammar and Vocabulary are selected-response recognition of language knowledge, not productive use.
- Reading mainly assesses retrieval of explicit information in short texts; no inference or discourse-level evidence appears in this tranche.
- Listening mainly assesses explicit detail and number retrieval; no audio exists yet.
- Speaking and productive Writing are absent.

**Action:** make the product's claim explicit. It can become a four-domain receptive/knowledge diagnostic, but not a complete language proficiency examination or a four-skill CEFR certification.

### 4.3 The two target levels are hypotheses

A descriptor citation and author rationale do not prove that an item is empirically A1 or A2. The task may be easier or harder than the stimulus text, and the candidate's success may depend on test-taking cues.

**Action:** two qualified reviewers independently inspect each exact immutable revision. Then run cognitive try-outs. Only after content revisions and a justified quantitative design should item statistics, reliability, classification consistency, standard setting, and external validation be considered.

### 4.4 Shared stimuli are internally consistent but not yet production-ready

All eight questions that use Reading or Listening have stimulus content matching the top-level shared stimulus definitions. This is a positive structural check; it does not establish rights, accessibility, authenticity, or audio quality.

**Action:** review each stimulus jointly with both linked questions. Any change to the passage, script, recording, or question must create a new revision and trigger renewed review.

## 5. Material blockers

1. Centre academic lead must confirm target population, age range, language-learning context, and intended placement decision.
2. Institution must confirm ownership/licensing and distribution rights for each text and recording.
3. Both Listening recordings must be created or commissioned, stored privately, verified by checksum, and checked by a reviewer against the exact transcript.
4. Two authorized, independent reviewers who are not the item author must approve each exact item revision using the published rubric.
5. Learner cognitive try-out needs voluntary informed consent, anonymous participant codes, a retention policy, and a facilitator. No such sessions have been evidenced.
6. A quantitative pretest/pilot requires a sampling and analysis plan that fits the intended decisions. No universal sample-size shortcut is appropriate.
7. There is no operational score-band policy, standard-setting record, or external validation evidence.

## 6. Required next actions

| Sequence | Action | Evidence required to close |
|---|---|---|
| 1 | Confirm use, target population, and age range | Signed centre academic specification |
| 2 | Resolve content ownership/licence | Source/rights register with permission |
| 3 | Record both Listening stimuli | Private audio objects, metadata, checksum, transcript-parity review |
| 4 | Assign two independent reviewers per immutable item revision | Two item-level decisions and notes for every revision |
| 5 | Revise items and create new immutable revisions where required | Change log and renewed approvals |
| 6 | Conduct cognitive try-outs | Anonymised session sheets, observed issues, decisions, limitations |
| 7 | Design the quantitative pretest/pilot | Sampling rationale, fixed form, scoring, missingness, uncertainty and analysis plan |
| 8 | Standard setting and external validation | Qualified expert record, external evidence, documented limits |

## 7. Guardrails

- This document is not an approval record and must not be written into the Item Bank as an expert decision.
- Do not alter the v0.2.0 pack based solely on this desk review. Create a new pack/version only after the author and independent reviewers agree.
- Do not present a small cognitive try-out as a statistical pilot.
- Do not infer CEFR cut scores from the synthetic browser tests or from the 16-item content tranche.
- Do not expose keys, staff transcripts, or internal review notes in the student-facing experience.
- Do not call the audio “recorded” until real private media files exist and have passed review.

## 8. References already associated with this pack

- Council of Europe, *CEFR Companion Volume* (2020), pages and scales recorded per item.
- Council of Europe / ALTE, *Manual for Language Test Development and Examining* (March 2026), referenced in the Validation Plan.
- Cambridge English Research Group, test development and validation cycle, referenced in the Validation Plan.
- AERA, APA, and NCME, *Standards for Educational and Psychological Testing*, referenced in the Validation Plan.
