---
name: product-discovery
description: "Clarify Ecole product requests into verified actors, user workflows, domain rules, acceptance criteria, and scope boundaries before implementation."
---

# Product Discovery Skill

Use for new features, ambiguous requirements, role workflow changes, and product-level bug triage.

1. Inspect the existing route, screen, API, model, and tests.
2. Identify the actor and job-to-be-done using only roles confirmed by code or requirements.
3. Describe current workflow, actual friction, and desired outcome.
4. Map entities, states, transitions, ownership, permissions, and invariants.
5. Cover normal, invalid, duplicate, expired, cancelled, concurrent, and recovery paths as applicable.
6. Define observable acceptance criteria, non-goals, and dependencies.
7. Record assumptions and the cost if wrong.
8. Ask one focused question only when an unknown blocks a materially different choice.

Output: actor, outcome, current behavior, proposed flow, criteria, edge cases, non-goals, dependencies, and unresolved decisions. Do not invent legal rules, pricing policies, user research, customer quotes, or market statistics.
