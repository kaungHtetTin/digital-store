# Nexa Digital Shop

Laravel 13 + React 19 + TypeScript + SQLite digital-product reseller application. Includes a responsive storefront and admin panel, prepaid MMK wallets, manual payment review, supplier-backed orders, monthly subscriptions, and customer/staff chat.

Detailed requirements: [project specification](docs/project-specification.md). Actual coverage and remaining work: [implementation status](docs/implementation-status.md).

Set the shop name, logo, public support contact and optional additional Help instructions in **Admin > Settings** as a super-admin. Branding can be selected later; no source-code edit is required. Help instructions are plain text and can be cleared to hide the additional section.

Catalog staff can add optional Myanmar product names, descriptions and duration labels in **Edit product**. Blank fields fall back to English. The storefront uses the customer's account language, supplier sync preserves these translations, and accepted order names remain fixed to their checkout snapshot. Product translations do not alter pricing or billing terms.

Guests can choose English or Myanmar in the sidebar/footer. This public preference persists in the browser and is used for registration; signing in uses the account's saved language. **Category settings** also supports an optional Myanmar name while preserving canonical category filters and product mappings.

Myanmar interface text covers storefront/checkout/top-ups, customer profile/security/subscriptions, admin catalog/payment/user management, finance, supplier recovery and privacy operations. Named text templates preserve amounts, dates, recovery codes and operator-provided reasons. Role/status/filter labels keep canonical API values. The Myanmar dictionary is a separate public asset loaded before applying the selected language; a failed language switch preserves the open form and offers a retry. Actual merchant copy, provider/backend messages without a known translation, and native-language editorial review remain publishing tasks.

Shared navigation, theme controls, notification counts/empty states and app update/offline notices also support Myanmar. The standalone offline page has its own English/Myanmar selector using only the public guest language preference. Wallet and purchase operations require an online connection; an app update waits for explicit acceptance before clearing an open form.

Chat disables sending while the browser reports it is offline. Text/image drafts stay editable in the open tab; reconnecting enables an explicit send and never submits the draft automatically. The keyboard shortcut also checks the current connection before making a request. Private chat attachments require online authorized access and are excluded from the PWA cache.

Notifications include paginated history with All/Unread/Read filters, individual read actions and mark-all-read. The bell counts unread updates across the full history. Opening an update follows its related page; browser Back preserves the notification filter/page.

## Local setup

Requires PHP 8.4.1+ (locally tested on PHP 8.5) with PDO SQLite, BCMath, GD/WebP, mbstring, fileinfo, OpenSSL and Zip; Composer; Node 22+ and npm. Installed package constraints/lockfiles are authoritative for precise compatibility.

```powershell
composer install
npm.cmd install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate
```

For a **local sandbox only**, set `SHOP_DEMO=true` in `.env`, then run:

```powershell
php artisan db:seed
npm.cmd run build
php artisan serve --host=127.0.0.1 --port=8000
```

Open `http://127.0.0.1:8000`. Development sandbox credentials:

| Account | Email | Password |
| --- | --- | --- |
| Customer | alex@nexa.test | NexaCustomer!2026 |
| Super administrator | admin@nexa.test | NexaAdmin!2026 |

Verification and password-reset emails require the database queue worker below. Their queued payloads are encrypted; expired or superseded links are suppressed before sending. Registration can succeed while mail transport is temporarily unavailable because its email intent is saved atomically with the account. The local log/array mail transports do not deliver external email.

Account passwords require at least 10 characters (12 for initial admin creation), with a maximum of 72 UTF-8 bytes and no null characters. Login and reauthentication use the same byte limit. Password and confirmed email changes revoke outstanding reset links; no password is silently shortened.

Turning off renewal or pausing it cancels an unsent automatic renewal and releases its reservation once. Purchases already committed to dispatch retain their original identity and may still complete. Paid-period dates are preserved; a canceled due-cycle purchase requires fresh, authorized reactivation. Explicit initial/reactivation purchases are separate from future renewal consent.

The login screen can fill these credentials. The customer receives 150,000 **sample MMK** once. Payment destinations, catalog products, supplier balance and fulfillment are sample fixtures. Never send real money to sandbox destinations. Demo mode is refused outside `local`/`testing`.

