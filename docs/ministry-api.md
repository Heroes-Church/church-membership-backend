# Ministry API Phase 2

All paths are relative to /api/v1. Routes require Sanctum and an active,
email-verified account in the configured church. See the
[Phase 3 authorization contract](ministry-rbac.md) for action permissions,
scope requirements and role assignment endpoints.

| Method and path | Input | Success |
| --- | --- | --- |
| GET /ministries | q, status (all, active, inactive), page, per_page | 200, ministry collection |
| POST /ministries | name, optional description | 201, ministry |
| GET /ministries/{ministry} | Ministry ID | 200, ministry |
| PATCH /ministries/{ministry} | name and/or description | 200, ministry |
| PATCH /ministries/{ministry}/status | is_active | 200, ministry |
| GET /ministries/{ministry}/members | q, status (all, active, ended), page, per_page | 200, assignment collection |
| POST /ministries/{ministry}/members | member_id, joined_at, optional role | 201, assignment |
| PATCH /ministries/{ministry}/members/{assignment} | role and/or joined_at | 200, assignment |
| DELETE /ministries/{ministry}/members/{assignment} | Assignment ID | 204, including a retry after ending |
| GET /ministries/{ministry}/interests | q, status (pending, accepted, declined, withdrawn), page, per_page | 200, interest collection |
| POST /ministries/{ministry}/interests | member_id, expressed_at | 201, pending interest |
| PATCH /ministries/{ministry}/interests/{interest} | status | 200, interest |

## Example requests and responses

POST /ministries
```json
{"name":"Fictional Audio Team","description":"Service audio volunteers"}
```

```json
{"data":{"id":12,"name":"Fictional Audio Team","description":"Service audio volunteers","is_active":true,"active_participant_count":0}}
```

POST /ministries/12/members
```json
{"member_id":47,"role":"Volunteer","joined_at":"2026-12-01"}
```

```json
{"data":{"id":31,"ministry_id":12,"member":{"id":47,"first_name":"Fictional","middle_name":null,"last_name":"Volunteer"},"role":"Volunteer","joined_at":"2026-12-01","left_at":null}}
```

POST /ministries/12/interests
```json
{"member_id":47,"expressed_at":"2026-12-01"}
```

```json
{"data":{"id":8,"ministry_id":12,"member":{"id":47,"first_name":"Fictional","middle_name":null,"last_name":"Volunteer"},"status":"pending","expressed_at":"2026-12-01"}}
```

PATCH request examples use {"is_active":false}, {"role":"Coordinator"},
and {"status":"accepted"} for the status, assignment, and interest endpoints.
Lists return Laravel resource pagination with data, links, and meta. Filters
are retained in pagination URLs.

## Validation and behavior

- Names are required on creation, up to 150 characters, and unique per
  church under the database collation. Description is nullable and limited
  to 500 characters. The status endpoint validates a boolean.
- Member IDs are positive integers identifying non-archived profiles in the
  current church. Dates use YYYY-MM-DD and cannot be in the future. Role
  is a nullable participation label of up to 100 characters.
- Ending records the current date and keeps the assignment. Ended rows
  are read-only. A rejoin creates another row and must use a date on or
  after the latest exit. The database enforces one active assignment.
- Inactive ministries remain readable. Ending existing assignments remains
  available. Assignment edits and new assignments or interest writes return
  409 while the ministry is inactive.
- Interest starts pending. Accepting interest changes only its status.
  The Phase 1 unique member/ministry pair allows one interest record.
- Member searches use case-insensitive partial matching by name components.
  Ministry searches match partial names. q is limited to 120 characters,
  page starts at 1, and per_page defaults to 15 with a maximum of 100.
- Responses expose only the member ID and name. Write inputs use validated
  fields. Tenant keys, role grants and church membership status are outside
  the write contract.
- 401 indicates missing authentication. 403 indicates insufficient access.
  404 covers missing, other-church or mismatched nested resources. 409
  indicates a state conflict. 422 includes Laravel field validation errors.
- Successful changes use the existing Audit Trail inside their transaction.
  No-op changes and repeated termination do not add duplicate audit events.

## Rollout and Phase 3

Install the [Phase 1 foundation migration](ministry-foundation.md) and the
[Phase 3 scope migration](ministry-rbac.md) before using these endpoints.
Interest actions require explicit permissions. Public applications remain
out of scope.
