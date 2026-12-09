---
title: Firewall Rules - Reports on the API
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, reports, aptoweb, plans]
category: plans
---

# Firewall Rules: Reports on the API

Part of [Firewall Rules From the API](firewall-rules-from-api.md) (slice 5). The AptoWeb API (Slim 4, PHP 8.4,
Doctrine DBAL on MySQL, jobs through `jobby:run`) receives [the plugin's reports](firewall-rules-reports-plugin.md),
keeps them, works out the figures once a day, and serves them to [the Ops dashboard](firewall-rules-ops-dashboard.md).
Built in the AptoWeb-Api repo; this page is the design. That repo's `docs/firewall-rules.md` ("Reports") is the
authority for the routes, tables and limits as built. The exact answers to Ops are defined here, under Answers.

Every figure supports a decision.

## Receiving

Two routes in `GroupFirewallRules`:
- `POST /api/apto/v1/firewall-reports/day` (handler `Requests\FirewallRules\DayReport`);
- `POST /api/apto/v1/firewall-reports/false-positive` (handler `Requests\FirewallRules\FalsePositive`).

Both:
- **Have no authentication.** The API has no per-site identity, and a token in a free plugin would be public. Some
  reports will be fake; the figures are built to resist that (below).
- **Refuse oversized bodies before parsing:** over 256 KB is a `413`.
- **Validate strictly, or answer `400`:** the exact format 1 shapes from the plugin design, the enums (actions, levels,
  change kinds), the row limits, a `date` from 8 days ago to tomorrow (UTC, which covers sites' time zones), and a
  false positive's `at` from 31 days ago to a day ahead and its `id` of 16 to 32 lowercase hex characters.
- **Record the sender's network,** `network`: an HMAC-SHA256, keyed by a server secret (`FIREWALL_REPORTS_SALT`), of
  the `CF-Connecting-IP` address's /24 (IPv4) or /48 (IPv6). Only Cloudflare can reach the app
  (`ORIGIN_ALLOWED_IPS`), so that header is Cloudflare's. It's a web server's address, not a visitor's, and it's
  never stored in the clear: these routes are added to `tracking.exclude_paths`, so `rt_requests` doesn't keep it
  either.
- **Keep to daily allowances, or answer `429`:** per UTC day of arrival, each sender network may store 250,000
  day-report rows and 500 false positives, and all networks together 5,000,000 rows and 20,000 false positives. A
  resend of a day doesn't count its own rows. The plugin retries a `429` hourly, so a real report is late,
  not lost, unless the allowances stay full past its 7 days of day reports or 20 queued false positives.
- **Answer `200 {"accepted": true}`** once stored.

The allowances bound what made-up installs can store: a real report is at most a few hundred rows, and the figures
count networks anyway. A Cloudflare rate-limiting rule (required, not yet confirmed as set up) on `/api/apto/v1/firewall-reports/` and its
`/api/v1/firewall-reports/` alias (60 requests a minute per IP) also caps each sender's requests. A real site sends at
most 27 requests an hour: 7 day reports and 20 queued false positives.

**Day report:** in one transaction, that install's rows for that date are replaced, and its receipt for that date is
written. A resend gives the same rows.

**False-positive report:** kept by `(install, id)`; a resend is ignored.

## Storage

Doctrine migrations, additive, prefix `fw_`.

| Table | Key | Columns | Kept |
|---|---|---|---|
| `fw_receipts` | install, date | network, received_at, stored_rows, plugin, php, wp, enabled, rule_schema, sequence, source, self_test, kill_switch, places_truncated | 35 days |
| `fw_rule_days` | install, date, rule, action, level | hits | 35 days |
| `fw_place_days` | install, date, rule, action, place_hash | path, param, requests, trusted, attack | 35 days |
| `fw_changes` | install, id | date, network, rule, change_kind, action, path, param | 2 years |
| `fw_false_positives` | install, id | at, network, received_at, plugin, sequence, rule, change_kind, action, path, param, requests30d, trusted30d | 2 years |

`place_hash` is the SHA-1 of `path` and `param`. `change` and `schema` are reserved words in MySQL, hence
`change_kind` and `rule_schema`. `stored_rows` and the false positives' `received_at` count the daily allowances.
Cleanup runs in the existing `app-cleanup` job.

## Processing

One job, `firewall-reports-rollup`, once a day at 03:30 UTC through jobby. It rebuilds:
- the daily tables for the last 14 dates, wider than the 8 days the routes accept, so a late day report is counted
  even after a missed run;
- the 30-day tables whole.

Each rebuild is a delete and insert, so a run can repeat safely. Daily rows are for trends. Anything counted in
distinct networks is worked out over the whole 30 days from the raw tables, never by adding daily figures.

**Trusted** for Log hits comes from the counters, which carry the visitor level but not silentCAPTCHA: an `author`,
`editor` or `admin` hit. For Block and Offense places it's the plugin's `trusted` count.

### `fw_fleet_days`: per date

installs and networks that reported; installs by plugin version, by `schema:sequence`, bundled, self-test failed,
firewall off and kill switch on; hits by action. All by the date reported, except `schema:sequence`, which is by the
UTC date the report arrived, so a new rule set shows from the day sites had it.

### `fw_rule_days_total`: per date and rule

hits by action, Log hits from author and above, and place requests, trusted and attack. For the trend lines.

### `fw_rule_30d`: per rule

| Column | Meaning |
|---|---|
| networks_hit, installs_hit | where it hit at all |
| networks_acted | where it blocked or added an offense |
| networks_log_only | where it hit, only ever as Log |
| networks_trusted | where it hit a trusted visitor (author and above in the counters, or a trusted place) |
| networks_attack | where it blocked attacks (place `attack`) |
| networks_relaxing | where an admin allowed it somewhere, or moved it to Log or Off |
| networks_fp | where an admin reported it as a false positive |
| networks_pushback | where it acted and an admin relaxed or reported it, counted once |
| hits_block, hits_offense, hits_log, hits_trusted | totals |

### `fw_places_30d`: per rule, path and parameter

networks, networks_trusted, requests, trusted, attack, networks_relaxing (allows made on that place), networks_fp.
Only places that 2 or more networks hit, allowed or reported are kept: a place on one site says nothing about
WordPress in general.

## What the figures answer

Computed by the Ops pages from the rows above, with each threshold a named constant in Ops.

| Figure | Used to decide |
|---|---|
| **Pushback rate:** `networks_pushback / networks_acted` | which Block and Offense rules to look at first |
| **Trusted networks** | whether a rule is hurting real users |
| **Exclusion candidates:** places with trusted hits on 5+ networks, or allows or reports from 3+ networks | adding a shipped exclude for that path and parameter |
| **Promotion candidates:** rules with `networks_log_only` of 100+ and no trusted networks | moving a Log rule to Offense or Block, after the corpus checks |
| **Attack networks** | not removing a rule that's doing its job |
| **Fleet** | whether publishes arrive, and when a schema can retire |

A person makes every decision, and every change goes through the publish checks. Nothing here changes a rule.

Install counts and hit totals are what sites say about themselves. Ops labels them so, and no decision rests on them.

## Resisting fake reports

- Every figure a decision rests on counts **networks**, so one server inventing a thousand installs counts once.
- Places on a single network never reach `fw_places_30d`.
- The daily allowances bound what all senders together can store; the rate limit and body limit cap each request
  and sender.
- A person reviews every candidate, and the publish checks still run.

## Read endpoints for Ops

A new route group under `/api/apto/v1/firewall-ops`, with its own bearer token (`APTO_FIREWALL_OPS_TOKEN`, through a
`BearerTokenValidator` subclass), so Ops' firewall system doesn't share the Malai dashboard's token. Every answer is
bounded.

| Endpoint | Returns |
|---|---|
| `GET /summary?days=90` | `fw_fleet_days` rows (at most 365), and each `schema:sequence` with the first date sites reported it, which marks when a publish arrived |
| `GET /rules` | one row per rule in the current set that sites reported: `fw_rule_30d`, plus its name, family and default action |
| `GET /rules/{id}?days=90` | that rule's `fw_rule_30d` row, its `fw_rule_days_total` rows, its 100 places with most networks, and its latest 100 changes and false positives; `404` for a rule neither in the current set nor reported in those days |
| `GET /places?page=1` | `fw_places_30d` by networks, 100 a page |
| `GET /false-positives?days=30` | newest first, at most 500 |

### Answers (exact)

JSON, camelCase. `network` is shown as the first 12 hex characters of the stored hash. Dates are `YYYY-MM-DD`; times
are ISO 8601 UTC. On `GET /rules/{id}`, a rule no longer in the current set has `name`, `family` and `action` null.

```jsonc
// GET /summary?days=90
{ "generatedAt": "2026-12-11T03:31:00Z",
  "days": [ { "date": "2026-12-10", "installs": 1200, "networks": 950,
              "plugins": { "22.6.0": 1100 }, "ruleSets": { "1:12": 900 },
              "bundled": 10, "selfTestFailed": 2, "firewallOff": 30, "killSwitch": 0,
              "hits": { "block": 1000, "offense": 200, "log": 9000 } } ],
  "ruleSets": [ { "schema": 1, "sequence": 12, "firstSeen": "2026-12-09" } ] }

// GET /rules
{ "generatedAt": "...", "from": "2026-11-11", "to": "2026-12-10",
  "rules": [ { "rule": 942100, "name": "SQL Injection Attack", "family": "sqli",
               "action": "block",
               "networksHit": 400, "installsHit": 520, "networksActed": 380, "networksLogOnly": 0,
               "networksTrusted": 12, "networksAttack": 300,
               "networksRelaxing": 6, "networksFp": 3, "networksPushback": 8,
               "hits": { "block": 5000, "offense": 0, "log": 40, "trusted": 25 } } ] }

// GET /rules/942100?days=90
{ "generatedAt": "...", "rule": { /* as a /rules row */ },
  "days": [ { "date": "2026-12-10",
              "hits": { "block": 160, "offense": 0, "log": 2, "logTrusted": 0 },
              "places": { "requests": 150, "trusted": 1, "attack": 90 } } ],
  "places": [ /* place rows, at most 100 */ ],
  "changes": [ { "date": "2026-12-10", "network": "a1b2c3d4e5f6", "change": "allow_param", "action": null,
                 "path": "/wp-admin/post.php", "param": "content" } ],
  "falsePositives": [ /* as /false-positives rows, at most 100 */ ] }

// a place row
{ "rule": 942100, "path": "/wp-admin/post.php", "param": "content", "networks": 14, "networksTrusted": 9,
  "requests": 230, "trusted": 120, "attack": 3, "networksRelaxing": 4, "networksFp": 2 }

// GET /places?page=1
{ "generatedAt": "...", "page": 1, "pages": 7, "places": [ /* place rows */ ] }

// GET /false-positives?days=30
{ "generatedAt": "...",
  "reports": [ { "at": "2026-12-10T14:03:00Z", "network": "a1b2c3d4e5f6", "plugin": "22.6.0", "sequence": 12,
                 "rule": 942100, "change": "allow_param", "action": null,
                 "path": "/wp-admin/admin-ajax.php?action=wpforms_submit", "param": "wpforms",
                 "requests30d": 14, "trusted30d": 12 } ] }
```

## Tests

- Validation: each refused shape and size, and a date outside the window.
- Resend: the same day report twice leaves the same rows; the same false positive twice is stored once.
- Rollup: a fixture of installs over three networks gives the expected figures; one network reporting on 30 days
  counts once; a network both relaxing and reporting counts once in pushback; a place on one network is dropped; a
  thousand installs on one network count as one network; a day report arriving 7 days late is counted.
- Retention: the cleanup removes only expired rows.
- Route matrix (`tests/fixtures/route-behaviour-matrix.php`) gains the new routes; the ops routes refuse a missing or
  wrong token.

These are built; the API's `docs/firewall-rules.md` lists the test files.

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-reports-plugin]]
- [[firewall-rules-ops-dashboard]]
