# Changelog

All notable changes to HealthVault are recorded here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)

---

## [Unreleased]

### Changed
- Deployed canonical Dyg Auth native integration to Medical Results with the exact 97-file payload, additive schema and private source/database recovery receipts. Preserved both original accounts and all medical data. Corrected public asset modes and LiteSpeed maintenance-rule timestamp caching. Central login remains off pending owner authentication, operator credential renewal and verified links; see docs/production-native-release-2026-11-27.md.

- Refreshed the read-only Medical Results release baseline for native IDs 2 and 3; synthetic fixtures now verify repeated central login without duplicate accounts and explicit native fallback after flag-off. See docs/release-preflight-2026-11-27.md for the operator registration and exact-link activation dependency.
- Prepared an isolated Medical Results Dyg Auth migration to canonical pin e33940f, retaining native accounts, record ownership, reset compatibility and fallback. Central sign-in remains disabled; exact-link adapters, additive migration, shared login assets, synthetic/HTTP tests and the gated deployment/rollback checklist are in docs/identity-migration.md. Production and shared Identity are unchanged.


### Added
- **AI Reports controls** - added model and thinking-level selectors for new AI reports, with server-side validation and cache separation by model and thinking level.
- **AI Reports medical context field** - added a saved Reports page textarea for medical history and health context. The supplied context is sent with both full-history and single-session AI analysis requests and included in the prompt hash.
- **Catherine Ashley 29-May-2026 results support** - added encyclopedia entries for copper, alpha-1 antitrypsin, hepatitis C antibody, hepatitis B surface antigen, hepatitis B surface antibody, hepatitis B surface antibody level, and hepatitis B core antibody so the new production import renders with full marker metadata.
- **Root `.htaccess` for `apps.dygiphy.com.au`** – deployed server-wide security hardening at the document root covering all applications: disables directory listing (`Options -Indexes`), enforces HTTPS, blocks TRACE method, blocks dotfiles, blocks sensitive directories (`config/`, `logs/`, `schema/`, `tools/`, `storage/`, `includes/`, `standalone-auth-package/`, `cron/`, `vendor/`, `node_modules/`), blocks sensitive file types (`.sql`, `.log`, `.bak`, `.env`, `.md`, `.cfg`, etc.), blocks `error_log` files, blocks package manager files, allows `manifest.json` for PWA, adds security headers (HSTS, `X-Content-Type-Options`, `X-Frame-Options`, `X-XSS-Protection`, `Referrer-Policy`, `Permissions-Policy`), and suppresses `X-Powered-By`.
- **App-level `.htaccess`** – defence-in-depth `.htaccess` in the medical-results app root with directory blocking, file type blocking, security headers, and PHP error display suppression for production.

### Fixed
- **AI Reports page hierarchy** - separated full-history generation, single-session generation, and prompt-data export so each control has a clear purpose.
- **Dashboard chart placeholders** - threshold readings such as eGFR `>90` now render numeric dashboard charts, and text-only or single-reading markers show explicit chart placeholders instead of empty blocks.
- **`api/analyse.php` – removed hardcoded Windows path** – removed the runtime `copy()` that pulled `AIApiClient.php` from `B:/wamp64/www/ai-api2/` during request handling. The file is now simply `require_once`'d from `includes/` where it already exists.

### Security
- **CSRF protection on all mutating API endpoints** – added `validateApiCsrf()` and `requireApiCsrf()` functions to `includes/functions.php`. All POST and DELETE handlers in `api/blood-tests.php`, `api/analyse.php`, and `api/reports.php` now call `requireApiCsrf()` which validates `Content-Type: application/json` + `X-Requested-With: XMLHttpRequest` headers and checks Origin against the current host.
- **AI endpoint rate limiting** – added `checkAiRateLimit()` function to `includes/functions.php` (10 requests per user per hour). `api/analyse.php` enforces the limit before invoking the AI API.
- **Production login.php 500 fix** – production `config/config.php` was missing four constants (`AUTH_FORGOT_PASSWORD_URL`, `AUTH_RESET_PASSWORD_URL`, `AUTH_USERS_API_URL`, `AUTH_EMAIL_FROM`) causing a fatal error at line 166 of `login.php`. Added the missing constants on the server.
- **Standalone-auth-package documentation updated** – added web server hardening, session cookie security, CSRF for JSON APIs, rate limiting, and security headers sections to both `README.md` and `INSTALL.md`. Updated production deployment checklists to include security hardening steps.

