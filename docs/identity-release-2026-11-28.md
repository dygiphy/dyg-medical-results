# Medical Results central login release, 28 November 2026

This record supersedes the old parent/Bike/expired-operator holds. Wade directly
requested full deployment under the revised login migration skill. He explicitly
confirmed native ID 2 is Wade and ID 3 is Catherine Ashley. No new user or role was
created, and first-sign-in provisioning remains disabled.

## Installed production state

The source deployed on 27 November remains app `063275ab9b041982dd45a2f074492edbb8157d79`
with Dyg Auth `e33940fd1bb0c8cafa293fd00d54a63dbbe1d80b`. The reviewed canonical
main `9f5bb60680319df6a82c4a425f55dc012f1fc577` changes onboarding documentation only;
no package runtime replacement was needed. This continuation uses the isolated
`medical-results-auth-rehearsal` worktree and preserves the original dirty checkout.

Actual cPanel PHP is 8.4.28. App root is
`/home/dygiphyc/apps.dygiphy.com.au/medical-results`. The normal private config now
selects `/home/dygiphyc/.medical-results-identity/settings.json`; its exact original
is retained there as `config.before-identity.php`. No database credential or local
config was uploaded. Runtime settings, app keys and receipts are mode 0600 outside
the document root. Login enabled at 15:20 AEDT; provisioning remains false.

The existing operator read was accepted on 28 November, so this app did not renew,
borrow a broker credential, create a new operator credential or replay owner setup.
The inspected unregistered preflight was resumed with a separate fresh provider
snapshot. The confidential `medical-results` client and its exact form-post callback
were created and independently read back. Existing provider users and passkeys
were fingerprinted unchanged. Only this client's reader/operator scope was added;
evaluated sibling configuration was preserved. The operator config was flattened
while preserving all currently evaluated scopes because authority CLI consumers
mount that file alone. A contemporaneous sibling wrapper was preserved in that
export; no older configuration was restored over it.

The cPanel app generated its own P-256 client key; its dedicated issuing CA key
stays on Tech Room. Only public CSR/certificates travelled between hosts. Leaf
serial `45BEE5DE08C01057867FCE0774507FBA` has a 90-day lifetime. Certificate renewal
is a separate scheduled operational responsibility; server TLS renewal does not
renew app credentials.

The explicit app caller `dyg-gw-medical-results`, UID 981, has only this app's
check-route lifecycle scope. Existing actors/scopes were compared unchanged.
The installed fixed wrapper planned, applied and verified the identical request
`4a23a636-b521-48fa-b304-84d84d3d6adf`, digest
`120a0fd1ef67aa314e269b08acdeffca19f1e988c2d95eb00f11416ded0af760`.
Admission is active with unchanged container/master, graceful reload and no
network membership, firewall, DNS or proxy-source edits. The gateway receipt's
evidence scope is private-runtime; separate real public cPanel SDK checks passed.

## Account preservation and acceptance

The independently queried provider owner maps to ID 2/super_admin. The unique
active Catherine Ashley directory account maps to ID 3/readonly under Wade's
explicit confirmation. Raw subjects and link evidence remain private. The exact
links were inserted transactionally, with native account and medical rows checked
unchanged. Each role-independent grant was read back before its assignment was
confirmed using the owning AccessAssignments API. No default roles were applied.
All sibling grant and assignment rows were compared unchanged.

Actual app-owned SDK checks over public HTTPS with app mTLS/HMAC returned fresh
positive grants for both links and explicit denial for an unassigned synthetic
subject. Login was enabled only after these checks. Current public Identity login
and discovery return 200.

Real Chrome Person 1 acceptance passed first central callback, app logout and
repeated central callback. Both returned to Wade's existing dashboard; server
readback identifies ID 2, super_admin, a session-only native session and zero
central remembered credentials. This reused valid provider SSO; no fresh passkey
ceremony is claimed. Catherine's browser login has not been performed by this work.

Fresh full account/profile fingerprints are unchanged. Complete medical table
fingerprints still match the original private backup: 12 blood tests, 227 results,
five analyses. There are still exactly two native accounts and two exact links.
No production medical data was downloaded or edited. The protected acceptance
receipt is `.medical-results-identity/production-acceptance.json` on cPanel.

Wade explicitly approved testing the 3,650-day remembered credential in Chrome,
resolving the earlier automatic approval rejection. Real checked login returned
to ID 2 and created one central remembered credential and an extended native
session. Removing only this app's `ADMIN_SESSION` cookie and reloading the
protected page restored the same account without provider navigation. Server
readback proved a new extended native session and the same single remembered
credential. Logout removed that credential; a fresh protected navigation required
login. Final checked login succeeded again and is deliberately left active in
Chrome under Wade's approval, with one remembered credential. Native account,
role and complete medical-data fingerprints were rechecked unchanged. No cookie
or token values were read or logged. Natural long-term expiry was covered by the
existing synthetic checks, not by waiting ten years in production.

The separate real owner-only grant lifecycle check passed: revocation forced the
active Chrome session back to login; restoring the approved grant generated a new
version and did not revive that session; a fresh app launch then succeeded with
the same provider SSO. Catherine's grant and all other app grants were compared
unchanged during both operations. Final fresh positive checks for both native
accounts and the unassigned denial passed again with login enabled.

This release integrates existing-account central login and grant enforcement.
The app has no central role-edit/native-policy control endpoint; native roles,
native fallback and the existing readonly account's native object permissions are
preserved. Matrix role editing/provisioning is not implied by these confirmed
assignments. The provider management page may identify that separate integration
as incomplete until an app control adapter is implemented.

## Recovery and exact operator evidence

Retain the original source/database backup
`/home/dygiphyc/.medical-results-rollout/20261127T034240Z-c0daf03b`.
Source extraction was rehearsed; an actual database restore was not. Do not
restore an old database over new medical records.

Operational login rollback is the exact protected
`settings.before-activation.json` (enabled false), retaining canonical code,
additive schema and exact links. Verify current settings hash against
`activation-receipt.json` before atomic replacement; preserve provisioning false.
Native fallback remains available. Do not revoke sibling access or delete native
sessions indiscriminately. No shared rollback is necessary merely to disable login.

Identity private receipts/snapshots are under
`/var/lib/dyg-identity/management/medical-results/`; gateway public request,
configuration backup and receipts under
`/var/lib/dyg-identity-client-ca/medical-results/`. Do not blindly replay one-shot
helpers. Inspect receipts/current state first. For uncertain gateway results reuse
the immutable operation through outcome/recover. Shared generation drift can
invalidate rollback; never restore an old manager/proxy map over current policy.

Reviewed app helpers reside in `bin/` and are not public runtime endpoints. They
guard absent/expected state; completed phases are not general idempotent commands.
