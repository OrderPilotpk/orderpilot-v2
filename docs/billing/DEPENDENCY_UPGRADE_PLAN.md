# Laravel 11 to 12 upgrade plan (separate PR, not part of #249)

Why: Laravel 11 no longer receives security fixes. Three high advisories remain on `laravel/framework` 11.56.1 and are patched only in 12.74+ / 13.x: CVE-2026-142610 (numeric validation DoS), CVE-2026-142612 (crafted JSON DoS), CVE-2026-48019 (CRLF in the `email` rule). OrderPilot uses all three code paths (API validation, JSON bodies, sign-up e-mail).

Compatibility evidence gathered: PHP is 8.2 locally and `composer.json` requires `^8.2`, which Laravel 12 supports; `composer outdated` shows `laravel/framework` 12.77.0, `laravel/sanctum` 4.5.0 and `laravel/tinker` 3.2.0 available.

Plan (one PR off `develop`, after #249 is merged):
1. Branch off `develop`; record the green baseline (backend 3861 tests, PostgreSQL job, frontend, webui).
2. `composer require laravel/framework:^12.77 laravel/sanctum:^4.5 laravel/tinker:^3.2 --with-all-dependencies`; follow the official 11 -> 12 upgrade guide: check the `bootstrap/app.php` middleware configuration (trusted proxies, throttle, custom middleware), the `Request` and `UploadedFile` changes, Carbon 3 behaviour, and the changed model/date casts.
3. Run the full backend suite and the PostgreSQL job; fix only compatibility breaks; no feature work.
4. Run the Playwright journeys (28) against a disposable backend.
5. Deploy to staging first; watch queue, scheduler and the auth/me cost test; keep the previous image for rollback (no migrations are part of this change).
6. Frontend, separately: react-router-dom 6 -> 7 and zod 3 -> 4 each in their own PR with the route-matching and form-validation test suites as the safety net.
Rollback: redeploy the previous image; the upgrade carries no schema change.
Owner decision needed: schedule before the controlled pilot, or accept the residual DoS risk behind WAF/request-size limits for the pilot only.
