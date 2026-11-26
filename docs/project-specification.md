# Digital Product Reseller Platform — Detailed Specification

Version: 1.3
Prepared: 23 November 2026  
Status: Implementation specification; proposed defaults and outstanding business decisions are identified below.  
Original brief: [requirement.md](../requirement.md)

## 1. Purpose and business model

Build an online shop selling digital services such as ChatGPT, Gemini, Canva, and other products made available by the upstream supplier. The platform acts as a reseller, with its own customer accounts, retail prices, prepaid customer wallets, order records, and administration panel.

The supplier provides the product catalog and fulfills purchases through its API. Customers interact only with this platform. Availability of a particular brand or subscription is determined by the supplier catalog and the admin's publishing choices; the examples in the brief do not guarantee supplier inventory.

```mermaid
flowchart LR
    C[Customer React app] --> L[Laravel application]
    A[Admin React panel] --> L
    L --> D[(SQLite database)]
    L --> F[Private proof and delivery storage]
    L --> Q[Durable jobs and scheduler]
    Q --> P[Canboso supplier API]
    P --> Q
```

Business sequence:

1. The operator independently funds the platform's supplier wallet.
2. The platform synchronizes products and supplier prices.
3. Admin configures MMK retail prices and publishes selected products.
4. A customer transfers MMK using an enabled payment method and submits proof.
5. An authorized admin verifies actual receipt and approves the top-up.
6. The platform credits the customer's local wallet exactly once.
7. The customer purchases using available local wallet funds.
8. The platform reserves those funds and submits a supplier purchase using its private buyer key.
9. Accepted supplier payment captures the reservation. Immediate or delayed fulfillment determines when the order is complete.

Customer top-ups do not automatically fund the supplier wallet. Supplier wallet funds and customer wallet liabilities are separate balances.

## 2. Scope and proposed decisions

### 2.1 Confirmed requirements

- Laravel backend, React frontend, SQLite database.
- Customer application and separate admin panel.
- Supplier API catalog and purchases.
- Admin-controlled retail prices.
- MMK customer balances and checkout.
- Prepaid wallet purchases only.
- Customer monthly product subscriptions with automatic renewal using available wallet balance.
- Direct customer–admin support chat with persistent conversation history.
- Modern, professional visual design and responsive customer/admin interfaces across mobile, tablet, laptop, and large desktop screens.
- Manual top-up approval with uploaded screenshot proof.
- User management, product management, payment-method CRUD, top-up review, financial ledger, authentication, profile management, histories, and settings.
- SPA or PWA delivery.

### 2.2 Selected implementation defaults

The local implementation uses these decisions. Launch configuration remains operator-controlled:

| Area | Selected default |
| --- | --- |
| Application delivery | Same-origin React SPA with installable PWA enhancements |
| Frontend | React with TypeScript, Vite, React Router, and scoped resource/query hooks |
| Backend API | Laravel JSON API under `/api/v1` |
| Authentication | Laravel first-party session cookies, CSRF protection, and per-session identity/revocation guards |
| Registration | Name, unique email, password; optional phone number |
| Verification | Verify email before submitting a top-up or purchasing |
| Customer language | Myanmar and English UI; product descriptions may require admin translation |
| Time handling | Store UTC; display and report in Asia/Rangoon by default |
| Money | Customer transactions in whole MMK using integer storage |
| Checkout | One product/variant per order; supported quantity where applicable |
| Pricing | Explicit fixed MMK price per product/variant initially; optional markup rules |
| Refund destination | Customer wallet; external cash refunds require a separately controlled process |
| Infrastructure | One application host, local SQLite, supervised queue worker and scheduler |
| Notifications | In-app notifications plus transactional email |
| Support communication | Persistent customer–staff chat, with authenticated real-time updates and reconnect recovery |
| Supplier | One Canboso account/key initially, behind a replaceable adapter |

Choose supported Laravel, PHP, Node, and package versions during implementation and pin them in project manifests and lockfiles. This document does not assume unverified version compatibility.

### 2.3 Outside the initial release

- Multi-vendor marketplace, customer supplier keys, and customer-to-customer transfers.
- Automated payment gateway approval or screenshot-based automatic crediting.
- Customer withdrawals, credit purchases, and installment payments.
- Multi-item carts, affiliate programs, coupons, loyalty points, and promotional customer pricing.
- Full accounting, payroll, tax filing, inventory warehousing, or statutory financial statements.
- Automatic supplier replenishment and unsupported supplier webhooks.
- Native Android/iOS applications and offline financial transactions.

## 3. Roles and permissions

Permissions must be enforced by Laravel policies or equivalent server-side authorization on every request.

| Role | Capabilities |
| --- | --- |
| Guest | Browse published products, view public information, register and sign in |
| Customer | Manage own profile, wallet, top-ups, orders, deliveries, and support requests |
| Support staff | Read permitted customer/order data and handle support; no financial adjustments by default |
| Catalog manager | Sync catalog; manage descriptions, categories, visibility, and retail prices |
| Finance staff | Review top-ups, view ledger/reports, record authorized financial operations |
| Administrator | Manage operations, customers, orders, payment methods, and non-secret settings |
| Super administrator | Manage staff roles, provider credentials, sensitive settings, and controlled wallet adjustments |

Roles may be combined through explicit permissions. Restrict proof images, customer account identifiers, delivered credentials, exports, and secrets independently. Default staff lists must not expose delivered passwords. Prevent removal or suspension of the last active super administrator.

Workspace discovery follows the account's current section permissions. Customer and suspended-staff accounts have no admin entry link or workspace sections. Suspended staff are not prompted to enable staff MFA as a route to workspace access; their own customer-support interface remains available. Active staff in production must configure MFA before entering authorized sections. Direct URLs and API requests remain independently authorized. The current fixed role matrix separates support lookup/chat, catalog editing, finance operations, administrator operations and super-administrator settings/staff/wallet controls.

## 4. Customer application

### 4.1 Authentication and account security

- Register, sign in, sign out, email verification, forgotten password, and password reset.
  - Verification and password-reset emails use encrypted database-queue notifications, with three attempts and 30/120-second retry delays. Registration, staff invitation and initial-admin creation save their account and email intent atomically; password-reset requests save the reset token and email intent atomically. Mail transport failures occur in the worker and do not undo a successful registration. A queue-storage failure rolls back the associated transaction.
  - Verification links retain their original issue-time expiry across retries. Workers suppress verification for changed addresses, closed accounts, already-verified accounts and expired links; reset workers additionally check that the original token still exists and is valid, suppressing replaced, used or expired tokens. Account-action emails remain independent of optional marketing/activity preferences. Forgot-password responses remain generic. SMTP acknowledgement and a worker crash can still cause duplicate delivery of the same valid action link; exactly-once external email delivery is not promised.
- Password confirmation for password/email changes and other sensitive account actions.
- Unique normalized email; confirmation required before an email change takes effect.
- Rate limits on login, registration, reset, uploads, and purchase attempts.
- Account states: active, suspended, closed. Suspension blocks new purchases and top-ups, revokes sessions, and preserves financial records.
- Existing uncertain purchases must still reconcile after suspension; staff can resolve funds and deliveries through an audited process.
- Customers can view active sessions and revoke other sessions.
- Staff MFA is required for production; customer MFA is a later enhancement.

### 4.2 Catalog and product details

- Responsive home, catalog, category, search, and product-detail pages.
- Filters for category, brand/service, availability, and price; sortable name and retail price.
  - Catalog search, category, brand, availability, minimum/maximum MMK price and sort selections are stored in the URL and survive reload and browser Back from a product. Reset removes catalog filters while preserving unrelated query parameters. Search includes the displayed name, brand and description.
  - Price bounds are inclusive nonnegative safe whole-MMK amounts. Invalid values or a reversed range show an error and no results until corrected. For multiple durations, filters and price sorting use the displayed starting price, not an unrelated base price. Unpriced products are excluded whenever a price bound is active and otherwise sort last in either price direction.
  - Availability distinguishes positive known stock, zero/unavailable stock and unknown stock. Unknown stock displays a check-availability prompt and is not grouped with confirmed available stock. Price ties use name ordering. Recommended sorting preserves the supplied catalog order within each featured group.
- Product detail shows retail MMK price, description, duration, delivery type, requirements, availability, terms, and expected fulfillment time when known.
  - Default product text remains English. Catalog-authorized staff can save or clear optional Myanmar name, description and display-duration fields in the product editor. Blank translated fields fall back individually to the default text. Supplier synchronization preserves these local translations; unsupported language/field keys and overlong/non-text values are rejected before any product update.
  - The storefront, product detail/search and subscription product content use the signed-in customer's saved language. Guests can choose English or Myanmar from the sidebar or footer; the public `nexa-locale` browser preference survives reloads. Bootstrap accepts a validated `locale=en|my` query for guests, while an authenticated account's saved language takes precedence. Registration carries the chosen guest language into the new account. Slugs, category mappings, supplier identifiers, purchase requirements, prices and billing duration rules remain canonical. Translation is plain text. Display-duration translation does not change entitlement or billing calculations.
  - Categories have an optional Myanmar display name, edited by catalog-authorized staff. Blank labels fall back to the canonical name. Filters and product mappings continue to use canonical category identifiers, even while tabs, badges and breadcrumbs display Myanmar labels. Translation changes do not rename categories, alter stock or archive records.
  - Checkout stores the displayed product name in its encrypted quote snapshot and uses that name for the resulting order. Later language or catalog translation changes do not rename purchased history or invalidate an otherwise unchanged procurement contract. Unquoted subscription orders capture the current product display name when created. Real merchant translations and full interface localization still require content review.
  - Interface translations use named plain-text placeholders for amounts, dates, counts and reasons. Substitution is one pass; inserted content is not interpreted as HTML or another template. Unknown keys fall back to their original text, including keys matching JavaScript prototype properties. Recovery codes, credentials, references and operator-entered content retain their original values.
  - The Myanmar dictionary is a separate public asset. Bootstrap waits for it before committing a Myanmar interface; a failed guest switch keeps the active interface and in-memory form draft, displays an actionable error and allows retry. Public dictionary assets may be precached by the PWA. This does not permit caching private account or commerce responses.
  - Implemented Myanmar customer coverage includes profile, email preferences, active sessions, authenticator setup/recovery/removal, closure requests and monthly subscription consent/history/reactivation controls. Native-language review, remaining staff interfaces, backend errors and notification content remain acceptance work.
  - Shared navigation and accessible names, theme controls, notification counts and empty states, loading and app-update/offline notices use the selected interface language. Stored notification titles/bodies and merchant text retain their original content. The standalone offline fallback provides an English/Myanmar selector, defaults to the public guest preference and works without an API or dictionary request. Its selector changes only that public preference; authenticated account language remains authoritative when the application reconnects.
- Explicit labels distinguish immediate account delivery, email invitation, and manual account upgrade.
- Display only admin-published products with valid configured pricing and supported purchase requirements. The public bootstrap omits zero-priced products, unsupported types and duration-based products without any positively priced currently supported duration; filtering preserves a sequential JSON list. Staff retain the listing for correction, and valid sold-out listings remain visible with their unavailable state.
- Do not expose supplier cost, provider wallet balance, raw responses, or API credentials.
- Do not promise stock when supplier stock is unknown. Display “availability checked at checkout” where appropriate.
- Unsupported product types or newly introduced required fields stay unpurchasable until the integration supports them.

### 4.3 Wallet dashboard and history

- Show total wallet funds, reserved funds, and available-to-spend funds in MMK.
- Show immutable transaction history with date, reference, type, amount, status, and resulting balances.
- Types include approved top-up, purchase reservation, reservation release, purchase capture, refund, and authorized adjustment.
- Filters by date, transaction type, and reference; paginate histories.
  - Customer wallet and order history preserve filters and page in the URL, including reload and list/detail navigation. Filter changes reset to page one, stale responses are ignored, and a now-out-of-range page resolves to the last valid page. Loading/error/retry states remain distinct from an empty result. Pagination pauses while a request is pending.
  - History dates are strict `YYYY-MM-DD` values interpreted as inclusive Myanmar calendar days; reversed ranges, unsupported statuses/types and invalid page values are rejected. Orders can be searched by purchased product name or reference. API pagination links preserve filters. The history endpoint's journal responses expose only safe transaction fields and the posted total/reserved balances; the UI also shows the resulting available balance. Histories are owner-scoped independently of staff permissions.
- Clearly separate pending top-ups from spendable balance.
- A wallet balance never becomes negative through customer activity.

### 4.4 Manual top-up

1. Customer selects an active payment method.
2. Show the destination name/number, bank or wallet name, optional QR image, instructions, limits, and unique top-up reference.
3. Customer enters amount, transfer date/time, payer name/account as applicable, payment reference if available, and screenshot proof.
4. Customer confirms the submitted information and creates a pending request.
5. Customer sees the reference, submitted amount, review status, and instructions to wait for approval.
6. Approval or rejection produces an in-app notification and email where enabled.

Validation and behavior:

- Positive whole-MMK amount within configured minimum and maximum.
- Proof required: JPEG, PNG, or WebP; proposed maximum 5 MB, with content-based type checks and decoded image dimension limits.
- The shared image service enforces a 5 MiB encoded input limit, 16 million total pixels and 12,000 pixels per dimension for proofs, chat images, uploaded product artwork and payment QR images. Invalid headers/decoding produce validation errors. It decodes and re-encodes to a UUID-named WebP, discarding the original filename, metadata and appended content. A failed/throwing private-storage write cannot create an upload-backed record; partial paths are cleaned up. If a later chat attachment fails, earlier files from that message attempt are removed and no message/event is created. Existing artwork/QR mappings survive failed replacements.
- Private storage with authenticated access; random server filenames; remove unnecessary metadata; never accept executable content or SVG as payment proof.
- Payment reference required when the selected method makes it available; store normalized reference for duplicate checks.
- Flag repeated reference, payer/amount/time combinations, and matching image hashes for review. A flag is evidence for investigation, not proof of fraud.
- Configurable pending-request limit, proposed default three per customer, and submission throttling.
- Customer cannot edit a submitted financial request. A rejected request may be cloned into a new submission with a new reference and fresh review.
- A pending request may be canceled if an atomic state check confirms it has not been reviewed.
- Snapshot payment instructions at submission so later method edits do not alter historical evidence.

### 4.5 Purchase and delivery

1. Customer selects a product/variant and supported quantity.
2. Product requirements determine whether email, duration, or account identifiers are requested.
3. Server returns a short-lived checkout quote showing total MMK, quantity, requirements, current availability, and wallet sufficiency.
4. Customer explicitly confirms the quoted purchase.
5. Server validates the quote and available balance, creates the order/reservation and durable dispatch job atomically, and returns an order reference.
6. Order page polls the local backend for progress; closing the page does not cancel processing.
7. Show delivered account details, invitation status, or supplier-processing status as appropriate.

Rules:

- Reconfirm when price or required input changes before order acceptance.
- Customer never submits an authoritative price, supplier cost, provider product ID mapping, or wallet balance.
- Proposed quote lifetime: two minutes. A quote is a retail-price commitment during its validity, subject to stock and configured provider cost safety checks.
- One quote may create at most one order. Repeated submission returns the same order.
- Disable repeat clicks in the UI, with server-side idempotency providing actual duplicate protection.
- Order history and detail include retail amount, product snapshot, quantity, dates, status, reference, and safe fulfillment information.
  - Revealed delivery details are kept only in memory for the currently selected order. Changing/closing the order clears them, delayed metadata/reveal responses cannot populate a different order, and errors show a retry state rather than retaining another order's details. The order-history interface loads on demand; financial records and credentials are not persisted in browser storage by this feature.
- Delivered secrets are available only to the owner and specifically authorized staff, masked initially, with explicit reveal/copy controls.
- Supported monthly subscriptions can auto-renew under section 4.7. Show expiry only if supplied or reliably derivable from documented duration/activation data.

### 4.6 Profile, help, and notifications

- Edit display name, phone, language, and notification preferences; sensitive changes require reauthentication.
- Read FAQ, top-up instructions, purchase/refund policy, privacy policy, terms, and support contact information.
- Open customer–admin chat for general support or linked to an order, top-up, or subscription; view message history and conversation status.
- Notifications cover top-up review, purchase failure, accepted order, fulfillment, refund, and support reply.
- Notification history is owner-scoped, sorted by descending identifier and paginated at 25 per page, with All/Unread/Read filters stored in the URL. Older notifications remain reachable beyond the 50-row account preview. Loading, failure/retry, empty results and out-of-range page correction are explicit states; delayed requests cannot overwrite a newer filter selection.
- The bell's unread count includes all owned unread notifications, including those outside the account preview. Individual read and mark-all-read actions preserve original read timestamps on retries. Opening a notification follows its stored destination and also requests an individual read; a failed read update reports an error without blocking navigation. Internal event/email-delivery fields are excluded from customer notification responses. These read actions do not change chat conversation read cursors.
- Emails and notification previews contain references and status; delivered passwords and full payment proof are excluded.

### 4.7 Monthly subscriptions and balance-based renewal

Requirement interpretation: customers can activate a monthly subscription to an eligible digital product and authorize future monthly purchases from their prepaid MMK wallet. This is a product subscription, rather than a separate paid membership for using the shop.

#### Activation and customer controls

- Show eligible products with monthly MMK price, service duration, delivery/renewal method, and auto-renewal terms.
- Require explicit consent to recurring wallet deductions; store the accepted terms version, price authorization, customer, and timestamp.
- Initial activation requires sufficient available wallet balance and a successful supplier purchase/fulfillment. A balance alone does not activate the upstream service.
- Customers choose auto-renewal on/off, view current entitlement status, current-period start/end, next billing date, authorized renewal amount, and subscription purchase history.
- “Cancel renewal” stops future automatic billing without removing an already-paid service period. Show the service end date and allow re-enabling renewal while the subscription remains eligible.
- Display low-balance warnings and a direct top-up link. Pending top-ups do not count toward available funds.
- Each renewal creates a normal linked order and wallet transaction, visible in both purchase history and subscription history.
- Turning auto-renewal off does not retract a purchase already dispatched to the supplier. Resolve in-flight purchases through the usual purchase/refund rules.
  - The cancellation cutoff is the atomic local dispatch marker, committed immediately before the supplier transport call. Turning renewal off, or an administrator pause, cancels an automatic renewal whose order still has zero sent attempts and reserved payment: release its reservation once, mark the cycle canceled, retain the original records and paid-period dates, and clear its next due date. A fresh explicitly authorized reactivation is required after this due-cycle cancellation. A purchase already marked for dispatch may still complete even if no network bytes are yet known to have left the process.
  - The worker rechecks payment state, current cancellation/pause and account status in the dispatch-marker transaction. Known pre-dispatch stops do not become uncertain supplier outcomes or create replacement/retry purchases. Review/deferred-worker updates cannot resurrect released orders. Explicit initial activation/reactivation orders are separate customer purchases; switching future renewal off does not cancel them. An already-sent or uncertain purchase retains its reservation/identity for normal reconciliation, and cancellation remains in force after fulfillment.

#### Monthly billing and entitlement rules

- Proposed default: charge at the start of each monthly period with no credit or unpaid grace entitlement.
- Use a calendar-month billing anchor in Asia/Rangoon, clamping dates such as the 31st to the last day of shorter months while retaining the original anchor. Persist exact UTC due times.
- Supplier-defined entitlement duration/expiry remains authoritative. If a provider sells 30-day periods rather than calendar months, configure that explicitly and label the plan accordingly; do not promise calendar-month access for a 30-day product.
- Provider-confirmed activation/start date determines the paid service period. A queued or paid-but-unfulfilled order is not an active entitlement.
- Billing can begin ahead of expiry only for a provider-confirmed extension flow that preserves the existing remaining term; otherwise wait until the supported renewal point.
- At each due time, a scheduled worker checks account eligibility, recurring consent, supported product/renewal mapping, retail authorization, availability, and provider readiness.
- Atomically reserve the full renewal amount from available wallet funds and create one renewal order for that subscription cycle.
- Renew only within the customer-authorized amount. Proposed default: an increased recurring price requires explicit reconfirmation before charging; notify the customer and place billing in `price_confirmation_required` until accepted.
- A lower current price may be charged automatically under the accepted terms. Store the actual cycle price snapshot.
- If funds are insufficient, make no provider purchase and no partial debit. Set billing state `awaiting_funds`; allow the paid entitlement to continue until its actual expiry, then show expired access.
- An approved top-up can trigger one immediate eligibility recheck. Proposed retry window: seven days after the due date; also check periodically through the scheduler. After that, require customer reactivation and a fresh price confirmation.
- A late successful activation begins a new supported service period; do not charge skipped months or backdate service that was not supplied.
- Provider outages, insufficient provider wallet funds, or uncertain requests use the existing reservation/reconciliation rules. They must not be presented as insufficient customer funds.
- No automatic customer debit merely because a supplier status check fails. An ambiguous renewal remains pending review with its existing reservation.
- Local suspension/cancellation does not revoke supplier access unless a documented provider operation supports that behavior. Preserve already-paid expiry and explain any manual access changes accurately.

#### Subscription states

Track customer billing permission, cycle processing, and paid entitlement separately:

| Dimension | States |
| --- | --- |
| Auto-renewal permission | enabled, disabled |
| Billing | ready, renewal_pending, awaiting_funds, price_confirmation_required, paused, ended |
| Paid entitlement | pending_activation, active, expired, exception |

An active entitlement can coexist with disabled renewal or an awaiting-funds state before expiry. Re-enabling billing must not duplicate a cycle already processing. If a customer has multiple subscriptions due together, use deterministic ordering by due time then subscription ID and reserve separately; never overdraw or silently split a cycle payment.

#### Provider capability constraint

The inspected API documents purchases, but no explicit subscription-renewal/extension endpoint. Repeating a purchase may issue a different account rather than extend the existing service. Therefore:

- Admin must configure and verify the renewal method for each eligible product: same-service extension, repeat invitation/upgrade, or explicitly disclosed replacement delivery.
- Enable recurring sales only after confirming the product's renewal behavior, account/email reuse, actual service duration, and delayed-fulfillment handling with the supplier.
- Customer consent must explain replacement delivery if it is the supported method. Never advertise seamless extension when the API cannot guarantee it.
- Keep unsupported products available for one-time purchases only.

#### Notifications

- Proposed reminders: three days and one day before renewal, with the amount and current available balance.
- Notify for insufficient funds, price reconfirmation, pending supplier fulfillment, successful activation/renewal, failed renewal, service expiry, and renewal cancellation.
- Deduplicate reminders by subscription/cycle/event. Notifications never imply that an unfulfilled service is active.

### 4.8 Customer–admin chat

Provide direct text and image communication inside the customer app and admin panel. Chat is the primary support experience; conversations provide the assignment/status tracking previously described as support tickets, using one shared message history.

#### Customer experience

- Persistent “Chat with support” entry in navigation and a compact chat launcher on authenticated customer pages.
- Full-page conversation view on small screens, conversation list, unread counts, timestamps, and paginated older messages.
- Start a general conversation or open chat from an owned order, top-up, or subscription; reuse an existing open conversation for the same context where appropriate.
- Send text and private image attachments; show queued-in-current-view, sending, sent, failed, and retry states accurately.
- “Sent” means the server persisted the message. “Read” means an authorized participant explicitly advanced their read cursor while viewing it; socket receipt alone is not evidence of reading.
- Show support operating hours and an honest offline/response-time notice. Customers can leave messages while staff are offline; do not promise immediate replies or continuous staff presence.
- Reopen a resolved conversation by sending another message, unless it has been explicitly archived/read-only under policy.
- Chat history remains available across sessions/devices. Customers can access only their own conversations and attachments.
- Notifications and unread badges update when staff reply. Opening the relevant visible conversation marks messages read without clearing other conversations' unread state.

#### Admin inbox

- Shared inbox filtered by unassigned, assigned to me, unread, open, waiting for customer, resolved, and customer/context reference.
- View customer identity and authorized linked order/top-up/subscription context alongside the conversation.
- Assign/reassign to a staff member, respond as identified support staff, add private notes, resolve, and reopen with audit history.
- Clearly distinguish staff-private notes from customer-visible replies. Private notes and their metadata must never appear in customer APIs, events, exports, or attachment access. Customer read-cursor responses include a participant only when at least one public message in that same conversation has been acknowledged; zero/public-empty projections are omitted, so internal-only reads cannot introduce a staff identity. A later public message is not considered acknowledged by an earlier private cursor. Staff retain their full internal cursors for inbox/read tracking. Sent/Read ticks describe customer-visible messages; private notes retain their internal label, author and timestamp without customer-delivery ticks.
- Show other staff activity where available to reduce conflicting replies; assignment does not grant financial permissions.
- Quick replies may provide common instructions. Chat cannot directly approve a top-up, refund, or adjust balances; link staff to the existing controlled workflows.
- Keep resolved history searchable according to retention policy; no unaudited deletion or silent editing of sent messages. Authorized redaction uses a visible placeholder and audit record.

#### Delivery and reliability

- Proposed transport: authenticated private WebSocket channels using Laravel broadcasting and a compatible service such as Reverb; confirm installed-version compatibility during implementation.
- Persist messages in SQLite before publishing events. Publish after commit through a durable outbox; broadcasting failure must not lose the saved message.
  - Chat invalidations explicitly enqueue on the database connection, independent of the global queue setting. The queue row is inserted within the same SQLite transaction (not an after-commit callback); another database worker can publish it only after that transaction commits. Keep the database queue on the same application database. Rollback removes both rows, and queue insertion failure rejects the submission and cleans staged images for an unchanged-key retry.
  - Broadcast delivery has five attempts with 5/30/120/300-second delays between failures. Worker failure leaves the saved message available through ownership-checked polling, including after the job reaches failed_jobs. Retries publish the same advisory metadata; clients continue fetching persisted records by ID/cursor. No message body, attachment path or new queue configuration property enters the broadcast payload. Actual WebSocket frames expose only conversation_id and message_id; the broadcaster consumes its internal socket-exclusion field before sending. Staff-private note invalidations remain on the private support channel only.

