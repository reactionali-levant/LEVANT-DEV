# Classification supervisor: change a sender's agency

This uses the existing sender workspace; it does not require administrator access,
a new API, a new permission, or a production data migration.

## Operator steps

1. Sign in as the classification supervisor and open **المرسلون**.
2. Find the sender, open the row's actions and choose **تغيير الجهة**.
3. Remove the old agency from the selection and select the correct agency.
   The selector supports multiple agencies intentionally: leaving the old one
   selected grants both, rather than transferring the sender.
4. Press **حفظ**. Complete fresh two-factor verification if requested.
5. Confirm that the sender's displayed agencies now show the intended selection.

The classification is fixed to the supervisor's own classification. No account
records are moved by this operation: it changes where this sender may submit
requests. It does not change the sender's email, password or Telegram identity.

## Permission and scope

The existing `senders.entities.manage` permission controls the operation.
The default classification-supervisor role includes sender management; explicit
role changes or per-person denials may remove it. Do not grant administrator
access to work around a missing button. Have an authorized permission manager
check the existing permission and the supervisor's one valid classification
assignment instead.

The page invokes `PUT /api/platform/intake/senders/{id}/entities` with the complete
selected entity ID set. The service validates both the sender and all destination
entities against the actor's classification. It atomically updates canonical
scope grants and the sender's primary entity, and records `sender.entities.synced`
with actor and before/after entity IDs. An active sender cannot lose every agency.
This operation requires a linked sender identity.

## Verification

Regression coverage is in `IntakeIdentityManagementPermissionsTest`:
- same-classification replacement through the page endpoint, audit attribution,
  and preservation of identity credentials;
- refusal of another classification's destination or sender, without changes;
- a personal permission deny hides the capability and refuses a forged request.

These checks use synthetic records and in-memory SQLite. They do not establish
any particular production user's effective permission configuration.