Run these in separate terminals for background purchases, notifications, monthly renewals, catalog sync and live chat:

```powershell
php artisan queue:work database --sleep=1 --tries=3
php artisan schedule:work
php artisan reverb:start --host=127.0.0.1 --port=8080
```

Configure local Reverb credentials in `.env` (`REVERB_APP_ID`, a public `REVERB_APP_KEY`, private `REVERB_APP_SECRET`, host/port/scheme), and set `BROADCAST_CONNECTION=reverb`. Chat falls back to authenticated polling if WebSockets are unavailable. Staff viewing/replying hints and customer typing indicators use expiring shared-cache heartbeats; private-note activity stays staff-only and no draft text is transmitted. Customers can leave messages anytime and see configured support hours. `BROADCAST_CONNECTION=log` can be used without a WebSocket server. Local emails use Laravel's configured transport; the default log transport writes to `storage/logs/laravel.log` and does not send email.

For frontend hot reload, use `npm.cmd run dev` alongside Laravel instead of rebuilding after every edit. After backend job changes, restart workers with `php artisan queue:restart`, then relaunch the worker process. Do not use multiple development servers against the same port.

## Live provider setup

Use a separate fresh production database, `APP_ENV=production`, `APP_DEBUG=false`, `SHOP_DEMO=false`, HTTPS, secure encrypted sessions, a configured mail transport, private storage and supervised workers/scheduler/Reverb. Never copy seeded development accounts or demo financial records to production.

Create the first administrator with `php artisan shop:admin owner@example.com`; it prompts for a password rather than putting it in command arguments. Verify the email and configure an authenticator from Account settings. Production admin APIs require confirmed staff MFA.

In Admin → Settings, configure the provider buyer key, MMK per native VND/USD unit, store policies, and support hours. Sync the catalog, set retail prices, and publish supported products. Native provider currency is separate from the customer MMK wallet. Replenish the supplier wallet externally and record confirmed funding in the supplier-funding register.

Catalog sync validates transport status, original JSON list type and the entire supported product/requirement batch before writing. It preserves local pricing/content, imports new products as drafts and retains encrypted normalized supplier snapshots. Failed attempts appear in Products and operational checks. An empty result requires explicit supplier verification and confirmation in Products; scheduled syncs never auto-confirm it. The CLI equivalent is `php artisan shop:sync --confirm-empty`, used only after verifying the empty result.