- Authorize conversation subscriptions server-side by ownership or staff permission. Public channel names or guessed identifiers must never grant access.
- A unique client message UUID scoped to sender/conversation deduplicates repeated submissions and reconnect retries. Reusing it with different content returns a conflict.
- Use server-assigned ordering/cursors and timestamps, deduplicate repeated events, and fetch missed messages after reconnect. Real-time delivery is at least once, with one rendered message per persisted ID. Selected native broadcast-worker checks terminate an owned PHP worker before publication, after publication but before acknowledgement, and after acknowledgement. Expired-reservation recovery reuses the original serialized job UUID: an after-publication crash can emit a duplicate advisory event while the persisted message and rendered history remain singular. The fixture advances only its isolated reservation expiry to avoid a real retry-window wait; production restart/timeout behavior still requires host verification.
- Fall back to bounded cursor-based polling while real-time transport is unavailable; pause or slow polling in hidden tabs. Chat does not consume supplier API quota.
- Optional typing indicators are ephemeral, throttled, and must not be stored as messages. Staff presence is approximate; read receipts use persisted per-participant read cursors. The client retains the highest observed cursor for each participant in the currently selected conversation, so delayed older responses cannot turn Read back into Sent. This in-memory projection clears on conversation changes and component/account teardown; it never carries a read receipt into another conversation or changes the persisted server cursor.
  - Implemented activity contract: an authenticated, CSRF-protected heartbeat uses an in-memory per-tab UUID and increasing sequence, with a separate 60-request/minute user limit. The client polls every four seconds while visible, throttles typing updates to two seconds, and clears its hint on send, mode changes, hidden/offline state and conversation changes where delivery is possible. Abandoned viewing and typing hints expire after 20 and six seconds respectively; recent keystrokes may refresh typing for up to 4.5 seconds after input. No draft contents are submitted. Cache entries retain ordering tombstones for 30 seconds, expire physically according to cache cleanup, and are bounded to 100 tab entries per conversation.
  - Authorized staff see other staff names with viewing/replying/private-note states and a customer typing hint. Customer responses contain only the public support-typing flag, empty staff metadata and no private-note state. Current staff status, permissions and production MFA are rechecked when reading hints. Own tabs are excluded, archived conversations suppress activity, and cache unavailability hides hints without altering message delivery. This is approximate activity, not online/offline presence or a delivery guarantee; it never advances conversation activity, read cursors, notification schedules or financial workflows.
- Proposed limits: 4,000 characters per text message, three image attachments per message, 5 MB per image, and configurable per-customer sending/upload throttles. Accept JPEG, PNG, and WebP using the same private-file validation controls as proof uploads.
  - Current route limits use independent per-account counters: 10 conversation creations, 30 message submissions across all conversations and 60 activity requests per minute. Invalid submissions count. Exceeding the message limit rejects an image submission before private storage or message insertion, returns a retry delay and does not consume the top-up or account-security allowance. Reconnection/cooldown never automatically submits a retained draft.
- Send message text as plain text, escape it when rendering, and validate links. Do not accept executable attachments or embedded HTML.
- Attachment download requires current conversation access, including the visibility of its parent message. Private-note attachments remain staff-only.
- Unread counts derive from visible persisted messages and participant read cursors; reconnecting or logging in on another device must reconcile them.
- Send deduplicated email alerts for unread support replies after a configurable delay, proposed five minutes; include a link and reference, excluding sensitive message text or images. Browser push is optional future scope requiring separate consent.
- Chat contents, attachment URLs, and API responses must not enter PWA caches or persistent browser storage. Offline customers see an unavailable-send state; no automatic offline submission queue.
- Show a reminder not to share passwords, payment PINs, OTPs, or API keys. Chat is not a replacement for the structured private product-input/delivery workflow.

#### Conversation lifecycle and permissions

Conversation status: `open`, `waiting_for_customer`, `resolved`, or `archived`. Assignment, unread state, and approximate staff presence are independent attributes. New customer messages move resolved/waiting conversations to open; staff may mark waiting after a reply. Archived threads are read-only unless an authorized staff member reopens them.

Support staff need explicit view/reply/assign/note permissions. Other admin roles do not automatically receive chat access. Account suspension does not automatically remove support access; allow authenticated access limited to own support/history where feasible, with rate controls and a separate audited chat restriction for abuse.

## 5. Admin panel

### 5.1 Dashboard

- Customers, pending top-up count/value, processing and review-required orders, completed sales, refunds, and estimated gross margin.
- Approved receipts and sales are separate metrics.
- Customer wallet liabilities, reserved amounts, provider balance in native currency, last balance check, and last successful catalog sync.
- Alerts for low provider funds, stale catalog, failed jobs, provider authentication/rate-limit failures, reconciliation issues, and aging reviews.
- Date range and display timezone are visible; metric definitions link to ledger/report definitions.
  - Overview supports date-only from/to controls with a default of the current Myanmar business month through today. Canonical dates, Asia/Rangoon, MMK, generation time and a journal-ID cutoff accompany the response. The same 366-day limit and whole-business-day boundaries as financial reports apply. Unrelated record search/status/customer filters do not silently narrow dashboard totals.
  - Selected-period completed sales, net recognized sales, posted top-up receipts, wallet refunds, sales returns, recorded cost, gross profit and valuation warnings reuse FinancialReports. Gross margin is gross profit / positive net recognized sales * 100, calculated with decimal arithmetic and displayed to two places; zero/negative net sales produce no invented percentage. Negative profit/margin remains visible. These figures use posted ledger activity, not supplier-wallet funding or order creation dates.
  - Customer counts, wallet liabilities/reservations, pending top-up count/value, processing/review backlogs and the six latest orders remain current and independent of the selected period. Financial totals, current aggregates and recent rows share one short database transaction. Operational observations retain their own check timestamps and run outside that financial snapshot.
  - Definition and ledger links carry the server-resolved date range. The report definition anchor receives keyboard focus and explains receipts versus revenue, returns versus wallet refunds, posted/estimated costs, gross profit/margin and current balances. Unknown/estimated cost warnings prevent an estimated margin from appearing as confirmed profit.
  - New ranges clear prior results through query ownership; invalid or failed requests preserve editable date controls without old metric/report links. English/Myanmar controls and the known maximum-range validation message are translated. The compact toolbar reuses native dates, a horizontally bounded field viewport and reachable Apply/Reset actions across desktop/tablet/mobile sizes.


### 5.2 User and staff management

- Search/filter customers by name, email, phone, status, and registration date.
  - Customer-record search includes phone substrings and displays the stored phone to authorized user-management staff. Support projections still omit wallet balances and authentication secrets.
- View profile, wallet history, top-ups, orders, support records, sessions, and audit events according to permission.
  - User rows offer Inspect account to existing user-management readers. Profile information is explicitly projected; financial roles with user access receive read-only total/reserved/available balances. Support receives profile, orders, subscriptions and support-record sections, without wallet/top-up/session/audit sections or MFA metadata. Server checks each requested section independently rather than relying on hidden controls.
  - Histories paginate at 15 rows, scoped to the selected user, and link permitted records to their existing operations workspaces. Wallet history includes that user's wallet journals. Top-up rows show only the saved method name, without proof paths, QR paths or destination snapshots. Order/subscription rows omit delivery credentials, procurement inputs and provider keys. Support records link directly to the matching conversation without including message bodies in the inspection.
  - User-managing administrators may inspect time-bounded database-session metadata (device/browser, last activity, current-session flag), with session IDs, IP addresses, payloads, cookies and authorization nonces excluded. This is a view of recorded sessions, not a live-presence guarantee. Existing audit permission protects audit metadata; scope includes actions by the user and correctly typed user/linked-record targets, avoiding collisions between numeric user/product IDs. Audit payload details are omitted from this view.
  - Inspection data and generation metadata share a short database snapshot. Tabs remain available to recover from load errors, current query ownership clears stale results, and closing/navigation unmounts private state. Both inspection endpoints authorize the staff role before looking up the target, so denied roles cannot distinguish existing from absent records through status codes.
- Suspend/reactivate accounts with reason and audit record.
- Send standard verification/reset links; staff cannot view stored passwords.
  - Manage account includes standard verification/password-reset link requests to the account's currently saved email only. Active, verified super-admin/admin actors use the existing production-MFA gate. Ordinary admins may target customers; staff-account requests require a super administrator. New requests require an active, retained target, a reason and a UUID request key. Destination/content/password/privilege overrides are refused. Verification requests for an already verified address acknowledge that state without a message or verification change.
  - Queue intent, password-reset token changes and actor/reason/outcome audit commit together. Existing encrypted authentication notifications retain their send-time email/token/expiry checks; queued submission does not prove inbox delivery. Matching actor/target/kind/reason/request-key retries return the original recorded outcome without another token, message or success audit. Conflicts are rejected, and uncertain/malformed browser outcomes retain the original in-memory request for an unchanged retry.
  - Limit each actor to five attempts per minute and each target to two queued links per ten minutes across staff actors and link kinds. Already-verified no-ops do not consume target delivery slots. The existing password-broker cooldown also applies. Queue/audit failures roll back tokens and intents and return a safe retry response. The panel disables verified-address verification, captures a separate link reason and explains queue-versus-delivery status. After closing or reloading, staff review the user's audit before creating another request.
- Create and manage staff roles and permissions; MFA and session revocation for staff.
- Wallet changes use a dedicated adjustment workflow, never an editable balance field.
- Refund and wallet-adjustment editors capture one request key and its exact amount/direction/reason. Uncertain outcomes lock these values and offer an unchanged retry; clear validation/permission rejections permit editing. A malformed successful HTTP response is not accepted as posting confirmation. Pending requests can be resumed after closing the dialog or navigating between admin sections in the same mounted workspace. They remain in memory only; after leaving/reloading the workspace or changing account, review the immutable ledger before creating a new correction. No private correction payload is persisted in browser storage.
- Adjustment retries reject a reused key with a different recipient, direction, amount or reason. Matching retries acknowledge the original posting even if the retained account has since closed; new adjustments to closed accounts remain prohibited. Refund and adjustment journals and their original audit entry commit atomically; matching retries do not duplicate credits, refund notices or audit entries. Confirmed posting is distinguished from a subsequent failure to refresh the list.
- Adjustment requires amount, direction, reason, evidence/reference, and authorized actor; debits cannot consume reserved funds or create a negative available balance.
- Account closure anonymizes eligible profile data according to retention policy while retaining required financial relationships.
- Customer closure requests require current-password and enrolled-factor verification, stop future renewals, and can be canceled before review. Closing access never forfeits or deducts wallet funds. Unsettled balances, top-ups, provider outcomes, paid subscription periods, and open support block closure.
- Profile anonymization is disabled until an authorized operator records an approved retention period/reference. Investigation holds, a recorded closure date, eligibility checks, policy revision and super-admin reauthentication protect the permanent action. It removes profile identifiers and authentication factors while retaining financial relationships; proof, delivery, support, log and backup retention remain separate policies.

### 5.3 Products and retail pricing

The local sync implementation now validates the transport status, original JSON list type, whole supported batch and known purchase requirements before a transaction updates products, success metadata and audit. It retains local merchandising and encrypted versioned normalized supplier diagnostics, imports drafts, records safe attempt failures and requires explicit confirmation of a freshly rechecked empty catalog. Unmarked truncation remains dependent on provider completeness guarantees; the documented endpoint has no mandatory completeness token. See deployment-and-recovery.md for supported limits and operator steps.

- Manual and scheduled catalog synchronization, with last attempt, result, and error summary.
- Unique provider product mapping; store normalized product data and a protected diagnostic snapshot.
- Manage local title, slug, category, brand, description, image, sort order, featured flag, and publication status.
  - The product editor exposes a public URL slug of up to 150 lowercase ASCII letters/digits separated by single hyphens. Slugs must be unique; saving the current slug is allowed. Changing a slug changes its public product URL, with an explicit warning that previously shared URLs stop resolving. It does not replace the provider mapping, invalidate a quote solely for merchandising changes or rewrite purchased history.
  - Display order is a whole number from 0 to 10,000, defaulting to zero for existing/imported products. The public catalog orders by this value and then product ID; recommended customer sorting keeps featured products first and preserves that order within each group. Explicit name/price sorting remains independent. Both local fields survive supplier synchronization and are included in the product-update audit. Older API callers may omit them without clearing saved values.
- Keep local content and price overrides across syncs.
- Show native provider price/currency, configured conversion rate, estimated MMK cost, retail price, markup, and estimated margin to authorized staff.
  - The staff catalog projection supplies the current validated conversion rate, rounded-up MMK unit estimate, displayed retail total, profit, markup on cost and gross margin. Percentage displays round to two decimals; policy status uses the exact threshold comparison. Zero-cost markup is undefined, while gross margin remains valid. Missing/invalid FX, invalid costs and unsupported duration-cost estimates display unavailable rather than zero or a passing policy. This projection is attached only to authorized admin catalog records, never to the public Product serialization or nested customer subscription products.
- Configure individual product/variant fixed MMK prices and optional fixed/percentage markup rules.
- Require explicit sale prices for duration variants when the provider does not document how duration changes cost; do not infer monthly multiplication.
- Bulk price editing includes preview, affected-product count, validation, and audit history.
- Newly imported products default to draft. Missing products become unavailable after a confirmed complete sync; never hard-delete historical mappings.
- Treat partial/malformed syncs as failed; they must not unpublish the entire catalog.
- Cost or currency changes can trigger review or automatic sales pause under a configured margin safety policy.
- Admin may hide an unavailable product but cannot override provider stock into guaranteed availability.

### 5.4 Payment method CRUD

