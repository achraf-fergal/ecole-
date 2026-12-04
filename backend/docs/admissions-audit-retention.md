# Admissions audit retention

Admissions activity rows are append-only. Their foreign keys use `RESTRICT` so deleting a parent cannot silently erase or orphan an internal audit record.

- A lead with activities cannot be deleted. The lead and its audit history must be retained together.
- A center membership referenced as an activity actor cannot be deleted. Membership deactivation preserves attribution; physical removal requires an explicit retention and audit migration.
- A center with leads or activities cannot be deleted. Retaining a center is required to preserve both lead ownership and activity attribution.

Leads can also restrict membership deletion while assigned to that member. Reassign the lead before deactivating or removing that membership. Deactivation is supported by the admissions authorization rules and does not remove historical activity attribution.

These constraints intentionally favor audit integrity over physical deletion. Any future retention or privacy erasure workflow must define an approved archival or anonymization policy and update these constraints deliberately.
