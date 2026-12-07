# Database Schema

MySQL 8, `utf8mb4`. Laravel migrations in `api/database/migrations/` (models in
`api/app/Models/`). Ids are `bigint unsigned`. Times are stored as **Asia/Karachi local
time** (no UTC conversion). Money will be **paisa** in `bigint` columns.

**Foreign keys:** history tables use `RESTRICT` — deleting something that has history is
refused, never cascaded. Configuration (pivot tables, refresh tokens) may cascade.

Framework tables (`migrations`, `cache`, `cache_locks`, `jobs`, `job_batches`,
`failed_jobs`) and Spatie's `permissions`, `model_has_roles`, `model_has_permissions`,
`role_has_permissions` are standard and only summarised below.

## users
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| name | varchar(100) | |
| email | varchar(191) | unique, stored lowercase |
| password | varchar(255) | bcrypt hash; hidden from JSON |
| is_active | bool, default 1 | deactivation bumps `token_version` and revokes refresh tokens |
| token_version | int unsigned, default 0 | carried in access tokens as `tv`; bumped on deactivate, password change/reset, "sign out everywhere" |
| last_login_at | timestamp, null | |
| created_at, updated_at | timestamp | |

## roles · permissions (Spatie Permission, guard `api`)
| Table | Notes |
|---|---|
| roles | `id, name, guard_name, is_system (bool, default 0), timestamps`. `super-admin` passes every check; `is_system` roles can't be renamed or deleted |
| permissions | `id, name (area:action), guard_name, timestamps`; catalogue in `app/Support/Permissions.php` |
| role_has_permissions | role_id → roles, permission_id → permissions (CASCADE) |
| model_has_roles | role_id, model_type (`App\Models\User`), model_id — a user's roles |
| model_has_permissions | direct permissions (unused; everything goes through roles) |

## user_branches
Pivot, primary key `(user_id, branch_id)`, both FKs `CASCADE` — the branches a user works in.

## branches
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| code | varchar(10) | unique, e.g. `BR1` (receipts, documents) |
| name | varchar(100) | |
| type | enum store · warehouse, default store | `warehouse` reserved for a future central store |
| address | varchar(255), null | |
| phone | varchar(30), null | |
| licence_no | varchar(50), null | drug sale licence |
| fbr_pos_id | varchar(50), null | FBR provision, unused yet |
| fbr_enabled | bool, default 0 | FBR provision, unused yet |
| is_active | bool, default 1 | deactivate instead of deleting |
| created_at, updated_at | timestamp | |

## refresh_tokens
One row per issued refresh token. A session is a **family**: each refresh revokes the
presented token (`revoked_at`, `replaced_by_id`) and issues the next in the same family.
Presenting a token that already has `replaced_by_id` revokes the whole family.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | → users | CASCADE |
| family_id | char(36) | session id (UUID); also the `sid` claim of access tokens; indexed |
| token_hash | char(64) | unique; SHA-256 hex — the token itself is never stored |
| client | enum web · android | |
| device_name, user_agent | varchar, null | |
| ip | varchar(45), null | |
| session_started_at | timestamp | copied on rotation |
| created_at | timestamp | |
| last_used_at | timestamp, null | |
| expires_at | timestamp | sliding (30 days), never past `family_expires_at` |
| family_expires_at | timestamp | absolute session limit (90 days from sign-in) |
| revoked_at | timestamp, null | old revoked/expired rows are deleted after a week (`auth:prune-tokens`, daily) |
| replaced_by_id | bigint, null | the token this one was rotated into |

## settings
| Column | Type | Notes |
|---|---|---|
| key | varchar(50) | primary key; `general` |
| value | json | merged over `Setting::DEFAULTS` |
| updated_at | timestamp | |

## activity_logs
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | → users, null | SET NULL; null for failed sign-ins |
| branch_id | → branches, null | SET NULL; the active branch for branch-scoped actions |
| action | varchar(60) | `area.verb`, e.g. `user.updated`; indexed |
| subject_type, subject_id | varchar(60) / bigint, null | e.g. `User`, 12; indexed together |
| description | varchar(255) | human-readable |
| changes | json, null | `{ field: { from, to } }` |
| ip | varchar(45), null | |
| created_at | timestamp | indexed; no updated_at |
