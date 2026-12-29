# Changelog

All notable changes to UnitHR are documented in this file.

## [2.11.0] - 2026-12-13

Security hardening release. No functional changes were intended; the whole
codebase was re-audited afterwards (lint, table/column checks, runtime crawl).

### Security
- **Installer guarded**: `install.php` refuses to run from the web on an
  existing installation (it previously re-imported `schema.sql`, which drops
  all tables and recreates the default admin). A lock file is written after a
  successful install; CLI re-installs remain possible.
- **Web-root hardening**: `.htaccess` rules block direct access to `*.sql`,
  `*.md`, `*.cmd`, `*.log`, lock and dotfiles; `includes/`, `docs/` and
  `migrations/` deny direct access; `uploads/` denies script execution.
- **Secrets moved out of source**: DB credentials, encryption key and the API
  HMAC secret now come from `includes/config.local.php` (gitignored, not
  distributed) or environment variables. `includes/config.example.php` is the
  template; the installer can create the local config from a browser form.
- **API tokens rotated**: every `uhr_users.api_token` was regenerated (the old
  values started as `rguid` and the schema dump was publicly reachable).
- **Global CSRF protection**: every POST form receives a session CSRF token
  automatically (output buffer) and POST requests without it are rejected
  (HTTP 403). Legacy state-changing GET links (`?a=del`, `?a=toggle`, ...)
  require a same-origin request.
- **Session hardening**: HttpOnly + SameSite=Lax cookies, Secure on HTTPS,
  strict mode enabled.
- **API authorization**: endpoints now honour UI permissions
  (`uhr_user_permissions`) and limit regular accounts to their own employee
  records; payroll endpoints require payroll view access; user search requires
  the users permission. CORS no longer uses `*`.
- **Action-level authorization** in the web UI: add/edit/delete actions now
  require the matching permission, not just module view.
- **Brute-force throttle** for web and API logins (10 failures / 15 minutes).
- **Legacy reversible password fallback removed** from `verify_password()`.
- **OTP codes are single-use** per account (`uhr_users.otp_last_step`).
- **Open redirect fixed** in notification links (only relative links allowed).
- **Stored XSS fixed** in disciplinary appeal decisions (sanitized rich text).
- `cron.php` is CLI-only for scheduled jobs; web access requires SuperAdmin.
- `display_errors` is disabled for web requests (errors go to the log).

### Database
- `uhr_users.otp_last_step` (int, nullable).
- API tokens rotated.
- Migration: `migrations/2026_12_13_security_hardening.sql`.

### Notes
- Recommended follow-up: change the admin password and re-enroll OTP
  authenticators, since the old schema dump exposed password hashes and OTP
  secrets.

## [2.10.0] - 2026-12-10

### Added
- `system` flag in every module's `info.php` (`'system' => true|false`).
  System modules can never be disabled. New `uhr_appmodules.system` column
  (migration: `migrations/2026_12_10_appmodules_system_flag.sql`).
- Application Modules screen shows a **Type** column (System / Regular) and
  locks the disable action for system modules.
- System modules: `users`, `userprofile`, `permissions`, `home`, `accesslog`,
  `appmodules`, `ess`, `notifications`, `reports`. All other modules are regular.

### Changed
- The hardcoded protected-module list in the Application Modules screen was
  replaced by the `system` flag from `info.php` (the source of truth).
- Routing and the disabled-module URL gate ignore `enabled = false` for system
  modules, so they cannot be disabled even by editing `info.php`.
- The module sync routine writes the `system` flag to `uhr_appmodules`.
- Side menu fills the full content height (`height: 100vh` shell layout).

## [2.9.1] - 2026-12-10

### Changed
- Side menu: removed the bottom "My Profile" link block
  (`border-top border-secondary mt-2 pt-2 pb-3`). The profile is still reachable
  from the navbar dropdown.
- Side menu now fills the full height of the content area (the inline
  `max-height: calc(100vh - 120px)` cap and the forced `100vh` height were
  removed, so the dark column reaches the footer without a gap).

## [2.9.0] - 2026-12-07

### Added
- **My Profile module** (`modules/userprofile`), reachable from the navbar dropdown
  and from the end of the side menu. Every signed-in user can:
  - update their email address (the linked `employeesmain` employee email is
    updated too when the account belongs to an employee);
  - change their password;
  - view, reveal, copy and regenerate their persistent API token.
- **Optional per-user OTP two-factor authentication.** Users enable or disable
  OTP for login from My Profile (QR setup, 6-digit code verification, and a
  password-confirmed disable). Login asks for an OTP code only when the account
  has OTP enabled and a secret configured.
- **Persistent per-user API tokens**: new `uhr_users.api_token` column
  (initially equal to the account `rguid`). REST clients authenticate with
  `X-API-Token: <token>` or `Authorization: Bearer <token>`.
- New API endpoints: `profile`, `change_password`, `regenerate_token`.
  `login` / `bind` / `ldap_bind` now also return the persistent `api_token`.
- `CHANGELOG.md` and a published release package under `D:\OpenCode\published`.

### Changed
- OTP is no longer forced for admins/HR staff on first login. The former
  `?action=setup-otp` page now redirects to My Profile, and `?action=change-password`
  redirects to the password card in My Profile.
- Signed bearer tokens are bound to the account's current API token, so
  regenerating the token revokes all previously issued bearer tokens.
- API authentication removed the plaintext password fallback (only
  `password_hash()` / `password_verify()` hashes are accepted).
- API error responses no longer expose SQL errors or stack details.
- Application version bumped to 2.9.0 (module versions are tracked separately).

### Fixed
- **Notifications send error**: `Call to undefined function notifications_send_scope()`
  when using `?module=notifications&a=send`.
  - Added the missing `notifications_send_scope()` (user / group / global scopes).
  - Added the missing `notifications_user_id_for_employee()` helper used by
    superior and employee notifications.
  - Fixed `notifications_insert_for_user()`: it referenced undefined variables
    (`$uid`, `$data`) and had a placeholder/column count mismatch, which made
    every notification insert fail silently.
- `?action=change-password` duplicate implementation removed in favour of the
  My Profile page.

### Database
- `uhr_users.api_token` (`varchar(200)`, unique, nullable) with existing rows
  backfilled to their `rguid`. No other schema changes; OTP uses the existing
  `otp_secret` / `otp_enabled` columns.