### Added
- **Admin header shortcut** – the main SPA shell now shows a user-management icon in the top-right header for `admin` and `super_admin` users, linking directly to `admin/users.php` without adding another crowded bottom-nav item.
- **Favicon assets generated** – created `assets/icons/favicon-32.png` and `assets/icons/icon-180.png` from the existing app icon so browser tabs, bookmarks, and Apple touch shortcuts use branded HealthVault icons instead of missing-file fallbacks.
- **Forgot password flow** – `forgot-password.php` accepts an email address, generates a 64-character secure reset token via `AdminAuth::requestPasswordReset()`, and emails a reset link valid for 60 minutes. Always shows the same success message regardless of whether the email matched (prevents account enumeration).
- **Reset password page** – `reset-password.php` validates the token format (64 hex chars), verifies it against the DB, and sets a new password via `AdminAuth::resetPasswordWithToken()`. Expired or invalid tokens redirect the user back to the forgot-password page.
- **User management UI** – `admin/users.php` wraps the standalone-auth-package Bootstrap user management interface. Enforces authentication and requires the `admin` or `super_admin` role. Supports listing, creating, editing, deactivating, and deleting user accounts.
- **User management API** – `api/users.php` wraps the auth package's user CRUD REST API (`GET` list, `POST` create, `PUT` update, `DELETE` delete). CSRF-protected for all mutating requests.
- **"Forgot your password?" link** added to `login.php` below the sign-in button.
- **CSRF protection on login form** – `login.php` now generates and validates a CSRF token on every POST using `AdminSessionManager::getCsrfToken()` / `validateCsrfToken()`.
- **New constants** in `config/config.php` and `config.example.php`: `AUTH_FORGOT_PASSWORD_URL`, `AUTH_RESET_PASSWORD_URL`, `AUTH_USERS_API_URL`, `AUTH_EMAIL_FROM`.
- **New CSS classes** in `assets/css/app.css`: `.alert-success` (green alert using `--clr-normal-*` tokens), `.login-footer` (centred link area below login card forms), `.login-link` (nav-blue styled link).
- **Favicon link tags completed** – `index.php`, `login.php`, `forgot-password.php`, and `reset-password.php` now all include both `apple-touch-icon` and standard favicon links, with a `shortcut icon` fallback for browser tabs and bookmarks.

### Changed
- **AI analysis buttons moved to Reports page** – removed the "AI Analysis" button from the Dashboard and the "Analyse" button from the test detail view. All AI report generation is now consolidated on the Reports page, making it clear that analysis covers the full historical record, not just the currently displayed test.
- **Reports page – Generate New Analysis section** – the Reports page now has a prominent "Full History & Trends Analysis" button (primary action) and a session selector for single-session analysis. The "Full History" path sends all sessions to the AI for trend identification.
- **Single-session AI prompt enhanced with trend context** – `buildSingleTestPrompt` now fetches all prior readings for every test code in the selected session and includes them in the prompt as "Historical Readings for Trend Analysis". The AI is instructed to comment on each marker's direction of travel (improving, stable, or worsening) in a dedicated "Trends Over Time" section.
- **Report type labels updated** – "Full History" is now labelled "Full History & Trends" and "Single Test" is now "Single Session" in the reports list for clarity.
- **Reports cache busted on generate** – both `analyseHistory()` and `analyseTest()` now bust `api/reports.php` session cache immediately after a successful generation, so the reports list is always fresh after returning to the page.

### Added
- `getHistoricalValuesForCodes(PDO $db, int $userId, array $testCodes, int $excludeBloodTestId)` in `includes/functions.php` – returns ordered historical readings for a set of test codes, excluding the current session, with encyclopedia names merged in. Used by the enhanced single-session prompt builder.
- New CSS classes: `.generate-desc`, `.generate-divider`, `.generate-session-row`, `.reports-empty-state` for the generate section on the Reports page.

### Fixed
- **Wade's blood test data – CK session assignment** – PDF column-position analysis confirmed that S CK 155 U/L appears in the 24/04/2023 column, not 12/08/2024. The original import had it in the wrong session. Production data was purged and re-imported with the correction: CK 155 U/L now in the 24/04/2023 session; the 12/08/2024 session has no CK entry (it was not measured on that date). All 6 sessions and all other values remain unchanged. `tools/reimport-wade.php` removed from production after execution.

### Added
- **Catherine Ashley user account** created on production (username: `catherine`, role: `user`).
- **`tools/import-catherine.php`** – one-time import script for Catherine's Melbourne Pathology results (lab ref 979535702-C-C950). Imported 4 blood test sessions: 06-Jun-2023, 08-Feb-2024, 02-Dec-2024, and 04-Dec-2025. Each session includes full EUC + LFT panels; Dec-2024 also includes Calcium (uncorrected + corrected), and LDH; Dec-2025 includes fasting glucose. Historical flag data (H/L) preserved from the report. Script removed from production server after running.

---

## [1.1.1] – 2026-03-25

