# Phase 6 — isolated acceptance

Run from the Trans repository on the Docker host, after `docker info` succeeds:

```sh
bash tests/production/run.sh all
```

`parent` or `child` runs only the specified theme. The source of WordPress core and
plugin/theme code defaults to `../site`; set `WP_ROOT=/path/to/wordpress` to use another
installation. Needs Docker Compose v2, PHP 8.3 WP-CLI image, MariaDB 11.4, Flatsome,
Polylang, Rank Math, Classic Editor, Easy TOC and Intelly Related Posts. The child
variant uses a minimal generated child theme; test site-specific custom child themes
separately on staging.

## Isolation

- Random Compose project + own fixture database and private internal network.
- No published ports, no production database connection, no production volumes.
- A private PHP HTTP service serves the actual fixture WordPress frontend for guest
  access assertions. It uses the fixture URL `http://trans-phase6.invalid:8080`
  and starts after the dedicated worker tests; WP-Cron is disabled only in its
  HTTP process so it cannot compete with the CLI fixtures.
- Only core/plugin/theme code is copied to a temporary WordPress filesystem. No
  wp-config.php, uploads, database dump, live options or provider credentials.
- A snapshot of Trans runtime code and tests is streamed into an isolated Docker
  named volume along with fixture WordPress files. No host bind mount is needed
  (including on Colima with an unshared macOS TMPDIR). The harness cleans up only its own project
  and temporary path, including on failure. Each theme starts with a fresh DB.
- The fixture scripts require CLI, dedicated DB host/name/prefix, fixture constant
  and fixture site URL. Do not set those markers on an existing website.
- FakeProvider and mocked HTTP tests are deliberately isolated from normal use.
  The internal network does not permit real-provider traffic. Fake output is not
  an English quality acceptance result.

## What must pass

1. Clean activation and schema verification; simulated v14 -> v15 migration
   (remove the added field in fixture only, restore it, verify an existing job
   is unchanged); re-run repair idempotently. This is not a full historical v14 DB dump.
2. Actual SIGKILL of a PHP child by a shell supervisor after Polylang link (rather than attempting to self-signal container PID 1); another process cannot claim an
   unexpired lease. After explicitly aging only the fixture's lease, verify
   stale owner cannot renew/finish, recover the same linked draft, no duplicate
   or proposal, correct persisted retry counter. No need to wait the real TTL.
3. Two independent WP-CLI processes synchronized before contending for a job;
   the winner stays running while a different source is translated manually.
4. Pause stops background claims without destroying pending jobs, direct action
   still works, resume completes pending work.
5. Registered `wp trans work --wait=45 --limit=1` consumes newly enqueued work.
6. Existing DB-backed suites for queue, provider response contracts, quality,
   post/page/UX Block, taxonomy, Rank Math, links, chrome and batch behavior.
7. Real unauthenticated HTTP: a published EN control must return its unique
   content, while a linked draft must not expose translated content. Transport
   failure (status 0) is never evidence of draft privacy.
8. Repeat on Flatsome parent and on a minimal child theme.

Plugins and themes are activated through the WordPress core APIs in the guarded fixture CLI context, not through browser-facing onboarding wizards. Each plugin active state and the Trans runtime are rechecked on a fresh WordPress load. Fixture commands and legacy suites must print their final success markers; an early exit with status 0 is not considered a pass. By default any failure stops the matrix. For a diagnostic run, set `TRANS_PHASE6_COLLECT=1` to collect all legacy suite failures and attempt both fresh theme environments; fixture setup/worker prerequisites still fail fast per theme. A failed earlier suite can affect later suites sharing the fixture DB, so investigate failures in order. The diagnostic matrix still exits nonzero if anything fails. Keep complete console output if debugging. To save
output without losing the actual exit status in Bash:

```sh
set -o pipefail
bash tests/production/run.sh all 2>&1 | tee /tmp/trans-phase6-results.log
```

## Remaining release gates outside this harness

- Separate staging installation with real HTTPS/host cron or supervised WP-CLI;
  confirm queue advances with no admin tab/site traffic, restart and idle latency.
- A real configured provider on staging: translate synthetic benign VI fixtures
  with HTML, shortcode attributes, alt/caption and SEO metadata. Confirm no fake
  `EN:` markers, no malformed placeholders, accurate language and correct links;
  check logs exclude credentials and verify token usage. Do not send production
  content or credentials into this isolated harness.
- Guest browser checks on both languages, actual child-theme overrides (if used),
  public permalink/hreflang/canonical, menu/footer/sidebar and mobile rendering.
- Measure enqueue and polling latency, worker memory/CPU idle and burst workload
  on hosting similar to the target. Confirm database backup/restore before rollout.
- Roll out to a small pilot first. Never mix running worker/schema versions;
  restart supervised workers after upgrading. Do not roll out to all sites before
  integration and staging gate results are recorded.

## Results on 18/12/2026

