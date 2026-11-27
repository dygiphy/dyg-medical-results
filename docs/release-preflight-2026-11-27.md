# Medical Results serial release preflight - 27 November 2026

Decision: NOT YET for central production activation. The disabled native-capable package release is prepared for the parent's scoped serial deployment slot. No new blanket user approval is requested.

Runtime is unchanged from tested commit `7d84c2e921d7d495717235c32da95ecdf68e5cf3`, with Dyg Auth `e33940fd1bb0c8cafa293fd00d54a63dbbe1d80b`. A fresh origin/main fetch still resolves to that same package commit. All 97 deployment-payload hashes match. This follow-up changes only synthetic fixtures and operational evidence.

## Fresh production read-only baseline

No names, email addresses, credentials, subjects or medical record contents were retrieved. Local account IDs are important here: they do not begin at 1.

| Existing native ID | Role | Active | Blood-test sessions | Results | Analyses |
| --- | --- | --- | --- | --- | --- |
| 2 | super_admin | 1 | 7 | 135 | 3 |
| 3 | readonly | 1 | 5 | 92 | 2 |

Ownership SHA-256 values, calculated on the server over ordered ID/owner-column metadata only:

- blood_tests (id,user_id): `3026e4bd1f802de971b13e34fd589a9071ccad406a7d9f3a967f587caad40db9`
- test_results (id,blood_test_id): `20b5e0c6237a70e65027025afc66acc86c5369a3e58570ccbc00c19262375062`
- ai_analyses (id,user_id,blood_test_id): `b831c6039c759ad544075c381c3cad1e20f904691399b3c1e758716ffc9106a0`

The calculation uses PDO associative fetches and json_encode, ordered by id, then SHA-256. These are ownership-mapping witnesses, not fingerprints of medical values or a database backup. Recompute identically immediately before and after the authorised release; reconcile legitimate intervening records instead of restoring old data.

All seven app tables remain InnoDB. CloudLinux selection is PHP 8.4 / 8.4.28; the installed LiteSpeed PHP binary reports 8.4.28. A read-only script passed through /dev/stdin to that binary reports sapi=litespeed and PDO MySQL/OpenSSL/cURL all available; no diagnostic file or endpoint was created. Existing source hashes for .htaccess, login.php, logout.php and both auth guards still match `production-source-baseline.sha256`. No runtime drift was found in these changed baseline targets.

## Exact links and registration

The production app has no `medical_identity_links` table, no identity.php route, no MEDICAL_IDENTITY_CONFIG constant, and no settings.json at the prepared private app location. Thus there are currently no installed exact-link rows to verify in this app. Do not infer provider subjects from local IDs, names or email addresses. The local operator documentation contains only the app inventory entry, not a completed Medical Results registration receipt. This is absence of verified registration evidence, not a claim to have queried the live provider registry.

Material activation dependency: the parent/Identity operator must supply a read-back-verified confidential `medical-results` client, exact callback, grant-reader/mTLS admission and private credential receipt, plus independently established exact issuer/subject -> native-ID 2 and 3 bindings. Those mappings need ownership evidence; authentication success or matching email alone is insufficient. Do not create a replacement account or apply sibling-app role defaults. Any proposed client-ID change requires an app code/config review before activation.

The prepared `identity-registration.json` remains existing-links-only, openid/S256/form_post, provisioning off. No registration, grant, role policy, shared infrastructure or production state was changed by this follow-up.

## Rehearsal closed out

Synthetic fixture IDs now intentionally match the non-contiguous native numbering (administrator 2, read-only member 3), while all identities, passwords and records remain invented. No production data was imported. Tests pass:

- 23 app functional checks, including repeat additive migration preserving accounts/passwords/roles/data.
- 57 HTTP checks: every first and repeated signed synthetic central callback resolves to existing ID 3 with readonly; account IDs/roles/status remain identical and account count stays two. The real app mutation guard rejects a disabled central session, then explicit native administrator login still reaches the admin API, demonstrating the operational flag-off rollback.
- 167 Identity checks against the exact selected pin, with Xdebug disabled only for that CLI process to avoid the Windows SQLite cleanup lock.

These close the synthetic duplicate-account and rollback loose ends. They do not replace real provider sign-in. At activation Wade must complete first and repeated provider login himself; each must independently resolve to the original authorised native ID, with identical role/ownership and no new admin_users row. Then verify actual HTTPS central persistence and revocation before marking the migration complete.

## Parent's next scoped action

Once the serial slot is available, the parent can send a Medical Results-specific go-ahead for the narrow disabled deployment and app-only backup/additive migration. Keep first-sign-in provisioning off and the native fallback available. The backup and source rollback archive must be created and verified on the host in that authorised release window; none was created during read-only preparation. Retain the new guard/package for flag-off rollback because the legacy package cannot read newly marked reset tokens.

Central activation remains held for the operator registration/transport/link receipts above and actual cPanel worker transport verification. Existing readonly medical-record editing semantics, API ownership filters and native administrator boundaries are preserved; no MCP/service/guest path was found requiring a new login flow. No offensive checks or live vulnerability reproduction were performed.

Read-only preflight recorded: 2026-11-27 01:54:20 UTC
