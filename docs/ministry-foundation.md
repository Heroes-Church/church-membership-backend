# Ministry Management Phase 1 physical schema

The checked-out Laravel schema already contained all three ministry tables. This
diagram reflects the existing physical names with the incremental Phase 1
changes. The repository's migrations and local database schema were used as
the physical reference. A standalone physical ERD was unavailable.

```mermaid
erDiagram
    CHURCHES ||--o{ MINISTRIES : owns
    CHURCHES ||--o{ USERS : scopes
    CHURCHES ||--o{ MEMBERS : scopes
    CHURCHES ||--o{ MEMBER_MINISTRIES : scopes
    CHURCHES ||--o{ MEMBER_INTERESTS : scopes
    USERS o|--o| MEMBERS : links_to
    MEMBERS ||--o{ MEMBER_MINISTRIES : participates
    MINISTRIES ||--o{ MEMBER_MINISTRIES : tracks
    MEMBERS ||--o{ MEMBER_INTERESTS : expresses
    MINISTRIES ||--o{ MEMBER_INTERESTS : receives

    CHURCHES {
        bigint id PK
        varchar slug UK
    }
    USERS {
        bigint id PK
        bigint church_id FK
        varchar email
    }
    MEMBERS {
        bigint id PK
        bigint church_id FK
        bigint user_id FK,UK "Nullable"
    }
    MINISTRIES {
        bigint id PK
        bigint church_id FK
        varchar name
        varchar description "Nullable"
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }
    MEMBER_MINISTRIES {
        bigint id PK
        bigint church_id FK
        bigint member_id FK
        bigint ministry_id FK
        varchar role "Optional participation label"
        date joined_at "Nullable for legacy records"
        date left_at "Null while active"
        bigint active_member_id "Generated, NULL for ended rows"
        timestamp created_at
        timestamp updated_at
    }
    MEMBER_INTERESTS {
        bigint id PK
        bigint church_id FK
        bigint member_id FK
        bigint ministry_id FK
        enum status "Provisional, defaults to pending"
        date expressed_at
        timestamp created_at
        timestamp updated_at
    }
```

- Ministry names are unique within a church. Both relationship tables use
  composite foreign keys on church and member or ministry ID. Parent
  deletion is restricted while related records exist.
- The unique participation key uses church, ministry and the generated
  active member ID. Ended records receive NULL and can coexist with a new
  active participation. The interest table retains its existing unique
  member and ministry pair. Acceptance does not create a participation.
- Historical joined dates retain their existing nullability. The date fields
  represent calendar dates. Ministry deactivation preserves assignments and
  interests. Closed participation remains visible through the inactive scope.

## Local rollout

From the backend directory, confirm the target database and take a verified
backup. The development database was left at its existing migration state.

```powershell
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_12_03_000002_extend_ministry_foundation.php
```

To undo this migration when it is the latest migration, stop ministry writes
and run the following command. Rollback refuses before changing the schema if
a member has multiple participation episodes for one ministry or an interest
has a non-pending status.

```powershell
php artisan migrate:rollback --step=1 --path=database/migrations/2026_12_03_000002_extend_ministry_foundation.php
```

The optional demo seeder is separate from the normal seed chain and accepts
only local or testing environments. It creates a single fictional ministry in
the configured church and preserves existing accounts and roles.

## Deferred decisions

Spatie Teams is disabled. Existing Sanctum and Spatie RBAC remain the
authorization system. Review a ministry-to-user scope mapping in Phase 3,
using it only to narrow which ministries an existing permission applies to.
A participation role is a descriptive label. It carries no application
permissions.

Confirm the official roster, participation roles, interest status rules and
whether repeat interest submissions need separate records before exposing
the API. Have the API record actor and changes through the existing Audit
Trail when ministry mutations are introduced. Phase 1 adds no audit system
or public application workflow.