### Fixed
- **Logout fatal error** – `AdminAuth::logout()` requires a `$userId` argument (minimum 2 params). `logout.php` was only passing `$sessionId`. Fixed by validating the session first to retrieve the user ID before calling logout.
- **History page empty state** – all PHP API endpoints return a `{success, data}` envelope, but the JS `api()` helper was returning the raw envelope object. `tests.length` on the envelope was `undefined` (falsy), causing the history view to always show the "no blood tests" empty state. Fixed by unwrapping the envelope in `api()`: responses with a `data` property now return `json.data` directly; responses without (e.g. `reports.php`) pass through unchanged.
- **Trends "tests.map is not a function"** – same root cause as above. `Object.keys()` on the envelope returned `['success','data']`; iterating these and calling `.map()` on `true` (a boolean) threw the error. Resolved by the `api()` helper unwrapping fix.
- **Encyclopedia / Reference "tests.map is not a function"** – same `api()` envelope issue, compounded by `test-types.php` returning a flat array instead of the category-grouped object the JS view expects. Fixed both: `api()` unwrapping + `test-types.php` now returns `{category: [{test_code, …}, …], …}` grouped structure.
- **Trends "NaN Invalid Date" / blank values** – `getTestTrend` returned data points with DB field names (`value_numeric`, `test_date`) but the JS (MiniChart, table rows, status) expected `value` and `date`. Similarly the top-level trend object used `ref_low`/`ref_high`/`ref_text` but JS expected `ref_range_low`/`ref_range_high`/`ref_range_text`. Fixed in `includes/functions.php`: added `value`/`date` aliases on each data point and renamed the top-level reference range keys.

---

## [1.1.0] – 2026-03-25

### Added
- **AI Reports history** – all generated AI analyses are now saved with date/time, model name, token count, and cost. A new "Reports" tab in the bottom nav lists all saved reports, newest first.
- **View saved report** – tap any report row to open the full analysis in the modal panel, showing context (test date or "Full History"), model, token count, and cost.
- **Delete saved report** – trash icon on each report row triggers a confirmation modal before permanent deletion. New `api/reports.php` endpoint handles `GET` (list/single) and `DELETE`.
- **Modal close button** – all AI analysis modals now have an explicit × close button in the header (overlay click still works too).
- `api/reports.php` – new REST endpoint for listing and deleting saved analyses.
- New DB columns: `ai_analyses.model_name VARCHAR(100)` and `ai_analyses.cost_usd DECIMAL(10,8)`.
- New functions: `getAnalysisHistory()`, `getAnalysisById()`, `deleteAnalysis()` in `includes/functions.php`.

### Fixed
- **Markdown rendering** – `###` (H3) headings from AI output were previously shown as raw text. Added H3 support to `renderMarkdown()`.
- `api/analyse.php` now extracts and returns `model` and `cost_usd` from the AI API response along with the analysis text.

### Changed
- `saveAnalysis()` signature updated to accept optional `$modelName` and `$costUsd` parameters.
- `schema.sql` updated to include the new `model_name` and `cost_usd` columns.
- AI panel header layout updated to support the close button without breaking the title/subtitle layout.

---

## [1.0.1] – 2026-03-25

### Fixed
- `login.php`: replaced non-existent `AdminAuth::login()` call with correct `AdminAuth::authenticate()` pattern; added `try/catch` error handling, `AdminSessionManager::saveAndClose()`, and corrected `RememberMeManager::createToken()` parameter signature

### Deployed
- Full production deployment to `https://apps.dygiphy.com.au/medical-results/`
- Auth submodule deployed via FTP; both app and auth schemas applied
- Wade's blood test data imported (6 sessions, ~90 results from 2020–2024)

---

## [1.0.0] – 2026-03-24

### Added
- Initial application build
- Authentication via `standalone-auth-package` Git submodule
- Three-table database schema: `blood_tests`, `test_results`, `ai_analyses`
- Comprehensive encyclopedia (`includes/encyclopedia.php`) with 60+ blood test definitions across 12 categories
- Full data access layer (`includes/functions.php`) with trend queries, AI prompt builders, and result status derivation
- REST-ish API endpoints: `api/blood-tests.php`, `api/trends.php`, `api/test-types.php`, `api/analyse.php`
- AI analysis via Gemini (`gemini-3.1-pro`) with SHA-256 prompt caching
- Vanilla JS SPA (`assets/js/app.js`) with hash-based router, five views (Dashboard, History, Detail, Trends, Encyclopedia, Add Results)
- Canvas-based trend line charts with reference range shading and status-coloured dots
- Login / logout pages with branded design
- CSS design system (`assets/css/app.css`) using CSS custom properties, navy/teal colour scheme, mobile-first layout
- PWA manifest (`manifest.json`) with deep navy theme colour
- Import script (`tools/import-wade.php`) for six historical test sessions from PDF
- Database setup tool (`tools/setup-db.php`)
- Icon generator (`tools/gen-icons.js`)
- `.gitignore`, `.github/copilot-instructions.md`, this changelog