- Create, view, update, archive, activate/deactivate, and reorder payment methods.
- Fields: label, type, provider/bank name, account holder, destination account/phone, QR image, instructions, minimum/maximum MMK, reference requirement, status, and display order.
  - Type is an operator-configured mobile_wallet, bank_transfer or other classification. Provider/bank name is optional plain text up to 100 characters. Older callers may omit both fields; updates preserve saved values and new methods default to other/null. The additive migration gives existing methods neutral defaults without guessing their classification. Fresh sandbox seed methods explicitly identify their demo wallet providers.
  - Type/provider labels appear on admin cards and the customer's selected destination. Submitted top-ups capture them with the original holder/account/instructions in their immutable method snapshot; customer history and staff review use that snapshot after later method edits or archival. Review shows the saved holder and destination account, rather than directing staff to the current method's possibly changed account.
- Candidate methods include KBZPay, WavePay, bank transfer, or other operator-configured methods; no payment integration is implied.
- Archive methods referenced by historical requests. Hard deletion allowed only for unused records.
- Editing a method does not change pending-request snapshots. Disabling it prevents new submissions while existing requests remain reviewable.
  - Create/update/archive and their audit commit in one transaction. An audit-storage failure rolls back the method change. Save audits identify creation and validated field names without copying destinations into audit payloads. Repeating an already completed archive is acknowledged without another audit; missing IDs fail without phantom audit events. Historical mappings and snapshots are retained.

### 5.5 Top-up review

- Queue with pending age, customer, method, amount, reference, duplicate indicators, and proof preview.
- Reviewer checks actual receipt in the bank/payment wallet independently of the screenshot.
- Approve only for the submitted amount. If actual receipt differs, reject with explanation and request corrected submission; no silent amount changes.
- Approval atomically changes pending to approved, posts one ledger credit, records reviewer/time, and queues notification.
- Reject requires a customer-visible reason; internal reviewer notes remain private.
  - The review editor labels reason as Message to customer / rejection reason, with a hint that it appears in customer history/notifications. A separate optional private_review_note accepts up to 2,000 plain-text characters, is encrypted at rest and hidden from default Topup serialization. Only authorized payment-review list/decision responses explicitly reveal it. Owner account/history/notifications/email, support context and user-inspection summaries omit the field and content, including for staff viewing their own customer-facing history.
  - A private note cannot replace the required rejection message. It commits with the first final decision, credit/notification and audit; the audit records only a presence flag. Matching decision retries retain the original public/private messages, reviewer and timestamp without another credit, audit or renewal/email intent. Reviewed notes are read-only. Existing reason values retain their original public contract; the migration does not guess which historical messages were intended as private.
  - The editor disables both decision buttons and message fields while submitting, checks the returned request ID/status before treating the outcome as confirmed, and uses editor ownership so a late completion cannot close a different open dialog. Final review displays the two messages separately as literal text.
- Concurrent or repeated approval cannot create multiple credits.
- Approved records are immutable. Corrections require an authorized linked reversal or adjustment, and must respect funds already spent or reserved.
- Record unresolved recovery cases instead of forcing a negative wallet when an erroneous top-up has already been spent.

### 5.6 Orders and fulfillment operations

- Filter by customer, product, supplier code, local status, payment state, date, and fulfillment age.
  - Separate controls combine exact customer email, purchased-name substring, supplier-code substring, payment state and a minimum pending age in whole hours (0–87,600). Pending age measures elapsed time since local order creation and includes only queued, processing or review-required orders; it does not treat completed/failed/refunded history as a pending backlog. Zero includes every currently pending order. The threshold is inclusive.
- View retail snapshot, native supplier charge, MMK conversion snapshot, provider status, request attempts, and safe error details.
- Reconcile known provider order codes using order history.
- Retry only through the original persisted supplier idempotency key and exact request payload.
- Never implement a general “buy again” action as a retry of an uncertain order.
- Manual completion or delivery entry requires provider evidence, explicit permission, reason, and audit record.
- Refund only through the controlled refund workflow. A local refund does not automatically reverse a provider purchase.
- Accepted paid orders awaiting supplier work remain processing; do not mark completed solely because HTTP 200 was received.
- Unknown responses, missing delivery, inconsistent amounts, and conflicting supplier statuses enter a review queue.

### 5.7 Mini financial ledger and reports

- Immutable journal, wallet subledger, revenue/cost/refund reports, top-up receipt report, adjustment report, and provider-funding register.
- Filters for business date, customer, reference, event, payment method, and actor.
  - Ledger controls include exact customer and actor emails and receipt payment method. Customer filtering includes both direct wallet journals and accounting journals linked through that customer's order references. Receipt-method filtering selects original top-up credits; it does not attribute purchases or unrelated journals to a funding method. Archived methods remain selectable through a staff-only label/ID/archive-state lookup that omits destinations, QR paths and private payment details. Ledger CSV export applies the same filters.
- Authorized CSV export with applied filters, generated timestamp, and formula-injection protection.
- Financial CSV format version 1 uses UTF-8 with a byte-order mark and six metadata records: export identity/version, UTC generation time, Myanmar business timezone, MMK currency, applied filters as JSON and the upper journal-ID boundary. A blank record follows, then the table header and data. Metadata is present for empty results. Pagination controls do not limit export rows. Spreadsheet formula protection preserves Myanmar text and quoted multiline descriptions.
- Ledger streaming freezes its upper journal-ID boundary before reading chunks. Journals posted during the stream are excluded, preventing descending-page shifts, duplicates and omissions. A financial report's totals, daily rows, cost warnings and current balances are calculated in one short database transaction; the transaction is released before downloading the captured daily rows. Export audit entries retain the generation time, filters and cutoff. These are local accounting snapshots, not evidence of external supplier charging or confirmed cost valuations.
- Financial results are associated with their applied query. A changed range or retry hides previous results until the current request succeeds; late successes and failures cannot replace the current range or emit an obsolete retry error. Report CSV links use the server-resolved displayed dates, including when the range initially defaults to the current month. Ledger exports use the applied ledger filters through one toolbar action. Loading/error states do not expose an export for a different query.
- Distinguish confirmed supplier cost from estimate and realized gross margin from potential margin.
- Reconciliation views identify wallet cache mismatches, captured orders without cost evidence, provider charges without matched local orders, and top-ups without corresponding receipt evidence.
- Subscription reports distinguish scheduled renewals, successful renewal orders, awaiting-funds customers, active paid entitlements, and canceled future billing. Future scheduled amounts are not revenue.

### 5.8 Subscription management

- Manage monthly subscription eligibility, renewal mapping, duration, MMK price, customer authorization requirements, reminders, and retry window per product/plan.
- Search subscriptions by customer, product, entitlement state, billing state, and next due date; inspect linked orders, consent, cycle attempts, and audit history.
  - Each staff subscription row offers Inspect subscription. The read-only view shows current recorded authorization amount/version/terms/timestamp, auto-renewal state, authorized duration/renewal method, anchor day, paid-period dates, next due date, pause information and the latest billing message. It does not expose procurement inputs, raw supplier responses, delivery credentials, private request keys or provider mapping IDs.
  - Billing cycles and permitted audit events paginate independently at 15 rows per page inside one short database snapshot. Cycles include status, due date, linked local order, retail total, payment state and sent-attempt count; opening the order leads to the existing role-controlled fulfillment/attempt workspace. Null-order cycles remain visible. Reactivation cycle labels omit their private client key.
  - Super-admin/admin/finance/support may inspect cycles under the usual active-account and production-MFA gates. Only roles already permitted to read audit receive subscription audit rows or their counts; other roles receive no audit payload. Audit rows are scoped to the subscription reference and known subscription actions, with an explicit recorded-detail allowlist. The view shows values actually stored in each event and does not reconstruct absent historical terms or plans. Closing/unmounting clears the view, and query ownership rejects late results.
  - Customer email, product-name substring, billing state and entitlement state combine independently. Separate Due from/to dates filter next_due_at using inclusive Myanmar business-day boundaries; null next-due dates do not match a bounded due range. Existing From/To still mean record creation dates, and the panel explains the distinction. The older combined status filter remains supported, using the actual price_confirmation_required billing state.
- Pause future billing with a reason, reconcile stuck renewals, and assist cancellation/reactivation. Staff cannot fabricate recurring customer consent or bypass price authorization.
- Manual entitlement dates/status require verifiable supplier evidence and an audit record; changing local dates does not change provider service.
- Reuse normal order capture/refund accounting for every cycle; do not introduce a second subscription balance or independent debit path.

### 5.9 Settings, content, audit, and support

Optional additional Help instructions are super-admin editable, limited to 15,000 characters and rendered literally with line breaks. Clearing the field hides that section without removing the built-in guide.

- Store branding, contact details, help content, legal pages, language/timezone, top-up limits, and maintenance notice.
  - Super-admin Settings > Storefront manages the shop name, public support-contact text and logo. Final brand values are not prerequisites for using these controls; the owner confirmed that branding is not selected and should be configured in the panel. Name is at most 100 characters and rejects control characters; contact is nullable plain text up to 500 characters, shown on Help without interpreting HTML or links.
  - Logo upload accepts JPEG/PNG/WebP under the shared 5 MiB, 16-million-pixel and 12,000-pixel limits. The source is re-encoded, then transparent 192/512 PNG derivatives contain the original aspect ratio. Only normalized branding assets are public through versioned image routes; private storage paths and metadata are never returned. Upload failure cleans staged files and preserves the prior mapping. Replacement/removal changes the live mapping and old URLs stop resolving; committed files remain private for consistent online backup snapshots, as with other historical artwork.
  - Saved branding drives navigation, document titles/icons, login/help/chat labels, wallet headings, recovery-code download headings, copyright, new authenticator issuer labels, queued activity/security email branding and verification/reset mail headers/footers/default sender display name. Recovery-code files use the generic authenticator-recovery-codes.txt filename; the configured name is literal text inside the file and never becomes a filesystem path. Existing authenticator secrets, signed verification/reset links and verified SMTP sender address do not change. A dynamic no-store /manifest.webmanifest provides the configured name and actual 192/512 PNG icon URLs with stable installed-app identity '/'. Installed OS label/icon refresh timing remains browser-controlled. The offline fallback is intentionally generic and contains no cached account or shop-settings response.

- Provider URL/key, currency conversion, sync timing, provider funds alert threshold, timeout/retry policy, and sale pause controls.
- Secrets encrypted at rest with masked write-only replacement fields; never return saved keys to the browser.
- Configure mail transport through deployment secrets; panel can send an authorized test email without revealing credentials.
  - Settings offers a fixed-content test message only to the signed-in active, verified super-admin's address. Recipient/content overrides are refused. Limit two attempts per account per ten minutes, including failed transport attempts. Record requested/submitted/failed outcomes with actor ID, without credentials, raw transport errors or message contents. A submitted result confirms handoff to the configured transport only; log/array transports and accepted SMTP messages do not prove inbox delivery. Real mail acceptance remains a deployment check.
- Audit authentication, permission changes, price changes, reviews, financial actions, secret rotation, export, and sensitive delivery access.
- Customer–admin chat inbox with assignment, unread counts, replies, private notes, linked records, and lifecycle controls as specified in section 4.8.
- Maintenance mode blocks new financial operations while workers continue reconciliation and authorized staff access.
  - A separate super-admin **Financial maintenance mode** setting defaults off and publishes a plain customer notice. It is distinct from the purchase-only sales pause and Laravel's HTTP maintenance command. Setting changes are transactional and audited with the enabled/disabled boolean.
  - Block new checkout quotes/orders, top-up submissions, subscription activation/reactivation and renewal authorization, automatic renewal cycles, manual wallet adjustments and new supplier-funding entries. Check at the financial write transaction, after matching committed-request replay checks. Top-ups also check before image staging and recheck before commit; a newly closed gate removes uncommitted proof files.
  - Allow authenticated customer/staff access, existing histories/delivery, support chat, subscription cancellation, pending top-up review/cancellation, processing of already accepted orders, refunds/releases, cost/supplier recovery evidence and reconciliation. Matching committed replays remain safe; maintenance does not create replacement transactions or reverse completed ones.
  - Renewal scans still expire paid entitlements and record scan completion. Maintenance defers new billing without changing consent, due dates or billing status. Turning the gate off resumes only ordinarily eligible cycles, once per due cycle. The existing seven-day retry window still applies; a longer outage does not authorize catch-up charges or extend service periods. Expired windows require explicit customer reactivation.
  - The banner and customer purchase/top-up/confirmation buttons reflect the latest bootstrap state; server transaction checks enforce the current setting even for stale tabs. This gate preserves ongoing settlement and is not a database-restore/migration shutdown mechanism.


## 6. Verified supplier API contract

