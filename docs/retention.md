# Recent use and retention

Use `Ocdejong\SharedToolGovernance\Activity\Activity` from authenticated host code. The package gets the viewer and household from `TrustedInvocationContext` and checks current membership. Keep these operations out of the model-facing tool catalog.

- `recentUse($invocationId = null)` returns up to 50 visible receipts, newest first. Pass an invocation ID to look up a specific call. Receipts show who requested the call, its status and the recorded execution outcome, when available. The requester sees their stated reason while the encrypted frozen inputs remain and the identity, decision and timestamp of each approver who answered. Owners and authorized managers receive the invocation ID, action, request timestamp, rule details and decided approvals for the targets they can manage. The package checks that the current owner matches the owner recorded at authorization.
- `revoke($invocationId)` returns true when the requester, an owner, or an authorized manager cancels a pending, approved, or unredeemed call. Revocation applies to the whole call, including multi-owner calls. A grant that was already redeemed cannot be revoked.

An unexpired, unredeemed grant reads as `granted` without an outcome. An expired unused grant reads as `approved_unused`. Once a grant is redeemed, its outcome is `unknown` until the executor records a known result. Reconcile uncertain results through the host before attempting the operation again.

## Upgrading a live installation

The folded migration creates the governance tables on a fresh install. If your migration ledger already contains all seven package migrations from `5c2a5d6`, run `php artisan migrate` after upgrading. Laravel records the folded migration and leaves the existing tables, data and seven ledger entries intact. Reinstalling `5c2a5d6` after adoption leaves its migrations up to date.

If only some of the seven package migrations are recorded, Artisan refuses the fold. Install `5c2a5d6`, run `php artisan migrate` to complete that chain, then upgrade and migrate again.

## Rolling back the governance schema

Pause governance traffic and workers and let in-flight work finish before rolling back. The migration drops all governance tables only when they are empty. It also clears the seven retired ledger entries if present, so a later migrate can create the schema again.

If any governance row remains, rollback refuses. With Laravel's default migrator, the package checks before rolling back any migration in the selected batch, including host migrations. Hosts that replace the migrator need the same batch check. Keep the existing schema if you need to use the previous application revision. A fully adopted install can return to `5c2a5d6` by reinstalling that revision with the database in place.

## Pruning

The Laravel scheduler runs `php artisan shared-tool-governance:prune` daily when the host runs `schedule:run` or `schedule:work`. You can also run the command manually.

Pruning clears private approval previews, outbound card payloads, and frozen execution inputs, including the requester's reason, by default 30 days after a terminal decision, an expiry, or a known execution outcome. The approval workflow can clear its private card content earlier. Calls with unknown outcomes, including redeemed calls awaiting an outcome, keep their remaining inputs for reconciliation. The retention period starts when the known outcome is recorded. The [optional package config](../README.md#optional-configuration) defines the retention period in days.

The package keeps status, outcome, requester identity, approval decisions, audit events, and encrypted target metadata needed to filter receipts after pruning. Receipts omit grant material, raw arguments, private card text, reply and card identifiers, and provider references. Pruning covers package database rows. The host controls retention for delivered messages, backups, and any external copies.
