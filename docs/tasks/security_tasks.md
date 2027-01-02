# Security Review Remediation Tasks

This backlog records follow-ups from the static security review of the repository on 2026-12-25. It describes repository evidence, not the state of any production deployment. Estimates cover changed application and test code; they exclude documentation and dependencies. Keep each task below roughly 1,000 changed lines.

Use the existing [Architecture Hardening Tasks](architecture_hardening_tasks.md) for overlapping work; this list does not duplicate its update-processing tasks.

## Current assessment

| Finding | Current status |
| --- | --- |
| Telegram bot token in HTTP and application error logs | Implemented: Telegram API errors redact the configured token in application logs and returned API data; transport failures return a generic description, and the `http_client` channel has a scoped redaction processor. Rotate any real token previously exposed in retained logs. |
| Private chats only | Implemented at the shared Telegram update processor. Message and callback-query chat types are preserved; only `private` updates reach routing, while rejected updates are recorded as processed and callbacks are answered without a chat message. |
| Family member deactivation | Implemented: active members may deactivate any membership, including their own; the last active member is protected. Deactivation preserves history, rejoining requires a new invitation, and SR-08 now revokes active family invitations with family-first concurrency locking. |
| Family member join notifications | Base flow implemented: each other active member at join commit receives an independently queued, localized private notification; the joining member is excluded, and delivery retries cannot undo the join. SR-09 tracks identifying the joining member safely in the notification. |
| Duplicate and poison updates | Confirmed open and already tracked by AH-02a/AH-02b (claim/checkpoint recovery) and AH-04a (quarantine). Do not create duplicate tasks here. |
| Redis object deserialization | Implemented: current-rate cache entries use a versioned JSON payload with strict field validation; malformed, unsupported, or legacy serialized values are discarded as cache misses. The cache key namespace is versioned, so old entries expire under their existing TTL. Local Compose binds Redis to loopback without a password; production Redis configuration is not present in this repository. |
| Environment files and production diagnostics | Local developer-specific settings are supplied through `.env.local`, which is ignored by Git and excluded from the Docker build context. Tracked `.env` and `.env.dev` may provide Dotenv defaults, but are not evidence of the values used by the local runtime. The tracked `.env.test` supplies test-environment defaults when `tests/bootstrap.php` boots Dotenv with `APP_ENV=test`; process-provided environment variables take precedence. These test values do not establish production configuration. Local Compose bind-mounts the project. Production deployment configuration is not present here, so verify how it supplies `APP_SECRET` and Redis credentials before deployment. Webhook failures log raw exception text and a full trace, and the production Docker stage has no dedicated PHP configuration. |
| Rate limiting | No dedicated rate-limiter dependency, configuration, or source file was found in the reviewed repository. Confirm the abuse-prone operations and desired limits before selecting enforcement points. |

The webhook secret is already checked fail-closed with `hash_equals()`. The repository also has a scheduled and change-triggered `composer audit --locked` workflow; a manual audit on 2026-12-25 reported no advisories. Neither requires a new remediation task.

## Tasks

- [x] **SR-01 — Redact Telegram bot tokens from logs and errors** · Priority: P1 · Estimate: 100–250 lines
  - Prevent the token-bearing Bot API URL and raw transport exception messages from reaching the `http_client` channel, application logs, or response descriptions that can be shown to users. Prefer scoped logging/redaction over disabling useful HTTP diagnostics globally.
  - Add tests with a sentinel token and simulated transport failure that assert the token is absent from captured logs and returned error data.
  - If a real bot token was present in retained logs, rotate it through BotFather and restrict or purge exposed log copies as an operational follow-up.
  - Implemented with a Telegram-scoped redactor, a Monolog processor on `http_client`, and a generic transport-failure response; tests cover both logging paths.
  - Depends on: none.

- [x] **SR-02 — Enforce private-chat-only Telegram updates** · Priority: P2 · Estimate: 100–250 lines
  - Preserve and validate `chat.type` for both message updates and callback-query messages. Reject non-private chats before user creation, context resolution, state access, or business dispatch; answer callback queries safely when rejecting a group callback.
  - Test private messages/callbacks continue to work and group, supergroup, and channel updates cause no application or Telegram-message side effects.
  - Keep the enforcement at the Telegram ingress boundary so every flow receives the same protection.
  - Implemented in the shared update processor; rejected updates are marked processed so long polling advances, and callback queries are acknowledged without sending a message.
  - Depends on: none.

- [x] **SR-03 — Add an authorized family-member deactivation flow** · Priority: P2 · Estimate: 350–700 lines
  - Policy: any active family member may deactivate any member, including themselves; block deactivation of the last active member; rejoining requires a new valid invitation. Do not introduce role rules into the current all-members-can-manage-settings MVP.
  - Add an Application use case that changes membership to inactive while preserving historical expenses and audit records; ensure every family-scoped query and command excludes inactive membership.
  - Add authorization, stale/repeated-action, and historical-data tests; update Business Requirements and Family Management UI specification only after the policy is approved.
  - Implemented: added an audited deactivation command and confirmation flow; serialized membership mutations per family; rejoining through a new invitation reactivates the existing record. Added authorization, last-member, stale-action, history-retention, and reactivation coverage.
  - Depends on: none.

