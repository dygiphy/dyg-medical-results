# Production native Dyg Auth release - 27 November 2026

Medical Results now runs the reviewed canonical Dyg Auth native integration on production. Central login and first-sign-in provisioning remain OFF, with no Identity client, grant or exact-account link created. This is a real app/package deployment, not completed central-login acceptance.

## Authority and deployed source

Wade directly asked this chat to pursue its goal without the repeated blocking loop. The parent-room user messages `Sentinel_d5e1b2a71670819186265bce551efb0e` (stop monitoring) and `Sentinel_11934c72882c81918211b13d9ed9bb68` (release all tasks) remove Dot monitoring and the Bike dependency; they do not cancel Medical Results. Work here proceeds independently without Dot check-ins. The earlier parent-handoff preflight documents are historical, not active approval dependencies.

Deployed runtime: app `063275ab9b041982dd45a2f074492edbb8157d79`; package `e33940fd1bb0c8cafa293fd00d54a63dbbe1d80b`; exact 97-file `deployment-manifest.sha256`. No untracked original-checkout work was overwritten. The consumer worktree remains `B:/wamp64/www/medical-results-auth-rehearsal` on `codex/medical-results-dyg-auth`.

## Recovery and release receipts

Restricted recovery directory on cPanel: `/home/dygiphyc/.medical-results-rollout/20261127T034240Z-c0daf03b`, mode 0700. Database and source never left that server. The seven-table InnoDB database dump is complete and hash-verified. The source archive was actually extracted into that private recovery directory and its changed-source/config hashes matched. Actual database restore has not been rehearsed, and source recovery must not be confused with that.

Private receipts: `receipt.json`, `stage-receipt.json`, `apply-receipt.json`, `post-deploy-receipt.json`, and `changed-file-map.json`. The last map and `changed-files/` preserve exact overwritten files and which targets were new. Private source and database copies are retained; never put their contents or secret-bearing config into Git or public output. Recovery receipt SHA-256 after source rehearsal: `329daa6a61e4ccc8112671912c18b509e60f22ce6d611fb1ab7d9c5ff5627577`.

The 97 staged files matched their manifest, and all 92 staged PHP files passed production PHP 8.4 syntax checks. A brief app-only rewrite maintenance rule covered the switch (apply operation approximately 0.163 seconds). The additive schema migration ran twice; original accounts, complete profile/password/reset rows and complete medical tables were identical before and after that operation. No runtime or infrastructure service was restarted, and the private live config was unchanged.

The migration adds the exact-link, central-remember and native attempt tables, plus auth_tokens.second_factor_verified only if absent. No account, role, grant or medical row was created, deleted or reassigned. Central link and central remembered counts remain zero.

## Host corrections and final route checks

Two host-specific issues were found and fixed before calling this release healthy:

1. The recovery/deployment umask 0077 caused four new public asset directories to be created mode 0700. Only `assets/auth`, its `css`, `js` and `identity` subdirectories were changed to the intended mode 0755; files remain 0644. App secrets and private recovery directories remain restricted.
2. The temporary maintenance and final .htaccess replacements happened in the same timestamp second. Intermittent LiteSpeed 503s across static and PHP paths cleared after touching only the app's .htaccess timestamp while preserving its exact source hash. This is consistent with cached maintenance rewrite rules. The release helper now forces a distinct final mtime so later attempts do not repeat the issue. No server restart or shared-root rule change was needed.

Final plain HTTPS requests, without a cache-busting query, returned: login.php 200; forgot-password.php 200; both CSS/JS and the SVG provider asset 200; unauthenticated blood-tests and user APIs 401 JSON. Private config, package source and CLI migration paths remain denied. The shared login screen renders native credentials, CSRF and the preserved 3650-day remembered duration; the central option remains hidden while unconfigured.

The original native accounts remain ID 2/super_admin and ID 3/readonly. Recovery witnesses contain their unchanged status and ownership: 12 blood-test sessions, 227 results and five analyses. All deployed payload hashes were rechecked after the host corrections. No real user password/passkey or stored session credential was used. Actual authenticated native and central browser acceptance still requires the account owner.

## Central setup progress and remaining owner step

The documented `worddrift-pilot` operator SSH route works; provider, management and reader containers are running with their existing isolation and publication remains open. Read-only registry inspection found no Medical Results client. A scoped registration preparation created only `/var/lib/dyg-identity/management/medical-results/provider-before.sqlite` privately on the Identity host, with SQLite integrity verified.

The existing private operator API key then returned HTTP 401 on a normal read before any native client creation was attempted. Independent readback confirmed no client, no registration/settings receipt, and unchanged provider users/passkeys. No alternate credential was borrowed, no bootstrap was replayed, and no native database was edited. Do not blindly rerun `register-medical-identity.py`: its existing-directory guard intentionally requires inspection/resumption after valid owner-approved operator access is restored.

Wade is being asked once to complete his own real owner passkey sign-in, approve renewing the existing private operator credential for 24 hours for this app-only operation, and confirm the two existing account owners. No default roles or first-sign-in accounts will be substituted for those links. No credential needs to be pasted into chat.

The current owner sign-in page is the normal trusted `https://login.dygiphy.com.au/`; the canonical operator instructions require a real owner ceremony before expiring broker/operator credentials. Renewal, exact bindings, app-only mTLS/HMAC admission, real central callback and repeated-account/persistence acceptance remain to be completed. A passing native release is not a central-login completion claim.

## Rollback

Keep central disabled and retain the canonical guard/package as the operational native fallback. Additive tables and medical data stay in place. A full legacy-source rollback is safe only after checking that no newly marked password reset record or incompatible new session state would be stranded; it is not the normal central rollback. There were zero marked reset records at the post-release diagnostic, but that must be rechecked at rollback time. Do not restore an old database over newer medical records. The verified private changed-file recovery map enables exact file-only restoration if it is independently required.
