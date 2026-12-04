# Phase 3 ministry authorization

Phase 3 keeps Sanctum, Spatie's web guard, the existing custom role catalog,
and Audit Trail. Spatie Teams remains disabled. A ministry role assignment
binds a same-church user and a church-prefixed custom Spatie role to one
ministry. The role's current Spatie permissions are read on each scoped
request. A scope assignment does not add the role to the user's global roles.

## Registry and endpoints

All routes are under /api/v1. Each capability is enforced by AuthorizeMinistry
and MinistryPolicy. The existing endpoint-alias creator continues to accept
only routes approved by RouteAccess. Ministry actions are fixed catalog
entries. The names below are offered to authorized delegators who already hold
the corresponding church-wide capability.

| Permission | Supported route |
| --- | --- |
| ministries.view | GET /ministries and GET /ministries/{ministry} |
| ministries.create | POST /ministries |
| ministries.update | PATCH /ministries/{ministry} |
| ministries.deactivate | PATCH /ministries/{ministry}/status |
| ministries.members.view | GET /ministries/{ministry}/members |
| ministries.members.assign | POST /ministries/{ministry}/members |
| ministries.members.update | PATCH /ministries/{ministry}/members/{assignment} |
| ministries.members.remove | DELETE /ministries/{ministry}/members/{assignment} |
| ministries.leaders.view | GET /ministries/{ministry}/role-assignments |
| ministries.leaders.assign | POST /ministries/{ministry}/role-assignments and DELETE /ministries/{ministry}/role-assignments/{scope} |
| ministries.interests.view | GET /ministries/{ministry}/interests |
| ministries.interests.create | POST /ministries/{ministry}/interests |
| ministries.interests.update | PATCH /ministries/{ministry}/interests/{interest} |

The role-assignment list returns Laravel pagination with assignment IDs,
ministry IDs, user IDs, and role IDs. POST accepts positive integer user_id
and role_id. It returns data with the assignment and HTTP 201. Repeating the
same assignment returns HTTP 200. DELETE returns HTTP 204. A scope ID belonging
to a different ministry returns HTTP 404. Audit entries include the actor,
ministry, user and role IDs. Permission edits remain recorded by the existing
RBAC Audit Trail.

## Authorization and rollout

- A signed-in account must be active, verified, and in the configured church.
  An archived member profile also makes its account ineligible for this API.
- Church-wide access requires both ministries.church-wide and the action
  permission. Creating ministries requires church-wide access because no
  ministry exists yet. The scope marker is intentionally excluded from the
  delegable catalog. A trusted operator must explicitly bootstrap it and the
  required ministry action permissions on a designated account through Spatie.
- Delegation also requires the existing web-guard Admin role, roles.manage,
  and church-wide ministries.leaders.assign. An administrator can delegate
  only ministry actions they already hold, using a church-local custom role
  containing scoped ministry permissions. Self-grants are forbidden.
- Ministry scope and church membership, participation, participation labels,
  and global application roles are independent. Revoking a scope or editing
  its role takes effect on subsequent requests without requiring token refresh.
- Apply the Phase 1 foundation migration first, then apply
  2026_12_03_000003_create_ministry_role_assignments.php with Laravel migrate.
  Back up and verify the database target before rollout. The new migration
  registers permissions without granting them to any account or role.

## React integration

Use the auth/me can_access_ministries flag for navigation. Load GET /ministries
as the server-filtered directory and use its capabilities map for the create
control. GET /ministries/{ministry} returns the per-ministry capabilities map
with exact permission names as keys. Fetch each nested collection from its
ministry path and handle 401, 403 and 404 responses.
Use Roles & Permissions to create custom role definitions, then use
role-assignments for the ministry binding. The list returns account and role
labels and a per-assignment can_revoke flag. GET
/ministries/{ministry}/role-assignments/options?q=... returns eligible accounts
and delegable custom roles. GET /ministries/{ministry}/eligible-members?q=...
returns a limited set of non-archived member profiles to staff authorized to
assign participants or record interests. Both searches require at least two
characters and expose IDs and names only. The API independently validates
every submitted selection.

## Authorization test matrix

| Identity | Expected behavior |
| --- | --- |
| Explicitly authorized church administrator | Can list and delegate covered abilities. Foreign church resources and foreign custom roles are excluded. |
| Admin without scope | Gets 403 for ministry access and delegation. |
| Scoped manager and reader | Can assign participants in the management ministry and read the other. An unassigned ministry is forbidden. |
| Guest participant | Participation does not grant any ministry administrative action. |
| Revoked scope or permission | Subsequent API requests are denied while the user's other valid scopes continue to work. |
| Unauthorized delegation | Self-grants, unsupported permission aliases, foreign scopes, and capability escalation are denied. |