All provider calls originate in Laravel. Purchases use one persisted provider idempotency key and encrypted request snapshot per order. A timeout or ambiguous response retains reserved funds for reconciliation. Never create a replacement purchase to recover an uncertain order. API documentation: [Canboso Swagger](https://canboso.com/api/swagger/).

Supplier transport refuses automatic redirects and limits advertised size, download progress and decoded response writes to an 8 MiB policy. Temporary response storage spills after 1 MiB; up to 1 MiB of a received purchase prefix can be retained in encrypted attempt evidence when a limit is exceeded. Oversized purchases stay reserved for reconciliation, with no automatic replacement. Curl and PHP stream handlers are checked against loopback chunked/gzip fixtures, including valid compressed responses and the exact boundary. Decoder scratch memory is additional to stored-body bytes; this is not a whole-process memory or throughput guarantee.

Only enable recurring products after the supplier confirms renewal/extension behavior and duration. Repeated purchase may issue a replacement account. The customer must explicitly authorize recurring wallet deductions; a wallet balance alone never activates upstream service.

Live buyer credentials, real payment destinations, supplier renewal guarantees, branding, and final customer policies remain operator inputs. See the specification's outstanding decisions before launch.

## Verification

```powershell
npm.cmd run build
php artisan test
node tests/concurrency.mjs
node tests/capacity.mjs
php artisan shop:health
php artisan shop:health --operations
php artisan shop:backup
php artisan shop:backup-verify
php tests/verify-backup.php
```

The concurrency harness creates a separate SQLite file and JSON report under ignored `artifacts/`. Twenty-five races wait for two actual PHP processes to reach a barrier before proceeding. They cover wallet competition, one-use recovery, double/conflicting approval, renewal scheduling and duplicate durable deliveries, cancellation/pause against dispatch, credential changes, late login writes and late session rotation after sign-out, unchanged refund/adjustment retries, competing full refunds competing wallet debits, identical/conflicting checkout requests and one quote with competing client keys. Five additional scenarios terminate an owned PHP worker before dispatch, after synthetic supplier acceptance, after receipt storage, before transaction commit and after commit before queue acknowledgement. Recovery reclaims the original durable job after controlled lock/queue expiry, preserves its request identity and checks one capture/notification plus harmless duplicate delivery. Wrong filenames, mismatched database tokens and paths outside the generated artifacts directory are refused before migration/seed. Set `NEXA_TEST_PHP` to choose another PHP binary. These 30 scenarios establish selected local correctness boundaries; the supplier fixture assumes idempotent replay and does not establish the live provider's guarantees or production capacity.

The backup verification extracts an archive, checks SQLite integrity/foreign keys and decrypts stored order/catalog payloads without calling the supplier.

The capacity harness uses a separate generated database, fifty native PHP clients and four queue processes by default, matching the owner's launch estimate. Each client performs account reads, quote/purchase acceptance and two chat writes; the queue uses synthetic HTTP fulfillment, array mail and null broadcasting. A separate burst measures shared provider-budget admission/deferral. The JSON report includes operation latency, queue age, per-process admission and final financial reconciliation. These are local controller/service timings, excluding HTTP middleware, browser/TLS/network and real supplier latency. Set `NEXA_CAPACITY_CLIENTS` to 1–50 to vary this local tool profile; this is a harness bound, not the shop's customer limit. The queue phase allows rate-limited orders to cross a supplier window; a 50-purchase burst can take over one minute. Agree arrival rates/latency targets and test the intended host before treating this local profile as production capacity approval.

Browser verification currently uses installed Windows Microsoft Edge through Playwright. With the sandbox server, queue worker and Reverb running:

```powershell
node tests/browser.mjs
node tests/realtime.mjs
node tests/pwa.mjs
node tests/catalog-admin.mjs
node tests/cost-valuation.mjs
node tests/authenticator.mjs
node tests/account-privacy.mjs
node tests/supplier-recovery.mjs
node tests/chat-browser.mjs
node tests/history-browser.mjs
node tests/localization-browser.mjs
node tests/notifications-browser.mjs
node tests/report-browser.mjs
node tests/correction-browser.mjs
node tests/roles-browser.mjs
node tests/upload-browser.mjs
node tests/security-browser.mjs
```

These browser scripts create sample accounts, purchases and messages in the local demo database. Privacy checks close their synthetic accounts and leave profile anonymization disabled; irreversible privacy tests run in an isolated test database. They are development-only harnesses; they must not target a live shop. Screenshots are written to ignored `artifacts/`. Browser paths can be adapted for other supported environments; cross-browser testing is still required before production sign-off.

The authenticator and localization browser checks each provision an isolated database/server, avoiding the main shop's authentication budget. Authenticator checks enroll, recover, rotate, remove and close a temporary account. Localization checks cover real preference/renewal-consent persistence, failed dictionary loading with draft preservation, safe text templates, a dummy recovery-code download and 320/768/1440 px layouts. Run scripts that use the main shop sequentially; the PWA check temporarily replaces and restores its generated worker.

The supplier-recovery browser check provisions its own isolated SQLite database and temporary local server. It verifies retrieved delivery, terminal failure/refund, confirmed uncharged release and supplier-credit accounting without changing the main demo wallet.

The chat browser check also uses an isolated database/server. It verifies three-party activity/private-note visibility, customer typing and clearing activity on thread changes, the customer support launcher, filtering across 107 loaded conversations, reassignment, restricted linked-request summaries, drafts/navigation, unchanged retries after a lost response, keyboard access, history scrolling, attachments, private notes, polling redaction and English/Myanmar responsive layouts. In the app, Ctrl or Command + Enter sends a message; Enter adds a new line. Drafts stay in memory on this chat page and clear when leaving it or signing out.

The history browser check creates an isolated database/server with 60 synthetic purchases and 121 balanced wallet entries. It verifies older pages, URL filters/reload, list/detail context, delayed search and delivery isolation, errors/retry, out-of-range correction and 320/768/1440 px layouts. It does not use live supplier accounts or the main sandbox wallet. Customer history supports date/status/reference filters, product-name order search, posted wallet balance breakdowns and in-memory delivery reveals scoped to one order.

The notification browser check uses the same guarded isolated fixture. It verifies history and unread counts beyond 50 updates, URL pages/filters, individual read actions, destination/Back context, stale-response isolation, retry, page correction, mark-all-read and 320/768/1440 px layouts. It sends no live mail or supplier request.

The report browser check provisions its own isolated database/server. It verifies that delayed report/ledger responses and retry errors cannot replace newer filters, that exports match the displayed range (including default dates), and that funding errors can be retried. It downloads a real empty-range CSV and checks report actions at 320/768/1024/1440 px. Admin records, reports and subscription/funding lists share request guards; changing filters hides prior results until the current query succeeds. Same-query operational refreshes keep panels mounted to preserve focus and open editors.

Financial CSV files use UTF-8 with a byte-order mark. Six metadata records identify the export, generation time, timezone, currency, filters and journal cutoff; a blank record precedes the table header (record 8). For automated imports, read CSV records and skip the seven-record preamble. Descriptions may contain quoted newlines. Files include all matching rows regardless of UI pagination; journals posted after the captured cutoff are excluded. Reports use a single database snapshot, and empty exports still include metadata.

Refund/adjustment editors retain one request identity after an uncertain response and lock its submitted values for an unchanged retry. The admin warning lets you resume it after closing the dialog or moving between admin sections. Pending details stay in memory only: review the ledger before making a new correction after leaving/reloading the admin workspace. `node tests/correction-browser.mjs` uses an isolated database to drop an accepted adjustment response, replace an accepted refund response with unreadable content, and verify unchanged retries, close/resume, navigation and exactly one credit/refund. Backend tests also verify atomic audit failure rollback and retry conflict checks.

`node tests/roles-browser.mjs` creates isolated synthetic staff accounts and checks all five staff roles, customer and suspended-staff views. It verifies sidebar sections, restricted direct URLs, 320 px menus, support balance/secret restrictions, finance delivery-entry restrictions, refund/adjustment controls, invitations, exports and subscription pause controls. The MFA UI-gate check uses a read-only bootstrap projection; StaffWorkspaceTest separately verifies actual production-mode API gates. Suspended staff keep their own support access but receive no admin entry link or staff-MFA setup prompt. No live staff account is created or modified by this harness.

Proof, chat-image and admin-artwork uploads show native transfer progress, then wait for a valid server confirmation. Failures preserve the selected file/draft and existing retry identity. A confirmed submission followed by a failed list refresh is reported separately. On short mobile chat screens, secondary activity hints yield space to the upload composer. `node tests/upload-browser.mjs` uses a generated database and private storage under `artifacts/`, a throttled native upload and response-stage interception to verify percentages, confirmation waits, invalid responses, unchanged retries, expired-session clearing, late editor isolation, image-removal acknowledgement and English/Myanmar mobile layouts. It verifies one stored proof/chat file per accepted operation. No payment proof is approved or live supplier called.

Dynamic pages and API/error responses use private/no-store, nosniff, no-referrer and framing-denial headers. A navigation CSP limits frame ancestors, base URLs, form destinations and objects. `node tests/security-browser.mjs` verifies real server CSRF-token fallback, an expired guest-login session followed by a fresh-token explicit retry with the draft retained, HttpOnly/SameSite cookie behavior, private shell/error headers and native framing denial. The token-fallback relay removes fetch metadata before contacting the real server; modern browser same-origin metadata remains supported. No mutation is automatically replayed after a 419. Set `SESSION_SECURE_COOKIE=true` with HTTPS production hosting and verify proxy/cookie behavior there.

## Financial and operational safeguards

- Authenticator setup expires after 15 minutes. Recovery codes work once with the account password; only encrypted hashes are retained. Regeneration/removal requires password plus a fresh authenticator code or unused recovery code and revokes other sessions.
- Account closure requires settled funds, purchases, paid subscription periods and support. Closure revokes access and stops future renewals. Profile anonymization is disabled by default and requires an approved retention policy, eligibility review and super-admin reauthentication; financial/support/file/backup records remain separate.
- Customer funds are integer MMK. Supplier cost conversion uses exact decimals and rounds up to whole MMK.
- SQLite uses WAL, a busy timeout and IMMEDIATE transactions; network calls happen outside financial transactions.
- Reservations, captures, releases, approvals and refunds post balanced immutable journal entries. Database triggers guard wallet nonnegativity and posted journal immutability.
- Append-only purchase attempt history records dispatch boundaries and encrypted responses before local capture. A valid saved receipt can finish the original purchase without another supplier call. The admin history displays bounded metadata only; earlier purchases have no fabricated history. Purchase notification jobs use the same database queue and commit with local acceptance.
- Finance staff can preview and document supplier-cost valuations from order management. Corrections append balanced differences, preserve original charge evidence, and leave customer wallets unchanged.
- Order operations can record verified supplier outcomes with password/MFA confirmation and immutable evidence. Retrieved credentials stay encrypted; finance staff cannot enter delivery credentials. Terminal failure refunds remaining customer funds and recognizes the net supplier cost as a fulfillment loss. A separately received supplier credit restores supplier prepaid value and reduces the appropriate cost account; it never credits a customer wallet.
- Uploaded proofs/chat images are validated, re-encoded and stored privately. The shared service also processes product artwork and payment QR uploads: JPEG/PNG/WebP, up to 5 MiB encoded, 16 million pixels and 12,000 pixels per dimension. Corrupt images return validation errors; failed writes cannot create phantom proof/message/image records. Partial chat batches are cleaned up, and failed replacements preserve existing artwork/QR mappings. Delivered credentials, supplier keys and replay payloads are encrypted.
- Unread support emails use the database queue and a configurable quiet period per conversation (default five minutes). Reading the conversation or disabling support emails suppresses delivery. Reminders contain a reference/link and exclude message content. Settings saves send edited fields only, preserving unrelated configuration.
- The PWA caches public assets only; financial requests and private account responses remain online-only. Production builds generate a versioned service worker with an optional reload prompt. Deploy the generated public/sw.js together with public/build.
- `shop:backup` makes a consistent SQLite snapshot and private-file archive under `storage/app/backups`, checks database integrity and per-file manifest checksums, then publishes the ZIP atomically. Earlier backups remain intact. The operations panel checks archive presence/size and failed or unfinished attempts; `shop:backup-verify` rechecks the saved archive fingerprint and manifest without extraction. Protect/encrypt archives before external storage. Back up `APP_KEY` separately; losing it makes encrypted records unrecoverable.
- The admin overview shows operational warnings for stale scheduler/worker and completed scans, due queue backlog, failed jobs, stalled/review orders, overdue untouched renewals, old pending top-ups and local backup age. `shop:health --operations` returns a failing exit status while these warnings exist. `shop:heartbeat` runs each scheduled minute and queues a deduplicated database-worker probe; running it manually records a single observation, not ongoing supervision. See the deployment runbook for thresholds and remaining monitoring work.
- After restoration, pause sales/workers and reconcile provider-side activity before replaying local jobs. A restored database may predate an already-executed supplier charge.

Further operational instructions: [deployment and recovery](docs/deployment-and-recovery.md).

Session changes coordinate across tabs using public start/end signals with a storage-event fallback. Other tabs clear private views before rechecking the server. An account-context header rejects stale SPA requests after a shared-cookie account switch, without replaying mutations. Full-document history restores reload before displaying private views. `node tests/session-browser.mjs` exercises these boundaries in isolated storage; ordinary tab switching preserves form drafts. Production and other-browser lifecycle verification remains required.

`node tests/contrast-browser.mjs` checks rendered solid-background text, placeholders and field boundaries in both themes, storefront hover arrows, and sampled 44px mobile task controls/reflow. It writes JSON measurements and screenshots under `artifacts/`; gradients, opacity effects and remaining interactive states still require manual accessibility review. `node tests/browser.mjs` now owns its seeded database, private storage, HTTP server and queue environment, so repeat purchase tests do not deplete the main sandbox wallet.

`node tests/zoom-browser.mjs` checks native 200% Edge zoom and 320 CSS px reflow using its own persistent browser profile and database/storage. It verifies preserved English/Myanmar drafts, keyboard table scrolling, resize-aware Tab stops and reachable menu/dialog/checkout/chat/report actions. Native screenshots and viewport/DPR evidence are saved under `artifacts/`; it does not submit a purchase or top-up. Overflowing tables now have named regions and localized keyboard instructions.

Sign-ins now carry a private credential binding and a separately revocable authorization nonce. Apply migrations before starting the updated app; existing unbound sessions need fresh sign-in. Ordinary sign-out preserves other devices, while password/security actions revoke their older credentials. Expired authorizations are cleaned hourly with `shop:sessions-prune`. Live provider integration checks are deferred to a future phase at the owner's request; the current app remains an explicitly labeled sandbox until production setup and controlled live verification.

## Browser coverage and launch decisions

The general, PWA and localization harnesses accept `NEXA_BROWSER=edge|chrome|firefox|webkit` (default Edge). `NEXA_PLAYWRIGHT_ROOT` can select an already installed `playwright-core` package directory with its matching browser binaries. It does not install dependencies or download engines. For example, set `$env:NEXA_BROWSER='chrome'` then run `node tests/browser.mjs`. Unset these variables to restore project defaults. Native Firefox/WebKit must match the selected runtime; unavailable binaries fail before fixture setup.

These three harnesses own generated SQLite databases/storage and native PHP servers, and write engine-prefixed screenshots/diagnostic JSON under `artifacts/`. Other older scripts may use the main demo: follow their individual isolation notes above. Raw browser `pageerror`, DOM ErrorEvent and unhandled-rejection checks remain strict; a diagnostic report with `strictGatePassed=true` alone does not prove all functional assertions completed.

Local Edge 158 and Chrome 157 general/PWA flows passed. Firefox 155 with its matching installed Playwright core 1.63 passed general, PWA and localization flows. Windows WebKit 26.6 completed those functional assertions but failed the raw browser-error gate on fetch access-control diagnostics during document navigation; it is not a clean pass or Safari/iOS certification. See the implementation record for exact limits. The PWA harness stops only its owned server to verify a real connection-refused document fallback, then restarts it for explicit reconnect; simulated offline still verifies private API/attachment rejection and draft behavior.

The owner confirmed about **50 concurrent customers** and that **hosting/domain are not selected**. Live integration remains deferred. Local service/process contention evidence is recorded in the deployment runbook; actual deployment, HTTPS, mail, provider acceptance/renewal guarantees and physical-device/accessibility checks remain launch work.

Super-admin settings now include optional estimated supplier cost per order, aggregate unresolved exposure and accepted-charge increase allowance. Blank disables each control; zero percent reviews any increase. Configure approved values before production sales. These reduce exposure and never guarantee a supplier-side maximum charge. Full policy and recovery details are in the deployment runbook.

To exercise the fifty-client local workload with deterministic exposure controls, set `$env:NEXA_CAPACITY_GUARDS='1'` and run `node tests/capacity.mjs`. The generated fixture uses a 9,000 MMK per-order cap, 9,000 MMK times client count for global unresolved exposure and zero-percent cost increase. These values are test-only, never settings for the main shop. The completed fifty-client guarded run is recorded in implementation-status.md. Queue delivery-age percentiles include retries and are not customer completion percentiles.

Super-admin Settings also has **Minimum estimated gross margin (%)**, an optional integer 0-99. Blank disables it; zero permits break-even. The rule compares supplier cost with confirmed retail, refuses inadequate/unknown estimates before reservation or a first unsent dispatch, and preserves an already-sent purchase for recovery. Accepted costs breaching the frozen threshold enter review without an extra customer debit. Merchant values remain unconfigured until approved.

Bulk pricing preserves supported decimal precision until one final round-up to the chosen MMK increment. Saved previews now include the conversion rate, expire at five minutes, and apply all reviewed prices/audits atomically. After deployment, create a fresh preview; older tokens are refused. Changing FX or a product while reviewing requires another preview.

The admin catalog shows the configured MMK conversion rate, estimated unit cost, profit, markup on cost, gross margin and minimum-margin policy status. Amounts are estimates for pricing decisions, not confirmed supplier charges. Percentages display two decimal places; the policy comparison stays exact. Unsupported duration costs and missing/invalid conversion data display unavailable. These staff-only fields are excluded from customer catalog and subscription responses.

Operational checks include free/total space and write-access observations for local private files, backups and SQLite storage, without exposing their server paths. `SHOP_MIN_FREE_STORAGE_MB` defaults to 512 MiB; zero disables the space threshold while keeping availability/write checks. Missing locations and invalid settings warn. These read-only filesystem observations do not certify hosting quotas or future upload/backup capacity.

Supplier wallet monitoring records the existing **Check supplier wallet** action in the admin overview. The dashboard then shows the last successful amount/time and warns about stale/failed reads or low funds. Super-admin Settings has independent VND/USD alert thresholds: blank is unconfigured, zero alerts at an empty wallet, and a balance at or below the threshold warns. These are supplier-native balances, separate from MMK customer funds and the funding ledger.

Automatic checks are disabled by default (`SHOP_SUPPLIER_WALLET_CHECKS=false`). After future provider/hosting approval, configure the native threshold and enable that flag, refresh cached configuration, and run the documented scheduler. `shop:supplier-wallet-check` also respects the flag: disabled returns success with a skipped message; enabled low/unconfigured/failed checks return nonzero. No live check was performed during implementation.

## Configure your shop identity

In **Admin > Settings > Storefront**, save your shop name and optional public support contact. Use **Shop logo** to upload, replace or remove a JPEG/PNG/WebP image (up to 5 MiB); a square logo generally works best. Logo uploads save separately from the text settings, so an in-progress form stays intact. No final name/contact/logo has been applied to the main sandbox; the owner can configure them later.

Branding updates the website name/logo, Help/contact, chat/login labels, wallet label, recovery-code download heading, document icons and PWA manifest. Recovery files use the generic authenticator-recovery-codes.txt filename. The manifest dynamically supplies 192/512 PNG icons that preserve the uploaded aspect ratio. Verification/reset email headers and default sender display names use the saved brand; SMTP address/credentials remain deployment configuration. Existing installed-app icon/name refresh timing is controlled by the browser. Removing a custom logo restores the built-in mark.

Committed older logo files remain private so an online backup can restore the logo referenced by its database snapshot. They are not available through old public URLs. Failed/uncommitted uploads are cleaned up. Include these files in the existing private-file backup/retention policy. Deploy the deletion of the old static `public/manifest.webmanifest`: that URL is now a Laravel route and a leftover static file would mask the dynamic branding.

Use **Admin > Settings > Mail configuration test** to submit a fixed test to your own verified super-admin email. SMTP secrets stay in deployment configuration. The limit is two attempts per ten minutes; submission is not proof of inbox delivery. Local log/array mailers do not deliver external mail.

Use **Admin > Settings > Financial maintenance mode** to pause new purchases, top-ups, subscription billing, manual wallet adjustments and supplier-funding entries while existing orders, reviews, refunds, support and reconciliation continue. Leave workers/scheduler running for this pause. Disable it to resume eligible renewals under their original due dates and seven-day retry policy. This is separate from the purchase-only sales pause and the shutdown required for a database restore.

`node tests/realtime.mjs` now owns its HTTP/Reverb processes, generated database/storage and synthetic credentials. It checks authenticated frames, private-channel denial, read receipts, duplicate/reordered redaction updates, stale HTTP responses, polling during an actual local Reverb outage, draft preservation and authenticated reconnect/history. It stops only its own processes. Engine-prefixed reports/diagnostics are under artifacts; no running main-shop server is required. Use the existing NEXA_BROWSER/runtime options for an installed engine.

The realtime check also terminates three owned PHP workers at pre-publication, post-publication/pre-acknowledgement and post-acknowledgement barriers. It verifies original-job recovery, safe duplicate invalidations and one persisted/rendered message. Its test-only helper validates the generated database token/storage and synthetic local transport; negative guard checks are included. Reserved-job expiry is advanced only inside that fixture, while production retry timing remains a host acceptance check.

## Dashboard financial periods

Admin Overview now defaults to the current Myanmar month through today. Apply From/To dates to review posted receipts, completed/net sales, refunds, cost and estimated gross margin for up to 366 days. Wallet balances, customer counts, pending top-up value, order backlogs and recent orders remain current. Invalid ranges keep the controls available for correction.

Use **Metric definitions and financial report** or **View period ledger** to open the same resolved period. Margin uses net recognized sales; it is unavailable for zero/negative net sales and remains subject to unknown/estimated cost warnings. This is a financial reporting measure, separate from the catalog's purchase-pricing margin policy.

## Customer catalog filters

Customers can combine search, category, brand/service, availability and inclusive MMK price bounds, then sort by recommended order, name or price. Filters remain in the URL when reloading or using browser Back from a product. Reset preserves unrelated query parameters. Price filtering uses the displayed starting price for products with several durations; unknown stock is shown separately from confirmed availability, including on mobile.

For the isolated catalog browser checks in PowerShell, set `$env:NEXA_BROWSER_SCOPE='catalog'` before `node tests/browser.mjs`. Remove that environment variable to run the complete general browser flow. Existing browser/runtime selection options also apply. Each run owns its generated database, private storage and HTTP server.

In **Admin > Products > Edit product**, use **Product URL slug** to set the public URL and **Display order** to order recommended products within their featured group. Lower numbers appear first; ties use product ID. Changing a slug stops previously shared product URLs from resolving, so choose it before sharing links when possible. Supplier synchronization preserves these local settings. Deployments require the `add_display_order_to_products_table` migration before serving the updated application.

## Admin record filters

Customer search includes name, email and stored phone. Orders offer exact customer email, purchased product name, supplier code, payment state and minimum pending hours; age applies to queued/processing/review-required orders only. Subscriptions have independent billing/entitlement states and Due from/to dates, separate from record-creation From/To dates. Dates use Myanmar time.

Top-ups and ledger can filter archived payment methods. The ledger's receipt-method control selects original top-up credits; it does not assign a funding source to later purchases. Customer ledger filtering includes the related order-accounting journals, and actor filtering uses the journal's recorded actor. Ledger exports retain these selections. The filter row scrolls within its own viewport, keeps Apply/Reset reachable, preserves pending draft edits, and remains available for correcting errors.

Use **Admin > Subscriptions > Inspect subscription** to review the current authorization, paid period, next billing date, pause reason and paginated billing cycles. Cycle order links open the existing order workspace for fulfillment and permitted purchase-attempt history. Admins with audit access can also review the subscription's recorded audit events; finance/support receive the subscription/cycle view without audit history. The inspection is read-only and excludes credentials and supplier purchase inputs.

Use **Admin > Customers & staff > Inspect account** for profile and permitted histories. Orders, top-ups, subscriptions and support conversations link to their existing management screens. Administrators can also inspect recorded session metadata and scoped audit events; support does not receive financial, session or audit sections. Session IDs, IP addresses, cookies and payloads are excluded. Status/role changes and wallet adjustments remain in the separate Manage workflow.

In **Customers & staff > Manage > Account recovery links**, enter a link-request reason and queue a standard verification or password-reset link to the saved email address. Ordinary admins can assist customers; staff-account links require a super administrator. Verification is disabled for an already verified email. Requests are audited and limited; queued status is not inbox-delivery confirmation. If confirmation is uncertain, use **Retry original link request** unchanged. After closing/reloading the dialog, review the user's audit history before sending again. Passwords and sign-in links are not returned to staff.

In **Admin > Payment methods**, configure the method type and optional provider/bank name alongside the holder, destination and instructions. These labels describe a manual payment method; they do not connect a payment gateway. Submitted top-ups retain the original metadata and destination after edits or archival, and staff review displays those saved details. Saves and archives commit with their audits. Deploy the `add_classification_to_payment_methods_table` migration before using the updated editor; existing methods receive neutral defaults until configured.

In **Admin > Top-up requests > Review request**, use **Message to customer / rejection reason** for text shown in customer history and notifications. Rejection requires this message. **Private reviewer note** is separate, encrypted, restricted to payment reviewers and saved read-only with the decision; it is excluded from customer APIs and email. Deploy the `add_private_review_note_to_topups_table` migration before the updated review form. Existing historical reason messages keep their original public meaning.
