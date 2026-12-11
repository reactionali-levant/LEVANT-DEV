# Platform access: roles, permissions and account scope

The administration API for platform roles, person-level permission overrides,
the central access summary and account scope — `/api/platform/admin/access/*`
and `/api/accounts/access/*`. The model behind it (one precedence,
`PlatformPermissionService::decide()`, `EXPLICIT_ONLY` keys, roles as bundles)
is [ARCHITECTURE.md](../project/ARCHITECTURE.md) § 4.

The delegated Intake identity keys (Operators, Supervisors, Senders) are in
[INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md). Login, two-factor and
pairing endpoints have no section yet: the auth each audience uses is in
[`.claude/rules/api-contract.md`](../../.claude/rules/api-contract.md), and
every route's authorization decision is in
[ROUTE_AUTHORIZATION_AUDIT.md](../security/ROUTE_AUTHORIZATION_AUDIT.md).
Error codes: [ERROR_CODES.md](ERROR_CODES.md).

## Deleting a user — `GET /api/platform/admin/users/{id}/deletion-impact`, `DELETE /api/platform/admin/users/{id}`

Admin group; the delete on fresh 2FA. Refused for oneself (`cannot_self`) and
for an active account (`must_disable_first` — disabling is where the last
permission manager is protected). `UserDeletionService` decides the rest.

- **Refuses only live work** (`user_delete_blocked`, 409, counted `blockers`),
  never history. See [ERROR_CODES.md](ERROR_CODES.md) for the reasons.
- **The account becomes a tombstone.** `users.deleted_at` is set and the row is
  kept, so every reference — requests filed or updated, approvals,
  conversions, imports, announcements, reconciliations, supplier answers —
  still names the person.
- **Removed:** the address (replaced by an unroutable
  `deleted-…@deleted.invalid`), the password, tokens and pairing codes,
  sessions, 2FA and recovery codes, the Telegram link, mailbox access, scope
  grants, explicit permissions, pending invitations they issued, and an
  unfinished bot conversation on their chat. The address and the chat are free
  for somebody new.
- **Retired:** each Intake identity through its own service — Sender and
  Supervisor `setActive(false)` and `unlinkTelegram`, the Operator row through
  `OperatorTelegramBinding` — asking that type's lifecycle and Telegram keys
  and auditing under its own name. The rows stay, inactive, on the `pending:`
  placeholder, and none can be put back on duty: reactivating one answers
  `user_not_found` (`IntakeIdentityLinkGuard::activationConflict()`).
- **Never again chosen:** a deleted user is `user_not_found` on every
  per-person admin route and absent from every list, picker and role count
  (`User::notDeleted()`); `isDisabled()` is true for them, so sign-in, each
  request, tokens and every permission refuse them.

`deletion-impact` answers `{impact: {can_delete, blockers[], removed[],
retired[]}}`, counts only, from the same service the delete acts on. The
delete answers `{ok, removed[], retired[]}` and audits `user.deleted` with the
former address; a refusal audits `user.delete_blocked`.

## Roles, permissions and account scope — `/api/platform/admin/access/*`, `/api/accounts/access/*`

Design and precedence: `docs/project/ARCHITECTURE.md` § 4.

- **Roles are records** (`platform_roles`); `users.role` stores the key.
  `GET .../roles` answers `{roles:[{key,name,description,is_system,is_active,
  is_assignment_role,version,account_scope_default,permissions[],
  permissions_count,users_count,active_users_count,pending_invites_count}],
  can_manage}`. `permissions[]` never contains an EXPLICIT_ONLY key or the
  scope-default key.
- **Every role write carries `version`** and answers the updated role. `PUT
  .../roles/{key}/permissions` takes the WHOLE set — `permissions` is `present`,
  so an omitted list is a `validation_error` and `[]` is a deliberate empty role.
- **Person-level state is `inherit | allow | deny`**:
  `PUT .../users/{id}/permission-overrides {permission, state}` answers
  `{permission, override, allowed, source}` from the same decision `allows()`
  makes. `GET .../users/{id}` lists every catalog key with
  `{allowed, source, override, role_grants}`.
- **The central summary** — `GET .../users/{id}` also carries `summary`
  (`UserAccessSummary`), computed on the server so the page reproduces no
  precedence:

  ```
  summary: {
    dedicated_assignment: null | {role, classifications:[{id,name}], entities:[{id,name}], problems:[...], manage_path},
    intake_identities: [{kind: sender|classification_supervisor|operator, active, manage_path, classifications?}],
    scope: null | {mode: all|restricted|assignment, source: role|user|assignment, role_default, setting,
                   locked_by_assignment, grants: {classification, entity, distribution_place, account}},
    surfaces: [{key: website_accounts|telegram_lookup|extension_operations|intake_bot,
                permission: key|null, allowed, accounts: generic_scope|all|intake_identity|none,
                telegram_linked?}],
    exceptions_count, can_view_scope, can_manage_scope }
  ```

  `scope` is null unless the VIEWER holds `starlink-accounts.scope-grants.manage`,
  the same gate as the scope endpoints; grants are counted by level, never
  listed as account ids. `website_accounts` and `telegram_lookup` both follow
  the ONE generic scope. `extension_operations` is `all` for a holder of
  `starlink-operations.use` — the Extension rule — whatever that scope is.
  `intake_bot` has no permission key; it is the dedicated identity. The
  `can_manage_*` flags are hints; the services decide again.
- **Scope**: `GET /api/accounts/access/users/{id}/scope` answers
  `{setting, effective_mode (all|restricted|assignment), source (user|role|assignment),
  role_default, is_assignment_role, grants:[{level,id,label,sublabel}]}`; grant
  levels are `classification | entity | distribution_place | account`.
  Restricted with no grants is zero accounts, always. A `distribution_place`
  grant reads that place's accounts only, never its Entity's — unchanged by
  the Intake rule that a Place is optional request metadata (2026-10-20) —
  and confers no Intake submission authority.
- Writes are authorised in the services on named keys
  (`platform.permissions.manage`, `starlink-accounts.scope-grants.manage`);
  the routes' `admin` middleware is the coarse gate, never the decision.