- [x] **SR-04 — Notify family members when someone joins** · Priority: P3 · Estimate: 200–450 lines
  - Policy: notify every other family member active when the join commits; exclude the joining member and send only private, localized Telegram messages. Do not disclose join details to a group chat.
  - Use the existing `MemberJoined` event to enqueue one idempotent interactive command per recipient in the same transaction as the join. Isolate retries per recipient; delivery failures must not roll back committed membership.
  - Implemented with a stable event/recipient idempotency key, a recipient-scoped private-message handler, retry through the `interactive` lane, and a failure transport after bounded retries. Delivery is at-least-once if Telegram accepts a message but the worker loses the response before recording completion.
  - Tests cover recipient selection, same-family scoping, joiner exclusion, duplicate event enqueue, localization, and failed Telegram delivery.
  - Depends on: none.

- [x] **SR-05 — Replace PHP object serialization in the current-rate Redis cache** · Priority: P3 · Estimate: 200–400 lines
  - Replace `serialize()`/`unserialize()` payloads with a versioned JSON representation, or a narrowly defined safe format that never permits arbitrary class instantiation. Validate every field and treat malformed or unsupported cache entries as cache misses.
  - Test round-trip fidelity for exact decimal values and dates, malformed payload handling, and that object payloads are never instantiated. Preserve the existing cache-key and expiry semantics or explicitly version them.
  - Implemented with a strict JSON codec, a `v2` key namespace, exact-decimal and timestamp round-trip coverage, and cache-miss handling for malformed, unsupported, and legacy object payloads.
  - Depends on: none.

- [ ] **SR-06 — Complete production secret and PHP diagnostic hardening** · Priority: P2 before deployment · Estimate: 150–350 lines
  - Complete this with [AH-14](architecture_hardening_tasks.md): production must inject a unique `APP_SECRET` and authenticated/network-restricted Redis credentials rather than relying on files excluded from the production image. The local loopback-only Redis setup is not evidence of production exposure.
  - Add production PHP configuration with `zend.exception_ignore_args=On`. Keep detailed traces in restricted diagnostics only; never return raw exception text to Telegram users, and avoid logging secrets or request credentials.
  - Test production configuration and verify representative exception logs do not include function arguments or secret values. Rotate any committed value if it was reused outside development.
  - Depends on: AH-14.

- [ ] **SR-07 — Define and apply rate limits to abuse-prone operations** · Priority: P3 · Estimate: 200–450 lines
  - Inventory externally triggered operations with meaningful cost or abuse potential (for example, repeated invitation attempts and queued rate/report work), then choose limits that do not block normal household use. Prefer enforcement shared across application instances when deployed in parallel.
  - Apply limits at a boundary that covers both message and callback paths; return a localized, non-sensitive response and avoid creating duplicate queued work while a limit is active.
  - Test limit boundaries, expiry, user/family isolation, and behavior under parallel requests. Add the required limiter dependency only if the chosen design needs it.
  - Depends on: rate-limit policy decision.

- [x] **SR-08 — Revoke active family invitations when a member is deactivated** · Priority: P1 · Estimate: 350–650 lines
  - Use one lock order in invitation creation, joining, and member deactivation: acquire the family lock before any invitation-row lock. `CreateInvitationHandler` must take the family lock before checking membership and creating an invitation, preventing a concurrent deactivation from being followed by a new invitation from that member.
  - In the same transaction as member deactivation, revoke every active, unexpired invitation for that family. The initial join lookup must return only the family ID (not a managed `Invitation` entity); after taking the family lock, re-read and lock the invitation and ensure the result reflects current database state. If the locked read can return an already-managed entity, force-refresh it. Validate status, expiry, and family before consuming it. Preserve existing audit and domain-event semantics.
  - Add PostgreSQL concurrency regression coverage for create/deactivate and join/deactivate races, proving no invitation can be created or consumed after a committed deactivation in the corresponding interleaving and that the lock order does not deadlock. Include a stale Doctrine identity-map case where the invitation was revoked in the database before the locked re-read. Also cover active, expired, already revoked, and unrelated-family invitations.
  - Implemented family-first locks for invitation creation, joining, and member deactivation; deactivation now revokes all active, unexpired family invitations in its transaction. Locked invitation reads refresh managed Doctrine entities, with PostgreSQL coverage for both races and stale identity-map state.
  - Depends on: SR-03, AH-09.

- [x] **SR-09 — Identify the joining member in family notifications** · Priority: P3 · Estimate: 300–600 lines
  - Add durable Identity-owned display-name data, its database migration, and persistence/update mapping for Telegram user updates. Use this source for localized notifications to other active family members; asynchronous delivery must not depend on transient update payloads.
  - Treat the display name as a user-provided, unverified hint, not proof of identity. Define a readable fallback when it is unavailable, escape it for Telegram HTML, and never expose Telegram numeric IDs or other private identifiers.
  - Test migration and profile update/persistence, name composition and fallback, locale-specific rendering, HTML escaping, recipient scope, and absence of private identifiers in notification text.
  - Implemented optional Identity-owned Telegram display names with a migration and update mapping; asynchronous notifications use the persisted, escaped hint with localized fallback text. Tests cover profile persistence, composition, localization, escaping, and existing family recipient checks.
  - Depends on: SR-04.

## Existing tasks referenced

- **Invitation-revocation concurrency:** SR-08 builds on SR-03 and depends on the PostgreSQL integration harness AH-09 in [Architecture Hardening Tasks](architecture_hardening_tasks.md).
- **Telegram update duplication and poison-update recovery:** complete AH-02a and AH-02b, then AH-04a, in [Architecture Hardening Tasks](architecture_hardening_tasks.md). Those tasks already cover atomic claim/lease, safe polling checkpoints, bounded attempts, durable quarantine, and continuation.
- **Production runtime and secret injection:** complete AH-14; SR-06 adds the concrete `APP_SECRET`, Redis-authentication, and PHP diagnostic acceptance criteria identified by this review.
