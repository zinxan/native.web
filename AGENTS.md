# zinxan/native-web

`native-web` reports PHP and browser errors from Laravel websites and web apps to NativeWatch. It builds on `native-core` with web runtime/request context, request-scoped cleanup for multi-user servers and Laravel Octane, and same-origin protection on `/_nativewatch/browser-errors`. Read `packages/native-core/AGENTS.md` first.

---

## 1. Rules

- Put features shared with desktop and mobile apps in `native-core`, not here.
- Never leak user scope, breadcrumbs, deduplication cache, or request-local `beforeSend` callbacks between HTTP requests: keep `snapshotBeforeSend()` on `booted` and `resetRequestState()` on `terminating` and Octane `RequestReceived` in `WebServiceProvider::bootPlatform()`.
- Never inherit single-device `FileConsent` on multi-user websites: keep `reportingConsent()` returning `null`, and document per-visitor gating via `beforeSend()` or conditional script rendering.
- Never capture client IP addresses or server hostnames unless `send_default_pii` is `true`.
- Keep query strings and fragments out of `context.request.url` (`$request->url()`) and browser report URLs/frames so sensitive tokens in URLs are not captured by default.
- Keep same-origin verification (requiring positive `Origin`/`Referer` evidence) enabled by default for `/_nativewatch/browser-errors` on web platforms, and allow web apps to add `web`/CSRF middleware via `nativewatch.browser.middleware`.
- Keep `conflict` entries in `composer.json` for `zinxan/native-desktop` and `zinxan/native-mobile` so only one platform provider is active per application.

---

## 2. Tests

- Put tests in `packages/native-web/tests/`. They run in the root `Packages` suite.
- Register the provider after configuring `nativewatch.*`: `$this->app->register(WebServiceProvider::class)`.
- Fake HTTP with `Http::fake()` and call `Http::preventStrayRequests()`.