Host PHP 8.5 standalone checks: 186 passed across 10 suites. PHP and JS syntax,
Bash syntax and Compose configuration validated. Docker daemon access is denied
inside the agent environment. User-run parent-theme integration confirmed clean
activation, migration, actual SIGKILL (137), lease exclusion and recovery without
duplicates, worker contention, simultaneous direct translation, pause/resume,
idle CLI consumption and cleanup. M1 and API runner both reported `failures=0` in the latest parent run. The
private HTTP service was healthy; published EN returned 200 with its control
marker, while the anonymous draft returned 404. API02 stopped at one outdated
cache assertion: cold in-batch dedup is not a persistent cache hit. The test now
uses a unique mock-model cache namespace, expects zero cold hits, one dedup,
three preserved copies, and full warm hits with zero HTTP. Local structural
verification measured 10 segments, 9 unique, 3 restored. Corrected API02,
remaining legacy suites and the child matrix require a Docker-host rerun.

### Latest full Docker matrix (18/12/2026)

Both parent and generated child passed all dedicated worker checks and HTTP
health. Both M1, API, API02, quality gate, queue, M2, M3, M3.S, canonical links,
M4 and image-alt suites passed (11 shared suites). Child also passed chrome.
Each API02 cold run reported 10 segments / 0 hits / 9 sent, and warm cache passed.
The matrix still returned nonzero: parent chrome (VI CTA link), both link-sync
(WP-CLI eval scope missing global `$wpdb`), and both term-translation (VI baseline
compared with pre-KSES input). Fixes are test-only: use the real Polylang locale
string catalog on switching, edit CTA fixtures in VI and verify exact VI URL
before/after EN rendering; bind global database object before the link test
closure; snapshot actual raw VI fields plus SEO before translation. Core KSES
was independently checked and strips `<p>` while retaining `<strong>` for the
fixture. All three PHP files linted; rerun the full matrix on the Docker host.
CTA diagnosis is based on source inspection and still needs runtime confirmation.

### Next full matrix (18/12/2026)

Both theme variants passed worker fixtures, guest HTTP, all prior successful suites
and link-sync. Child chrome passed; parent chrome failed six dependent CTA
checks after successive VI edits, and both term suites stopped at stale-source
rejection. Total 25/28 legacy suite executions passed. Core review found
Flatsome parent declares theme mods in wpml-config.xml and Polylang preserves
old EN string values when source options change; Trans now scopes an original
CTA source read (temporarily suspends only the loaded PLL string catalogue,
restores it in finally) and maps/preserves the current VI destination rather
than returning a historical EN option. Intentional independent Polylang EN CTA
URL strings are superseded by Trans source mapping while Trans is active; no
options or translation catalogues are rewritten by this path. Standalone
`php tests/cta-source-runner.php` passed 11 checks; real integration still pending.
Both stale-term tests incorrectly called `run(id)` for a pending row, which
is reserved for direct_pending. Test now verifies that the direct path does
not claim queued work, verifies it is next and the worker enabled, calls
`run()` and requires failed/source_or_target_changed and unchanged target.
PHP lint and diff checks pass; full Docker-host rerun needed.

### Final isolated Docker acceptance — PASS (18/12/2026)

User-run output of `TRANS_PHASE6_COLLECT=1 bash tests/production/run.sh all`
reports `Matrix exit status: parent=0 child=0`. All 14 legacy suites on
both Flatsome parent and generated minimal child passed (28/28 suite executions),
as did all dedicated setup, migration, worker crash/recovery, concurrency,
direct request, pause/resume, idle CLI and HTTP health fixtures. The CTA source
mapping regression passed on both themes; link-sync passed both; term tests
confirmed unchanged VI data, preserved linked EN target and stale-job rejection
(`failed` / `source_or_target_changed`). Both API runs passed the public EN
HTTP 200 / anonymous draft HTTP 404 controls and API02 cold/warm cache assertions.

The isolated mocked integration gate is complete for this code snapshot. This is
not a production release approval: real-provider quality and token usage,
production-like independent scheduler/hosting, actual site-specific theme
customizations, guest browser/SEO/mobile rendering, load measurements and
backup/restore/pilot deployment remain separate staging gates as listed above.
The agent reviewed the supplied Docker host log rather than independently
executing Docker; no production database or runtime change was made to record
this result.

### Phase 7 regression

The matrix now runs the offline `translation-context-runner.php` on the same PHP 8.3 container before WordPress installation, and `api02-runner.php` checks the actual worker's read-only Rank Math context and keyword suggestion. These use fake HTTP responses, not a paid provider. A fresh parent/child matrix and a separately authorized real-provider linguistic comparison are required to validate Phase 7. The previous Phase 6 acceptance result remains historical.

**Phase 7 host acceptance (18/12/2026): PASS.** The supplied log for the
0.5.2 snapshot reports `Matrix exit status: parent=0 child=0`, all 28/28 WordPress
integration suite executions and both offline context suite executions passed
(30/30 total suite executions). Both variants verified the new API02 Rank Math
context/keyword suggestion assertions. This is mocked acceptance, not evidence of
real-provider translation quality or general production readiness. Real-provider
comparison and staging/pilot gates remain pending. Recorded from the user-run log.
