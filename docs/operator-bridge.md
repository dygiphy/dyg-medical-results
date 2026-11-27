# Medical Results operator bridge

Prepared from existing redacted evidence only. No new production inspection, test run, registration, grant, link, credential or deployment was performed for this handoff.

## Reuse

- App runtime from `de625ccea3becc75fcc0dc5e09cad34ea3e8c07a`; selected Dyg Auth `e33940fd1bb0c8cafa293fd00d54a63dbbe1d80b`. The 97-file payload manifest and ten-file production source baseline remain the release inputs.
- `release-preflight-2026-11-27.md`: native IDs 2/super_admin and 3/readonly, per-account record counts, ownership witnesses, PHP 8.4.28 and required extensions, InnoDB evidence. It records 23 app, 57 HTTP and 167 Identity checks, including repeated synthetic login without duplicate accounts and native fallback after flag-off.
- `identity-registration.json`: prepared metadata for the dedicated `medical-results` client. It is not a saved registration receipt, an API command or an access grant.
- Canonical `docs/identity-onboarding.md` and Identity's reviewed operator procedures supply the registration/transport process. Reuse their procedure and wire contract only; do not reuse another app's fixed script, client ID, account links, certificates, secrets, grant/default-role entries or receipts.

## Narrow action and decision split

| Next step | Owner | Required evidence or decision | Wade personally needed? |
| --- | --- | --- | --- |
| Allocate the serial slot and scoped disabled deployment/backup/migration go-ahead | Parent | Exact app/runtime/payload and explicit off-by-default scope; no central activation bundled | No routine confirmation needed under the parent's existing authority |
| Inspect the private provider registry/reader receipts for an existing exact medical-results client before creating anything | Identity operator, after parent go-ahead | Redacted present/absent result and saved metadata readback; preserve any existing app state | No |
| Register only this app if absent, then admit its grant check transport | Identity operator, separately scoped by parent | Confidential client, S256, openid only, form_post, exact callback https://apps.dygiphy.com.au/medical-results/identity.php; app-only mTLS/HMAC and signing-key provenance receipts | No, unless the operator's protected ceremony itself requires owner interaction |
| Deliver app-only settings privately, still disabled | Identity operator/app release owner | Mode-0600 JSON outside document roots; only app secret, trusted endpoints/keys, app HMAC and certificate paths; no admin/directory credential | No |
| Resolve exact provider issuer/subject ownership for native ID 2 and native ID 3 | Parent with trusted operator | Existing independently verified ownership/link receipt for each app account. Current redacted evidence supplies no real subject or owner identity, so there is no mapping to copy | Only if the parent cannot establish the two mappings from already authorised evidence; then ask Wade for that precise ownership confirmation |
| Install/read back exact links and separately approved grants | App release owner and Identity operator, after parent scope | Each confirmed exact subject maps uniquely to its original native ID, local roles/status/account count and ownership unchanged. Keep raw bindings in private operator receipts | No routine confirmation once the parent has verified mapping and scope |
| Verify actual cPanel worker transport, then decide central activation | Parent/Identity operator/app release owner | Successful app-only trusted transport, denied unassigned access, registration/link/grant receipts, disabled-release acceptance | Parent decision; no blanket question to Wade |
| Complete real first and repeated provider sign-in and persistence acceptance | Wade for passkey; release owner for independent account/data readback | Same original authorised ID/role both times, account count still two, persisted own records, no duplicate, actual HTTPS cookie boundary, logout and revocation acceptance | Yes: Wade performs his own authentication when the parent schedules acceptance |

This is existing-links-only integration. It needs grant-check admission, not new first-sign-in accounts, profile scopes, role writes, a provisioning endpoint or a role-control key. The current app does not implement central matrix role editing. Preserve current native roles and fallback; do not apply sibling-app defaults to make a registration appear complete. If role editing is wanted, the parent must scope that separately.

## Exact outstanding receipts

Existing evidence says the app had no link table, central route or configured private settings at the last preflight. It does not prove the live provider registry is empty. No Medical Results provider, reader, app-private transport or independently verified real-account link receipt was available in the reviewed redacted records. The operator must inspect before creation and return redacted status/readback to the parent. A provider client alone is insufficient to activate the app.

## Backup and rollback

Prerequisites ARE documented in `identity-migration.md` and the serial preflight: app-only protected source/package/config archive plus an app database recovery point outside the webroot, verified original hashes and safe restore/readback, same storage engines, and before/after per-account ownership checks. They are NOT yet executed: there is no new backup archive ID, recovery receipt or deployed rollback artifact from this preparation. Create and verify them in the parent's authorised release window before app writes; do not move production medical data locally.

The rehearsed operational rollback is enabled=false with the canonical package/guard retained. Explicit native administrator fallback works after central denial. Retain additive schema and application data. Blindly restoring the legacy package risks outstanding marked reset-token compatibility and method-signature mismatches; source-baseline hashes alone do not solve that. Do not restore an old database over newer medical records or clear reset records as an unapproved shortcut.

## Stop notice

READY for the parent to scope the disabled release and operator-only inspection/setup. BLOCKED for central activation by unverified app-specific registration/transport and exact subject ownership for IDs 2 and 3. Next owner: parent allocates the serial slot and sends the bounded operator/app go-ahead. Wade has no immediate task; involve him only for an unresolved precise ownership decision or scheduled real passkey acceptance. This prep turn has zero production effects and ran no repeated tests.