Reference: [Canboso Swagger UI](https://canboso.com/api/swagger/). The embedded OpenAPI document was inspected through [Swagger initialization data](https://canboso.com/api/swagger/swagger-ui-init.js) on 23 November 2026. It identifies itself as Buyer API version 2.2.0, OpenAPI 3.0.3, with server `https://canboso.com`.

These are documentation findings, not authenticated integration test results. No buyer key was supplied and no live purchase was attempted. Recheck the contract before implementation and before release.

### 6.1 Endpoints

| Method/path | Purpose | Documented authentication and important behavior |
| --- | --- | --- |
| `GET /api/v2/telegram-buyer/products` | Catalog | Required `key` query parameter; returns wallet currency and product data |
| `POST /api/v2/telegram-buyer/purchase` | Wallet-funded supplier purchase | JSON `key` and `product_id`; required `Idempotency-Key` header, 8–128 characters |
| `GET /api/v2/telegram-buyer/balance` | Supplier wallet visibility | Required `key` query parameter; wallet currency and balance inferred from buyer key |
| `GET /api/v2/telegram-buyer/orders` | Reconcile supplier order status | Prefer `x-buyer-key` header; optional exact `orderCode`; without filter returns at most ten recent orders |

Only the backend calls these endpoints. Redact query credentials in outbound HTTP logs, reverse-proxy logs, error trackers, and traces. Do not assume the header authentication documented for order history is accepted by every endpoint.

### 6.2 Catalog and purchase mapping

- Map `productId`, `name`, `description`, `image`, `productType`, structured `price`, `availability`, `promotions`, and `purchaseRequirements`.
- Use numeric amount and explicit currency fields; never parse localized price text for calculations.
- Product types documented are `account`, `slot`, and `upgrade_account`.
- `availability.available` may be null. Unknown inventory is distinct from zero stock.
- Resolve relative supplier images against the approved provider origin; restrict remote fetches and uploads to prevent arbitrary internal-network requests.

| Product flow | Required request data and handling |
| --- | --- |
| Account product | `product_id`, supported positive `quantity`; save returned delivery accounts securely |
| Special ChatGPT Business slot | `product_id = slot_chatgpt_business`, `customer_email`, `slot_months` from returned allowed months; quantity omitted or one |
| Catalog slot | Catalog `productId`, `customer_email`; quantity omitted or one; do not send `slot_months` |
| Account upgrade | `product_id`, quantity, and one trimmed, nonempty, unique `customer_accounts` identifier per unit; API documents a single-email alternative for one unit |

The frontend form and backend validation must honor returned requirements, including fixed quantity and allowed months. Apply explicit supported-flow validation rather than blindly rendering and trusting arbitrary provider fields. Account identifiers are sensitive data; do not request passwords unless a separately reviewed, documented product contract requires them.

Purchase responses contain order information, payment information, and possibly delivery credentials. Store provider code, status, fulfillment status, ordered/bonus/final quantities, actual charge/currency, relevant input snapshot, and encrypted delivery. Supplier discounts and bonuses are recorded as returned; they do not automatically change the customer's confirmed retail charge.

### 6.3 Fulfillment and recovery limitations

- Successful purchases can complete immediately or remain paid while the seller handles slots/account upgrades.
- Order history exposes status and amounts but does not return delivered credentials or supplier internal costs/profits.
- Known codes support exact lookup. The recent-ten list is only an investigative aid and cannot reliably map an uncertain local order under concurrent traffic.
- Persist the original response securely before considering a job finished. Same-key replay may recover a lost response within provider guarantees; confirm retention and replay behavior with the provider.
- If replay cannot recover credentials or a definitive purchase outcome, require manual supplier reconciliation. History alone cannot reconstruct delivered passwords.
- No fulfillment webhook, refund/cancel endpoint, purchase quote endpoint, or client-reference search is documented in the inspected contract.
- Delayed deliveries require polling and potentially manual supplier retrieval; document the agreed delivery channel before enabling affected products.

### 6.4 Rate limits and error handling

The documented window is 60 seconds: 60 requests per key across endpoints; 120 per source IP; endpoint limits are 30 each for products, balance, and orders, and 60 for purchase. Authentication failures have lower limits. Repeated violations can cause escalating temporary penalties.

- Use a shared limiter across workers and endpoint-specific budgets, leaving headroom for interactive purchases.
- Honor `Retry-After`, including edge responses; apply bounded backoff and jitter. Do not poll every outstanding order without a global budget.
- Proposed catalog sync every five minutes and balance check every two minutes; order polling is scheduled fairly within remaining quota.
- GET requests may retry transient errors safely. Purchases retry only with the same persisted key and identical body, within confirmed provider replay guarantees.
- Documented purchase responses include 400, 401, 404, 409, 429, and 503. Inspect semantics rather than equating HTTP code with payment outcome.
- A 409 can mean insufficient inventory, in-progress purchase, or idempotency conflict; it is not universally a final failure.
- Timeouts, connection loss after send, invalid/truncated success bodies, and ambiguous server errors require reconciliation while funds remain reserved.
- A documented negative acknowledgement may release a reservation only on its first sent attempt, with a structured false success flag and no conflicting order/charge evidence. Later rejections cannot resolve a previous uncertain attempt. Local budget/cooldown deferrals are known-unsent and do not consume a sent-attempt count.
- Freeze the credential used for each network dispatch and compare it with the original request fingerprint. Reserve shared local rate budget atomically, honor numeric or HTTP-date retry delays within configured bounds, and skip stale deferred jobs after a newer attempt. Transport status metadata is controlled by the adapter, not by fields in the supplier response body.
- Pause affected sales and alert staff on authentication failures or unsupported contract changes.

## 7. Money, pricing, and financial rules

### 7.1 Currency and arithmetic

- Customer balances, quotes, retail prices, and local journal entries are MMK only.
- Supplier wallet may be VND or USD depending on the key. Never label raw provider values as MMK.
- Store customer amounts as signed 64-bit integer MMK; validate bounds and multiplication overflow before posting.
- Store provider native amounts and conversion rates using canonical decimal strings or scaled integers with explicit scale; SQLite floating-point arithmetic must not determine financial values.
- Use decimal-safe application arithmetic. Conversion rates have explicit direction: MMK per one native supplier currency unit.
- Reject missing/unsupported currencies or absent conversion configuration; never assume a 1:1 conversion.
- Preserve native amount, currency, conversion rate/version, estimated cost, and actual charge on each order.
- Provider `usdRate` describes provider conversion and is not an MMK exchange rate.

### 7.2 Retail pricing

For optional calculated pricing:

```text
estimated_cost_mmk = native_unit_cost × mmk_per_native_unit
fixed_markup_price = estimated_cost_mmk + configured_fixed_markup_mmk
percentage_markup_price = estimated_cost_mmk × (1 + markup_percent / 100)
retail_unit_price = round_up(selected_price, rounding_increment_mmk)
retail_total = retail_unit_price × quantity
```

The rounding increment is configurable, proposed default 100 MMK. Fixed manual prices take precedence; validate positive whole MMK and margin policy. Percentage markup is applied to cost and is not the same as gross-margin percentage. Duration-specific prices require explicit variant mapping.

Bulk pricing uses exact decimal multiplication/addition for native cost, MMK conversion and markup, then one ceiling operation to the selected increment. Native/FX/markup decimals support up to twelve places within the existing numeric bounds; intermediate values are not truncated to eight places. Previews read one database snapshot, and encrypted version-2 tokens bind the reviewing staff member, five-minute expiry, product state and conversion rate. Applying verifies identity/expiry and all snapshots inside the same write transaction as price/audit updates. Changed FX or products refuse the entire batch; tokens expire at the boundary and legacy tokens require a fresh preview.

The optional minimum estimated gross margin setting accepts whole percentages 0-99. Gross margin is (confirmed retail total minus estimated supplier cost) divided by confirmed retail total; it is not markup on cost. Blank disables the rule; zero requires break-even or better. An enabled rule refuses unknown costs or insufficient margin before reservation, with a recheck before a known-unsent first dispatch. It does not rewrite confirmed retail prices. The accepted threshold, retail amount and FX snapshot govern actual-charge review: a higher or incomparable supplier cost breaching that frozen margin retains the original evidence, captures only confirmed retail and defers completion to staff recovery. Operator-approved values remain required before launch.


Example only: native cost 100,000 VND, configured rate 0.18 MMK/VND, estimated cost 18,000 MMK, 25% markup gives 22,500 MMK. These are illustrative values, not market rates.

Freeze the retail quote and conversion snapshot used for acceptance. Actual supplier cost may differ because of discounts or price changes. If the provider cannot cap the charge, use recent catalog checks, configurable exposure limits, and sales pauses; these reduce risk but do not guarantee a maximum upstream charge. Unexpected accepted charges enter review without silently charging the customer extra. The completion service itself requires delivered fulfillment before recognizing revenue/cost or activating an entitlement; captured payment alone cannot complete an order.

Implemented exposure policy: super-admin can configure nullable per-order and global unresolved estimated-MMK caps plus frozen native-charge increase and minimum-margin rules. Blank disables a control; zero percent reviews any increase. Amount limits fail closed for unknown estimates and serialize with reservations; first dispatch rechecks current limits only while the purchase is known unsent. Unresolved captured costs consume the larger of estimate/recorded valuation. Excess, missing or incomparable charges under the accepted variance policy retain evidence and capture only confirmed retail, with completion deferred to explicit staff recovery. Configure operator-approved values before sales; none are invented by default.

Checkout implementation: quotes retain encrypted versioned procurement snapshots covering supplier product/type, native amount/currency, MMK rate, buyer credential fingerprint, demo/live mode, requirements and duration/plan semantics. Snapshot comparison and exact expiry checks run inside the reservation transaction. Changes to those procurement terms require a fresh quote; equivalent decimal formatting and object-key ordering do not. An unexpired retail price and its display label remain honored across cosmetic catalog renaming or retail price edits. Stock, publication and sales pauses are checked again. The confirmation dialog uses the server's quoted quantity/duration rather than mutable form values. Existing consumed quotes still recover their original order; unconsumed legacy quotes without snapshots must be refreshed.

Quote creation prepares validated inputs and a canonical procurement snapshot before acquiring the SQLite write lock. Inside the IMMEDIATE transaction it refreshes the product, rechecks availability/stock and compares procurement terms before atomically storing the quote with current retail/name values and a fresh expiry. A concurrent supplier/input-contract change refuses creation without a reservation; cosmetic/retail changes use the current confirmation values. This reduces contention without weakening purchase-time snapshot or wallet rules.

### 7.3 Wallet invariants

```text
total_wallet_funds = posted customer credits - captured spending - authorized debits
available_wallet_funds = total_wallet_funds - active_reservations
available_wallet_funds >= 0
active_reservations >= 0
```

- Reservation transfers value from available to reserved; capture reduces reserved and total wallet funds; release returns reserved to available.
- Every money operation has a unique business event key and balanced journal transaction.
- Customer balance caches update within the same database transaction as journal entries.
- Rebuild and verify balances from immutable records; never treat a browser value as evidence.
- One top-up credits once; one order reserves once, captures at most once, and refunds no more than its captured retail amount.
- Each reservation has exactly one final disposition: capture or release.
- Manual adjustments and reversals preserve original entries and link to them.

### 7.4 Mini-ledger posting model

Use a lightweight double-entry MMK journal with customer-specific available and reserved liability subaccounts. Debit/credit totals must balance within each journal transaction.

| Event | Debit | Credit |
| --- | --- | --- |
| Approved top-up | Payment-method clearing/cash | Customer available-wallet liability |
| Order reservation | Customer available-wallet liability | Customer reserved-wallet liability |
| Reservation release | Customer reserved-wallet liability | Customer available-wallet liability |
| Accepted supplier payment | Customer reserved-wallet liability | Deferred sales |
| Fulfillment confirmed | Deferred sales | Sales revenue |
| Matched supplier charge, confirmed or explicitly estimated MMK valuation | Deferred fulfillment cost | Supplier prepaid asset |
| Fulfillment cost recognized | Cost of goods sold | Deferred fulfillment cost |
| Wallet refund before fulfillment | Deferred sales | Customer available-wallet liability |
| Wallet refund after fulfillment | Sales returns | Customer available-wallet liability |
| Supplier wallet funding | Supplier prepaid asset | Cash/bank clearing |

Track native supplier funding and debits separately alongside MMK valuation. Release deferred cost to cost of goods sold on fulfillment, or to a documented loss account if the purchase becomes irrecoverable. Supplier refunds require separate evidence and postings; customer refunds do not imply supplier reimbursement. Opening balances, conversion differences, fees, and corrections use explicit documented adjustment accounts. Estimated valuations must be labeled and corrected through linked postings when confirmed.

Finance definitions:

- Approved top-ups are receipts increasing wallet liabilities, not sales revenue.
- Reserved funds remain customer liabilities until captured.
- Captured but unfulfilled orders remain deferred sales under this internal reporting model.
- Realized gross profit = recognized net sales minus recognized supplier costs; excludes unrecorded operating expenses and taxes.
- Outstanding customer liability = all available and reserved customer wallet liabilities.
- Provider prepaid funds are an asset in native currency with MMK valuation, not customer wallet funds.
- This operational ledger is not a substitute for jurisdiction-specific accounting advice or statutory accounts.

## 8. State machines and transaction boundaries

### 8.1 Top-up states

```text
pending -> approved
pending -> rejected
pending -> canceled
```

Approved, rejected, and canceled requests are terminal. Reversals are separate financial events. Use an atomic conditional update on pending state and unique approval posting reference.

### 8.2 Order, payment, and fulfillment states

Maintain separate states to avoid confusing accepted payment with delivered service.

| Dimension | States |
| --- | --- |
| Order | queued, purchasing, processing, completed, failed, review_required, refunded |
| Local payment | reserved, captured, released, partially_refunded, refunded |
| Fulfillment | not_started, awaiting_supplier, delivered, exception |

Typical paths:

```text
queued/reserved -> purchasing/reserved
purchasing/reserved -> completed/captured/delivered
purchasing/reserved -> processing/captured/awaiting_supplier
purchasing/reserved -> failed/released
purchasing/reserved -> review_required/reserved
processing/captured -> completed/captured/delivered
processing/captured -> review_required/captured
captured -> partially_refunded or refunded, through approved refund events
```

Unknown outcomes never trigger automatic release/refund. Verified uncharged failures release reservations. Verified supplier acceptance captures once, even if supplier fulfillment is delayed. A verified terminal supplier rejection after capture requires a refund decision with evidence. Full refund may set order state refunded; partial refunds retain fulfillment history and show refund amount separately.

### 8.3 Purchase transaction sequence

1. Validate customer, product, quote, inputs, stock freshness, limits, provider configuration, and client request key.
2. In a short SQLite write transaction, claim the quote/idempotency key, atomically reserve available funds, create order and immutable request snapshot, persist provider idempotency key, and create durable job/outbox row.
3. Commit before making any network request.
4. Worker claims the job with a lease/atomic state transition and calls the provider with a bounded timeout.
5. In another short transaction, persist encrypted response/delivery, supplier code and charge, reconcile payment/fulfillment states, post the necessary unique journal events, and enqueue notifications.
6. Recover crashed/stale workers through the same request identity, never a new supplier purchase key.

Client idempotency is scoped by customer and operation; duplicate requests with matching payload return the existing order, while changed payloads conflict. Provider idempotency keys are generated once per local order and bound to a canonical request hash, original key version, and exact payload. Do not move an uncertain purchase to a newly rotated provider key without provider-confirmed recovery semantics.

Use a transactional outbox or a job table written within the order transaction. After-commit dispatch alone must not leave a committed reservation with no recoverable dispatch record. A sweeper finds stuck reservations and jobs, attempts safe reconciliation, and alerts staff; elapsed time alone does not prove a failed purchase.

## 9. Technical architecture and SQLite constraints

- One Laravel application owns all authentication, authorization, calculations, ledger postings, and supplier integration.
- React customer and admin route groups may share components and build tooling while having separate navigation and permission checks.
- Suggested backend modules: Identity, Catalog, Pricing, Payments/TopUps, Wallet/Ledger, Orders/Fulfillment, Provider Integration, Support, Notifications, Settings, Audit, Reporting.
- Provider adapter operations: fetch catalog, fetch balance, purchase, fetch order status; normalization and raw-payload handling stay inside the adapter boundary.
- SQLite foreign keys enabled, WAL mode evaluated/enabled, bounded busy timeout, short writes, proper indexes, and bounded retry on `SQLITE_BUSY`.
- SQLite has a single writer. Do not rely on row locks or assume Laravel `lockForUpdate()` supplies row-level locking on SQLite.
- Use conditional state/balance updates and an appropriate write transaction strategy, with affected-row checks and uniqueness constraints.
- Never hold a database transaction open during supplier calls, uploads, or mail delivery.
- Use a database-backed durable queue initially with conservative worker concurrency. All workers share the same local database; filesystem/network-mounted database sharing is excluded.
- Local filesystem or single-host transactional infrastructure coordinates shared provider rate limits and worker leases.
- Deploy one host initially; validate queue, admin actions, and checkout contention using representative load.
- If sustained write contention or multi-host deployment is required, migrate to a server database and shared queue/cache infrastructure. Keep business logic database-portable.

## 10. Data model

All domain tables use primary keys, timestamps where appropriate, explicit foreign keys, and indexed lookup fields. Public references should be opaque identifiers. Financial relationships are retained; avoid cascading deletion of journals, orders, users with balances, or payment evidence.

| Entity/table | Main fields and constraints |
| --- | --- |
| users | name, normalized unique email, optional phone, password hash, verified_at, status, locale |
| roles, permissions, assignments | Explicit server-enforced access grants |
| sessions, password reset records | Framework-managed authentication data |
| provider_accounts/key_versions | Provider identity, allowed base URL, encrypted key versions, active currency, last health check |
| categories | name, slug, status, ordering |
| products | provider account/product ID unique pair, type, native price/currency, availability, requirements, local content, publication flags, sync version |
| product_variants/prices | Product and duration/option identity, fixed retail MMK or rule, conversion version, price version |
| pricing_rules, exchange_rates | Decimal-safe rates, direction, effective date, actor, rule scope and precedence |
| payment_methods | Destination details, limits, instructions, status, archived_at |
| topups | Unique reference, customer, amount MMK, method/instruction snapshot, transfer metadata, proof, state, reviewer, reason, reviewed_at |
| file_assets | Private path, content type, size, hash, owner, purpose, retention metadata |
| wallets | Unique customer, cached total/reserved MMK, version; nonnegative consistency checks |
| wallet_reservations | Unique order, amount, active/captured/released state, timestamps |
| ledger_accounts | Code, account type, customer/method association, currency |
| journal_transactions | Unique business event key, event type/reference, actor, reason, reversal link, posting date |
| journal_entries | Journal/account foreign keys, integer MMK debit or credit, immutable posted records |
| checkout_quotes | Customer, variant/input hash, price/quantity snapshot, price version, expiry, consumed order |
| subscription_plans | Product/variant, monthly price/version, duration semantics, provider-verified renewal method, eligibility, retry/reminder rules |
| subscriptions | Customer, plan, renewal permission, billing/entitlement states, consent version/time, authorized MMK amount, billing anchor/timezone, paid period dates, next due date, cancel/pause metadata |
| subscription_cycles | Subscription, unique cycle identity, due time, price/input snapshot, linked unique order, attempt/retry deadline, activation/expiry evidence, result |
| orders | Public reference, customer, product snapshots, quote, retail MMK, separate states, native actual/estimated costs, conversion snapshot, provider code |
| provider_purchase_requests | Unique order/key, canonical request hash, encrypted replay payload, provider key version, attempt state |
| provider_attempts | Request, attempt number, timestamps, safe HTTP/error metadata, protected response, retry_at |
| order_deliveries | Order, encrypted accounts/instructions, fulfillment evidence and timestamps |
| order_supplier_events | Immutable original-order outcomes: retrieved delivery, terminal failure, confirmed uncharged release or received supplier credit; actor, retry key/fingerprint, evidence, native amount and MMK book value; credentials excluded from event history |
| refunds | Order, amount, reason, evidence, actor, unique event key, posting reference |
| provider_funding_transactions | Native amount/currency, MMK valuation, fees, external reference, evidence, reconciliation state |
| jobs/outbox, failed_jobs | Durable dispatch, lease/retry metadata, failures |
| sync_runs | Provider, scope, version, status, counts, safe errors, started/completed timestamps |
| conversations | Customer, subject, optional authorized order/top-up/subscription context, lifecycle state, assigned staff, last message time |
| conversation_participants | Conversation/user pair unique, participant role, last visible read-message cursor, read timestamp |
| chat_messages | Conversation, sender, sender-scoped client UUID, server order/cursor, text, public reply/private note visibility, redaction metadata, sent timestamp |
| chat_attachments | Message/file foreign keys; authorization inherits parent-message visibility; private storage only |
| notifications | Recipient, event reference, channel, read/delivery state |
| audit_logs | Actor, action, target, redacted before/after details, request ID, timestamp |
| settings | Typed permitted settings; secret values encrypted or deployment-managed |

Important database guarantees:

- Unique customer/operation/client idempotency key and unique provider purchase key.
- Unique quote consumption and order reservation.
- Unique subscription/cycle identity and at most one purchase order per cycle; duplicate scheduler runs and top-up-triggered rechecks converge on the same cycle/order.
- Unique conversation/sender/client-message UUID and indexed conversation/message cursor for duplicate-safe chat delivery and reconnect recovery.
- Unique journal business event key; unique top-up approval event and order capture event.
- Provider order code unique within provider account when present.
- Positive transaction amounts and valid enum/state values enforced in application and suitable SQLite constraints.
- Index histories by customer/time, review queues by state/time, supplier lookups by code, and ledger entries by account/time.
- Journal balancing is validated within the posting service transaction; row checks alone cannot guarantee cross-row balance.

## 11. Proposed local API and pages

These are this platform's routes, not Canboso routes. Final controller naming may vary while preserving behavior.

| Group | Routes |
| --- | --- |
| Auth | `POST /auth/register`, `/auth/login`, `/auth/logout`, `/auth/forgot-password`, `/auth/reset-password`; verification routes |
| Public catalog | `GET /products`, `/products/{slug}`, `/categories`, `/store-info` |
| Profile | `GET/PATCH /me`, password/email change, session list/revoke |
| Wallet | `GET /wallet`, `/wallet/transactions` |
| Top-ups | `GET /payment-methods`; `GET/POST /topups`; `GET /topups/{reference}`; `POST /topups/{reference}/cancel` |
| Checkout/orders | `POST /checkout/quotes`; `POST /orders`; `GET /orders`, `/orders/{reference}`; authorized delivery reveal |
| Subscriptions | `GET/POST /subscriptions`; `GET /subscriptions/{reference}`; authorized enable/disable renewal, price confirmation, and reactivation actions |
| Notifications | Notification list/read |
| Customer chat | `GET/POST /conversations`; `GET /conversations/{reference}`; cursor-paginated messages; idempotent message send; read-cursor update; protected attachment download |
| Staff chat | Authorized inbox/search, reply, private note, assignment, lifecycle/redaction actions, and private broadcast-channel authorization |
| Staff request context | `GET /api/v1/conversations/{id}/context` requires active authorized support staff. It returns customer identity, an allowlisted linked-request summary and eligible staff identities. Workspace links reflect the staff member's existing permissions; supplier costs, delivered credentials, purchase inputs, transfer/proof details and staff email addresses are excluded. |
| Loaded inbox refresh | `GET /api/v1/conversations` accepts up to 100 distinct positive `refresh_ids[]`, returning matching rows in `refreshed` alongside the normal cursor page. The client batches larger loaded lists and removes refreshed IDs that no longer match current ownership/search/assignment/status/unread filters. A selected conversation remains open separately from the filtered list. Search includes authorized linked order/top-up/subscription references; `unassigned=1` selects requests without an assignee. |
| Chat redaction recovery | `GET /api/v1/conversations/{id}/redactions?after_id={id}&through_id={id}` returns up to 50 visible redacted-message IDs and a continuation. Normal message responses include a visibility-scoped redaction count so polling clients can refresh already-loaded history after missed live events. No original content, reasons, attachments or private-note IDs are exposed to customers. |
| Admin customers/staff | Customer search/detail/status; controlled adjustments; staff/role management |
| Admin catalog | Product/category CRUD; price preview/update; sync trigger/history |
| Admin finance | Payment-method CRUD; top-up review; ledger/reports/exports; provider-funding register |
| Admin orders | Order search/detail/reconcile; controlled same-request retry, delivery, refund |
| Purchase attempts | `GET /api/v1/admin/orders/{order}/attempts?page={page}`: financial order staff receive 15 metadata events per page. Immutable run/phase records include dispatch counters, HTTP/receipt codes, retry times and linked recovery sources. Full normalized responses are encrypted and excluded from this API; a matching saved acceptance receipt can complete the original order without network replay. |
| Admin supplier outcomes | Current implementation: `GET/POST /api/v1/admin/orders/{order}/supplier-events`; `POST /api/v1/admin/orders/{order}/supplier-events/preview` for received-credit book valuation. Protected operations require evidence, a stable client UUID and password/MFA confirmation; retrieved delivery is restricted to administrators. |
| Admin operations | Dashboard, settings, audit logs, support, failed-job review |
| Admin subscriptions | Plan configuration, subscription list/detail, billing pause, evidence-based reconciliation, renewal report |

Authenticated APIs require CSRF-protected session authentication and ownership/permission checks. Purchase and other money-changing endpoints require idempotency keys. Return stable local error codes, safe messages, field validation errors, and request correlation IDs; use pagination metadata. Never forward raw supplier exceptions to customers.

Customer pages: home, catalog, product detail, login/register/reset/verify, account dashboard, wallet, new top-up, top-up history/detail, checkout, order history/detail, subscription list/detail/renewal controls, profile/security, notifications, support conversation list/chat view, legal/help.

Admin pages: dashboard, customers/detail, staff/permissions, products/detail/pricing, categories, payment methods, top-up queue/detail, orders/detail/review, ledger, reports, provider funds/sync health, shared chat inbox/conversation workspace, settings, audit.

## 12. SPA, PWA, and user experience

### 12.1 Application behavior

- Mobile-first customer app and responsive desktop-oriented admin panel.
- App manifest, install icons, theme color, and HTTPS deployment for installation support.
- Service worker caches only the public application shell and explicitly public static assets.
- Wallet, auth, order, delivery, payment proof, admin, and financial API responses are network-only with appropriate `no-store` headers. Do not persist them in service-worker caches or browser storage.
- Offline state explains connectivity requirements and disables submissions. Never queue top-ups, approvals, purchases, refunds, or adjustments for automatic offline replay.
- Logout clears in-memory customer data and any applicable client caches; test account switching on shared devices.
- Show an update prompt for new app versions; do not force reload during a financial submission.
- Accessible labeled controls, keyboard navigation, focus management, readable contrast, and Myanmar-compatible fonts.
- Consistent loading, empty, validation, failure, and retry states. Prevent accidental repeated submissions while showing request progress.
- Preserve search/filter/page state when navigating from histories to detail and back.
- Show MMK with grouping and clear labels; avoid exposing internal provider jargon to customers.

### 12.2 Visual direction and design system

Design goal: a polished digital-services storefront and a professional operations console, with clear hierarchy, consistent components, and confident handling of financial information. “Modern” describes visual quality and usability; avoid tying the specification to a short-lived visual trend.

- Customer app: approachable storefront, prominent product discovery, clear MMK prices, visible wallet access, and simple purchase steps.
- Admin panel: compact, readable workspace with clear status, efficient filters, aligned financial values, and predictable actions.
- Use shared brand tokens and component foundations while tailoring layout and density to each audience.
- Proposed visual direction: neutral backgrounds, white/tonal surfaces, a single primary brand accent, restrained borders/shadows, and consistent rounded corners. Final palette follows the approved store identity.
- Use semantic tokens for color, typography, spacing, radii, elevation, focus, layering, and motion. Avoid page-specific arbitrary styles that break consistency.
- Light and dark themes with a saved preference and system-preference default; both themes require full contrast and state verification.
- Clear type scale and reading hierarchy; proposed default body size 16 px for customer content, with compact admin metadata remaining readable. Myanmar text needs appropriate font fallback, line height, and sufficient control height to avoid clipping marks.
- Use tabular numerals and consistent alignment for balances, prices, and ledger values. Keep currency labels and negative/refund signs unambiguous.
- Consistent icon family; label important actions and provide accessible names for icon-only controls.
- Product artwork should use consistent aspect ratios and fallback imagery. Do not imply official affiliation with supplier brands.
- Restrained transitions, proposed 120–200 ms for simple interactions, with reduced-motion support. Animation must not delay checkout or obscure status.
- Shared components include buttons, inputs, selects, search, cards, badges, alerts, tabs, pagination, tables, dialogs, drawers, skeletons, empty states, upload previews, and chat messages.
- Every component defines default, hover, focus, pressed, disabled, loading, validation, and error states where applicable.
- Financial confirmations show the product/action, exact MMK amount, relevant balance impact, and clear confirmation/cancel actions. Success screens provide a reference and useful next step.

### 12.3 Responsive layout requirements

Use fluid layouts, flexible grids, and content-driven breakpoints. The following are planning ranges, not device detection rules:

| Viewport width | Customer layout | Admin layout |
| --- | --- | --- |
| 320–639 px | Single-column forms, compact header, touch navigation, product grid adapts between one and two columns only when content remains readable | Sidebar becomes an accessible navigation drawer; stacked panels; focused task/detail pages |
| 640–1023 px | Two/three-column catalog where space permits; adaptable account navigation | Collapsible navigation, wrapping dashboard panels, compact filters and task views |
| 1024–1439 px | Multi-column catalog and side-by-side product/checkout details where appropriate | Persistent or collapsible sidebar, full filter toolbar, tables and detail panels |
| 1440 px and above | Centered content with bounded reading widths and a wider product grid | Broad data workspace with optional master/detail panels and sensible maximum widths |

- Support portrait/landscape orientation and continuous resizing without lost form content or navigation state.
- No page-wide horizontal overflow at 320 px and wider. Wide data tables may scroll inside a labeled container; keep the page and main actions usable. Overflowing tables expose a contextual region name, a keyboard Tab stop and localized left/right-arrow instructions. Remove the extra Tab stop when the table fits, including after resizing or data changes.
- Use sensible maximum widths, proposed 1440 px for the storefront and up to 1920 px for admin workspaces, with narrower forms/reading areas. Avoid stretching text fields or paragraphs across the full monitor.
- Catalog cards keep names, duration, price, availability, and primary action readable; do not force a fixed column count at the expense of content.
- On mobile, product details, order summaries, wallet cards, subscription controls, and top-up forms stack in task order. Sticky purchase actions must not cover content, errors, or the device safe area.
- Customer navigation may use a compact bottom bar for Shop, Wallet, Orders, and Account; support chat stays easy to reach without overlapping it. Desktop uses a clear header/account navigation.
- Admin navigation becomes a drawer on small screens with focus containment, Escape/back dismissal where appropriate, active-section indication, and restored focus on close.
- Filters wrap or move into a drawer on small screens; keep search, applied-filter count, reset, and the primary action discoverable.
- For mobile histories, prefer labeled record cards or reduced columns with a detail link. Financial tables retain amounts, state, reference access, and actions; never hide essential values without an accessible alternative.
- Dialogs adapt to the available viewport, using full-screen sheets where appropriate; long content scrolls internally while required actions remain reachable.
- Desktop chat supports conversation list, message pane, and optional context pane; tablet can collapse context; mobile opens one pane at a time with clear back navigation.
- Chat composer, file uploads, and checkout inputs remain visible with the virtual keyboard open. Account for safe-area insets and dynamic viewport height.
- Test long names, long references, large MMK values, Myanmar/English labels, empty lists, slow networks, and validation errors at every layout range.

### 12.4 Accessibility and interaction quality

- Target WCAG 2.2 AA and verify key flows with keyboard and screen-reader checks before release.
- Maintain at least 4.5:1 contrast for normal text, 3:1 for large text, and 3:1 for relevant controls/focus indicators; use text/icons alongside color for statuses.
- Provide visible focus, semantic headings/landmarks, persistent field labels, useful error text linked to fields, and appropriate live announcements for async status. Shared input/select/textarea hints use stable IDs and `aria-describedby`, preserve any existing description references, and follow the active language. A removed conditional hint must remove its association. Hint association alone does not satisfy the field-linked error or screen-reader acceptance requirements.
- Proposed touch target minimum 44 × 44 CSS px for primary controls, with sufficient spacing to avoid accidental financial actions.
- Support 200% text zoom and reflow checks at an effective width of 320 CSS px. Document justified two-dimensional table exceptions. Verify actual browser zoom separately from CSS scaling or pinch zoom, including preserved drafts, menu/dialog focus and visible primary actions. On short mobile layouts up to 600 CSS px high, compact the secondary chat activity explanation while retaining it for assistive technology; keep connection status, typing hints, the composer and useful message-reading space available.
- Keep focus and errors visible beneath sticky headers/actions; dialogs and drawers restore focus to their trigger.
- Password-manager compatibility, appropriate input types/autocomplete, and numeric entry optimized for MMK amounts.
- Preserve user input on recoverable errors and show upload progress. Sensitive financial submissions still require online confirmation and server-side duplicate protection.
- Proof, chat-image and admin-artwork uploads show native byte progress when a total is available, otherwise an indeterminate indicator. At 100%, say that transfer is complete and server confirmation is pending. A parsed response with the expected top-up/message identifier or saved-image URL is required before clearing the draft/selection; unreadable, incomplete and failed responses preserve it. Unchanged proof/chat retries retain their original request key. Session expiry still clears protected forms and account data. Uploads do not use keepalive or an offline submission queue.
- Lock the proof fields and chat composer during transmission. Report a confirmed submission separately from a following account/history refresh failure. Admin image callbacks apply only to their original mounted editor/endpoint, so late responses cannot overwrite another editor. Image removal also requires an explicit null URL acknowledgement. On mobile screens up to 680 px high, an active image upload temporarily hides secondary chat activity/connection details and allows the composer itself to scroll; the thread title and send controls remain accessible above fixed navigation.
- Essential actions must be available without hover, drag gestures, color recognition, or animation.

### 12.5 Design deliverables and visual acceptance

- Produce a reusable token/component foundation plus representative customer and admin screens before expanding the full interface.
- Representative screens: catalog, product detail, wallet/top-up, checkout/order result, subscriptions, customer chat, admin dashboard, top-up review, order detail, ledger, and admin chat inbox.
- Review customer and admin layouts at 360 px, 768 px, 1280 px, and 1920 px, plus 320 px reflow and mobile landscape checks.
- Verify light/dark themes, English/Myanmar content, keyboard navigation, and loading/empty/error/success states.
- Run browser checks in current supported Chrome, Edge, Firefox, and Safari, including Android Chrome and iOS Safari where available; record actual test environments and any limitations.
- Capture representative screenshots and inspect spacing, hierarchy, text clipping, overflow, amount alignment, navigation, and keyboard/safe-area behavior. Correct material visual defects before considering UI work complete.
- Confirm store branding and proposed visual direction before final visual sign-off; document any later design changes in the shared tokens/components.

## 13. Security and data handling

- HTTPS; secure, HttpOnly, same-site session cookies; CSRF protection; production debug disabled.
- Global browser middleware applies private/no-store, nosniff, no-referrer and framing denial to Laravel-rendered HTML, redirects, API/file responses and early error responses, including 401/419/422/404/500 paths. The baseline CSP restricts frame ancestors, base URLs, native form destinations and objects. It is a navigation/framing policy; a complete script-source policy and deployment/browser security review remain separate work. Public static PWA assets retain their existing cache rules.
- Keep Laravel's origin/token request-forgery middleware enabled. The installed framework accepts verified same-origin fetch metadata and otherwise checks the session CSRF token. On a 419, the SPA invalidates old request generations, clears protected account state and refreshes bootstrap/session-token data, including on auth endpoints. A guest login draft stays in memory for explicit retry with the new token; no login, password-reset, upload or financial mutation is automatically replayed.
- Coordinate session changes across tabs without sharing account data, tokens or credentials. Other tabs clear private views on a change signal and revalidate only after completion. Missing completion keeps private views closed and offers manual reload. Preserve ordinary in-memory form drafts when switching focus to another app.
- Bind SPA API requests to the last verified account. A mismatched `X-Account-Context` returns `409 account_context_changed` before authenticated controllers; it supplements ordinary cookie authentication and permissions. Never interpret a context header as authorization or automatically replay a stale mutation under another account.
- Hide and disable a document before a possible history freeze. A persisted browser restore reloads and bootstraps the current session before showing private views. Verify actual Back/Forward behavior on supported browsers and the deployed HTTPS origin; local synthetic lifecycle coverage alone does not establish production snapshot privacy.
- Bind a sign-in to its verified credential state and an independently revocable server-side authorization. A stale or replayed session payload cannot recreate an authorization after sign-out. Ordinary sign-out affects the current sign-in; password/security revocation can invalidate other devices. Refresh the authorizing current binding only after its security transaction commits. Session metadata expires separately from retained business evidence.
- Hash user passwords through Laravel facilities. Encrypt provider keys, replay payloads, delivered credentials, and sensitive account identifiers at rest.
  - Account passwords use a shared policy: at least 10 characters for registration/change/reset, at least 12 for initial administrator creation, valid UTF-8 with a maximum of 72 bytes, and no null characters. The byte ceiling matches the current bcrypt storage limit and applies to login and sensitive reauthentication as well as creation. Unicode is accepted; text is not silently truncated, trimmed or normalized. Form guidance explains the byte limit. Delivered supplier credentials are separate from platform account-password policy.
  - A successful password change revokes outstanding reset tokens. A confirmed email change revokes tokens associated with both the former and destination address, so a former address cannot carry a stale reset token into another account. Reset-token validation, credential/session changes, token consumption and security-notification intent run inside one SQLite transaction; notification-intent failure rolls back the operation. Separate-process cases now cover same-token reset competition, competing password changes, reset versus password change and a verified login saved after reset. Each accepted change has one durable security notice/email intent.
- Separate application encryption-key backups from database backups; define a key rotation and restoration procedure.
- Protect private file downloads with ownership/permission checks; use short-lived links only if scoped appropriately.
- Sanitize supplier/admin rich text, validate redirects/links, and use a restrictive content security policy suited to the application.
- Allowlist provider origins and limit response sizes; apply outbound timeouts and safe TLS verification.
- The implemented supplier adapter disables automatic redirects, bounds advertised/wire/decoded responses under an 8 MiB policy, spools temporary bodies and retains only a bounded encrypted purchase-evidence prefix on overflow. Both installed native handlers are tested using controlled loopback compressed/chunked responses; temporary decoder memory, real-provider TLS/timeouts and capacity require separate host validation.
- Avoid credentials and payment proof in logs, analytics, email, public URLs, or audit diffs.
- Audit sensitive reads and writes without storing the secret being revealed.
- Access-control tests must cover object-reference guessing between customers and staff permission boundaries.
- Define retention for proof, account identifiers, deliveries, logs, and backups before launch. Do not invent expiry dates or silently discard fulfillment evidence.
- Provide terms, fulfillment expectations, refund policy, privacy disclosures, and accurate reseller branding before customers can transact.

## 14. Operations and reliability

Implemented local observations: the financial admin overview and optional `shop:health --operations` expose scheduler/queue probes, completed renewal/reconciliation scans, catalog/backup success age, queue backlog/failures, stalled/review orders, old pending top-ups and unprocessed ready renewals. Queue probes preserve dispatch lag and reject older observations. Missing or stale checks warn rather than claiming readiness. Thresholds and remaining external monitoring are documented in deployment-and-recovery.md.

- Development can use the supplied Windows/XAMPP workspace. Hosting and domain are not selected, per the owner on 24 November 2026. Production hosting must support PHP/Laravel, HTTPS, durable private storage, SQLite, queue supervision, and scheduled jobs. Live integration checks are deferred at the owner's request.
- Deployment includes environment configuration, migrations, frontend build, writable private storage, worker restart, scheduler setup, and health verification.
- Health checks cover database accessibility, queue age, scheduler heartbeat, provider connectivity, recent syncs, and storage capacity without exposing secrets.
  - Implemented local storage checks measure existing private-file, backup and file-backed SQLite directories without creating files or exposing paths. They report free/total bytes and write access, warn on missing/unavailable/nonlocal directories or invalid thresholds, and compare capacity with SHOP_MIN_FREE_STORAGE_MB (default 512 MiB). In-memory SQLite has no disk location to report. Zero disables only the minimum-space comparison, not availability/write-access checks. Host quotas, reserved space, effective write permissions and capacity under real traffic still require deployment validation.
- Supervise the chat broadcasting process and monitor event-outbox age, reconnect/polling failures, and attachment storage. If broadcasting is unavailable, persisted history and polling remain functional. Include message/attachment retention and restoration in backup procedures, and include chat writes in SQLite contention tests.
- Back up SQLite using a consistent online backup mechanism or a properly coordinated snapshot that handles WAL; copying only a live main database file is insufficient.
- Back up private proofs/deliveries and required encryption material securely. Run a restore drill before launch.
- The local backup implementation publishes a ZIP only after SQLite integrity checks and per-file SHA-256 manifest verification. It records encrypted archive metadata and current attempt state, preserves earlier archives on failure, checks recorded archive presence/size, and provides `shop:backup-verify` for complete fingerprint/manifest rechecks without extraction. A verifier pass does not refresh backup age. External encryption/replication, retention and recovery drills remain deployment requirements.
- Proposed initial backup objective: at most one hour of data loss and restoration within four hours; confirm infrastructure can meet this.
- On restore, reconcile restored order/job state against supplier activity before resuming sales. Database rollback can reintroduce already-executed provider requests.
- Alert on uncertain purchases, stuck reservations, low upstream funds, old pending top-ups, queue failures, stale syncs, repeated rate limits, and ledger inconsistency.
  - Implemented supplier-wallet monitoring retains only a normalized last-successful read and latest attempt, bound to buyer credentials and demo/live mode. The dashboard reads stored observations without outbound calls. Missing, pending, failed, changed-identity, invalid or older-than-15-minute observations warn. Super-admin configures independent nullable VND/USD native thresholds (nonnegative, up to 1e12 and twelve decimal places); zero warns on an empty wallet, and balances at or below the threshold warn. No threshold is invented by default. Successful reads do not create supplier funding or alter customer wallets/journals.
  - Monotonic read sequence allocation and guarded finalization prevent late responses from replacing newer observations; failures retain the older amount with its original time. Read audits contain actor, sequence, outcome and supersession, excluding keys/raw payloads/balances. Only permitted financial staff can refresh/read wallet observations. Validated responses retain the existing allowlisted balance API shape.
  - The explicit shop:supplier-wallet-check command and five-minute schedule are gated by SHOP_SUPPLIER_WALLET_CHECKS, disabled by default. Enabling real checks belongs to future operator-approved integration/deployment. The overview's manual wallet button refreshes its health card after a successful read; status is a warning when monitoring is unconfigured or stale, not proof of sufficient purchasing capacity.

- Monitor renewal scheduler heartbeat, overdue cycles, awaiting-funds retry deadlines, and paid entitlement expiry. On downtime recovery, process only eligible current cycles without billing skipped months.
- Provide operator runbooks for provider outage, low funds, key rotation, duplicate proof, mistaken approval, delayed delivery, refund, backup restore, and unresolved timeout.
- Suggested initial targets, subject to load testing: local read APIs p95 under 500 ms and local order acceptance p95 under one second, excluding provider work and uploads. Fulfillment time is provider-dependent and must be shown honestly.
- Launch planning workload confirmed by the owner: approximately 50 concurrent customers. Local native-process contention tests are recorded separately; measure the actual HTTP/purchase arrival workload on the chosen host. SQLite suitability is an observed deployment result, not a promised unlimited capacity.

## 15. Acceptance criteria and required verification

| ID | Scenario and expected result |
| --- | --- |
| AC-01 | Customer registers, verifies email, resets password, and accesses only their own protected resources |
| AC-02 | Catalog sync imports supplier data without overwriting local retail overrides; invalid/partial sync leaves the last good catalog intact |
| AC-03 | Unsupported types, unpriced variants, missing conversion, stale/unavailable catalog, or suspended products cannot be purchased |
| AC-04 | Top-up submission requires valid private proof and creates no wallet credit before approval |
| AC-05 | Two simultaneous approvals and repeated requests produce exactly one approved credit and notification event |
| AC-06 | Rejected/canceled requests produce no credit; approved historical values remain immutable |
| AC-07 | Two concurrent purchases competing for insufficient funds cannot overdraw a wallet |
| AC-08 | Repeated same-key checkout returns the same order; changed payload with the same key conflicts |
| AC-09 | Immediate purchase captures once, preserves provider code/cost, and exposes delivery only to authorized viewers |
| AC-10 | Slot and upgrade input validation follows provider requirements; paid waiting orders remain processing |
| AC-11 | Definitive uncharged rejection releases once; timeout keeps reservation and enters safe recovery |
| AC-12 | Worker crash before send, after send, and before local response commit recovers with the original payload/key and no duplicate ledger capture |
| AC-13 | Provider 409 variants, 429 delay, invalid key, insufficient provider funds, and malformed responses follow documented safe handling |
| AC-14 | Delayed status reconciliation never fabricates credentials or associates an unrelated recent provider order |
| AC-15 | Fixed/markup MMK pricing uses decimal-safe arithmetic, correct rounding, versioned quotes, and immutable snapshots |
| AC-16 | Refund limits prevent over-refund; adjustments require permission/reason; journals remain balanced and wallet caches reconcile |
| AC-17 | Archiving a payment method or product preserves pending/history snapshots and financial references |
| AC-18 | Offline PWA cannot submit financial operations; private data is absent from persistent browser caches and clears correctly on logout |
| AC-19 | Exports, upload validation, MFA, CSRF, permissions, secret redaction, and private-file access meet security requirements |
| AC-20 | Backup restoration recovers records/files/keys and reconciles supplier activity before sales resume |
| AC-21 | Representative load test measures SQLite contention, queue lag, and shared provider rate limiting within agreed targets |
| AC-22 | Approved top-ups, liabilities, deferred sales, revenue, supplier costs, refunds, and margin reports reconcile to journal records |
| AC-23 | Monthly activation requires consent, sufficient available funds, and confirmed supplier fulfillment; wallet balance alone never grants service |
| AC-24 | Duplicate renewal scheduler runs and concurrent approved-top-up rechecks create exactly one order/reservation/capture per subscription cycle |
| AC-25 | Insufficient renewal funds cause no debit or provider purchase; existing paid access lasts until expiry, and timely approved funding safely retries |
| AC-26 | Cancellation stops future billing; an in-flight purchase remains recoverable; re-enabling cannot duplicate its cycle |
| AC-27 | Price increases require reconfirmation; calendar anchors, shorter months, 30-day products, late activation, and skipped-month behavior match plan terms |
| AC-28 | Only provider-verified renewal flows are enabled; delayed and uncertain renewals do not falsely activate or extend entitlement |
| AC-29 | Customer and authorized staff exchange persistent text/images, see unread/read state, and retrieve history after logout/reconnect without duplicate messages |
| AC-30 | Guessing another conversation/channel/attachment fails; customer responses and events never expose private notes or their attachments |
| AC-31 | Socket interruption, duplicate sends/events, out-of-order events, and publishing failure recover through persisted IDs/cursors and polling without message loss |
| AC-32 | Assignment, waiting/resolved/reopen behavior, redaction, operating-hours notice, and deduplicated unread-reply notifications match the chat rules |
| AC-33 | Chat upload/rate limits, plain-text escaping, private storage, PWA cache exclusion, and offline-send restrictions pass security checks |
| AC-34 | Customer and admin key flows work at 320, 360, 768, 1280, and 1920 px without page-wide overflow, clipped essential content, or inaccessible actions |
| AC-35 | Light/dark themes and Myanmar/English text maintain consistent components, readable contrast, complete states, and correct financial value alignment |
| AC-36 | Keyboard, screen-reader spot checks, touch targets, 200% zoom/reflow, focus management, and reduced-motion behavior satisfy the defined accessibility requirements |
| AC-37 | Mobile navigation, dialogs, responsive histories, chat panes/composer, virtual keyboard, and sticky actions remain usable across orientation changes |

Local navigation implementation now includes hidden closed mobile navigation, a keyboard-closeable modal menu, scoped focus wrapping and restoration, native background isolation, a skip-to-content link, route focus/titles/announcements, and error toasts kept accessible during dialogs. Selected browser checks exercise these paths, portrait/landscape/desktop resizing and reduced motion. Screen-reader, physical-device and actual 200% browser-zoom sign-off remain required.

Use automated unit tests for money/pricing/state rules, SQLite-backed feature tests for financial concurrency and authorization, provider contract tests with safe fixtures, worker crash/retry tests, and end-to-end browser checks for primary customer/admin flows. Run controlled authenticated provider tests only with operator-supplied credentials and an agreed test purchase budget/environment.

The local concurrency harness now coordinates separate PHP processes at explicit barriers. It verifies competing prepaid purchases, shared recovery-code consumption, top-up approval decisions, scheduler versus approved-funding rechecks, duplicate scheduler scans in a following month, and real database-queued duplicate purchase deliveries across both renewal cycles. Checks include one credit/reservation/capture per operation, unique notification/job intents, unchanged paid periods on retries and final journal/wallet consistency. Controller invocations use preloaded pending models; HTTP authentication/upload boundaries remain separate feature/browser checks. Simulated time and fulfillment establish local correctness, not live supplier charging, capacity or a complete process-crash matrix.

The harness also terminates actual PHP workers at five selected purchase boundaries: before dispatch, after synthetic supplier acceptance, after receipt storage, during an uncommitted capture, and after commit before queue acknowledgement. A new process reclaims the original job after controlled expiry, preserving its key/payload and checking one capture, unique completion intents and harmless duplicate delivery. The durable supplier fixture assumes same-key replay; deployed-host timing and actual provider replay/charge guarantees remain external verification.

## 16. Implementation roadmap

1. **Foundation:** finalize outstanding business decisions, application skeleton, database migrations, sessions/CSRF, roles, staff MFA, layout, deployment configuration.
2. **Provider and catalog:** adapter, contract fixtures, secret storage, catalog sync, supported product requirements, local content, pricing/conversion, provider health.
3. **Wallet and payments:** immutable journal, balance/reservation service, payment methods, private proof uploads, top-up review and histories.
4. **Purchases:** quotes, client/provider idempotency, transactional outbox, queue processing, capture/release, secure deliveries, uncertain-outcome reconciliation.
5. **Subscriptions and operations:** verified monthly renewal plans, consent and billing cycles, balance-triggered retries, entitlement tracking, admin dashboard, user/order management, refunds/adjustments, financial reports, provider-funding register, customer–admin chat with reliable delivery/private attachments, notifications, audit.
6. **Launch readiness:** PWA behavior, polished responsive customer/admin screens, light/dark themes, Myanmar/English UI, visual and accessibility verification across screen sizes, security review, concurrency/load tests, restore drill, operator runbooks, controlled live purchase verification.

Each phase must satisfy relevant acceptance criteria before depending phases are enabled for real money.

## 17. Decisions and provider confirmations still needed

These items do not prevent documenting or building foundations, but relevant financial/product features must not go live with unsupported assumptions.

Confirmed operating inputs: plan for around **50 concurrent customers** at launch. Hosting and domain are **not selected**. Final branding and support contact are **not selected**; the super-admin can configure the shop name and upload, replace or remove its logo under **Admin > Settings**, so choosing those values does not block local development. Live provider integration checks are explicitly deferred to a future stage.

| Item | Needed decision or evidence |
| --- | --- |
| Store identity | Brand name, logo, domain, customer support contacts, business operating hours |
| Visual identity | Confirm brand accent/palette, product artwork, light/dark direction, and representative mobile/desktop screen designs |
| Supplier access | Buyer key, wallet/bot mode, native currency, reseller permission, test environment or controlled purchase arrangement |
| Funding | Person responsible for supplier replenishment, alert threshold, funding evidence and valuation method |
| FX and retail | Approved MMK conversion source/update process, price rule, rounding, minimum margin and exposure limits |
| Duration pricing | Provider-confirmed pricing for special-slot months and any nonstandard variants |
| Idempotency recovery | Key retention period, replay after timeout/fulfillment, expired key behavior, simultaneous request behavior, and interaction with rotated buyer keys |
| Delayed fulfillment | Complete status vocabulary, terminal failure semantics, delivery channel, credential recovery, and support escalation process |
| Provider refunds | Whether supplier refunds exist outside this documented API, evidence requirements, and local policy for unrecoverable charges |
| Monthly subscriptions | Eligible products, same-account extension versus replacement delivery, calendar-month versus 30-day entitlement, price consent, reminder schedule, and seven-day insufficient-funds retry default |
| Payments | Initial methods/destinations, top-up minimum/maximum, reference availability, review SLA, holidays and escalation |
| Customer policy | Refund eligibility, mistaken transfer handling, account suspension/closure, cash refund process, and dispute procedure |
| Staff controls | Staff roster, permissions, adjustment limits, and whether high-value actions require a second reviewer |
| Identity and language | Confirm email-based sign-in, mail delivery access, verification policy, and initial Myanmar/English content |
| Retention | Approved proof/credential/log retention and backup deletion policy |
| Support chat | Operating hours, response targets, staff inbox permissions, message/attachment retention, moderation policy, and WebSocket-capable hosting |
| Launch capacity | Hosting, traffic expectation, worker limits, monitoring recipients, backup objectives, and maintenance ownership |

## 18. Completion definition

The initial release is complete when customers can browse supported products, register, top up through manually verified proof, purchase with MMK wallet funds, manage supported monthly subscriptions and balance-funded renewals, communicate with staff through persistent private chat, and retrieve the correct fulfillment/history; staff can operate all requested management modules and reconcile money without duplicate charges or credits. Relevant acceptance criteria must pass, unresolved provider outcomes must have an operational resolution path, and production backup/recovery and security checks must be demonstrated.
