---
id: SITE-001 // ID of the specification to connect spec nodes
type: general // Type of the specification (e.g., general, admin, search, embeddings, parser)
relationships: []
implements_with: {}
acceptance_criteria: []
---

# SPEC_ID. Title

## Status

- Last updated: YYYY-MM-DD
- Related:
  - (other specs)

---

## Summary

1–3 paragraphs describing what this spec covers and where it fits in the system. What the business logic of the features/components covered by the spec.

---

## Goals

- ...
- ...

## Non-goals

- ...
- ...

---

## User-facing behavior

Describe the end-to-end behavior from the user’s perspective.

- What users can do
- What happens after the user takes some specific action
- What success/failure looks like
- Key points of the user flow and experience

**Note:** Provide this section only if there is user-facing behavior to describe.

---

## Admin UI contract

The part of the user-facing behavior that describes the admin UI responsibilities.

- UI surfaces and responsibilities
- State model
- Actions (create/update/delete/move)
- Serialization for save
- Validation rules and UX constraints

**Note:** Provide this section only if there is admin UI behavior to describe.

---

## Frontend/runtime contract

The part of the user-facing behavior that describes the frontend/runtime responsibilities.

- UI of the frontend/runtime components
- UX of the frontend/runtime components
- Enqueued assets (scripts/styles)
- Initialization rules (idempotency, DOM ready, observers)
- Accessibility requirements (ARIA, keyboard handling)
- Progressive enhancement / no-JS fallback

**Note:** Provide this section only if there is frontend/runtime behavior to describe.

---

## Data model

Describe the models of the any data structures used for this feature.

- Data structures and schemas of any entities related to given feature (JSON by default, but can include other formats as needed)
- Storage location(s)
- Derived vs persisted fields
- Backward compatibility / migration notes

**Note:** Provide this section only if there is a data model to describe.

---

## Server-side contract

Describes how the business logic of the feature is implemented at the server side.

- Business logic and responsibilities
- Entry points (hooks/filters, REST endpoints)
- Permissions model
- Sanitization model
- Rendering behavior
- Error handling

**Note:** Provide this section only if there is server-side behavior to describe.

---

## Extensibility

- Stable hooks/filters
- JS globals exposed
- Customization points (what is intended to be overridden)

---

## Performance considerations

- Hot paths
- Caching strategy
- Expected budgets (optional)

---

## Security considerations

- Trust boundaries
- Sanitization/escaping
- Capability checks

---

## Observability / debugging

- Debug logs
- Metrics (if any)
- Recommended dev tooling

---

## Acceptance criteria

A checklist of testable statements.

- [ ] ...
- [ ] ...

---

## Test plan

- Unit tests
- Integration tests (WP REST)
- Manual QA steps

## Open questions / Known issues
