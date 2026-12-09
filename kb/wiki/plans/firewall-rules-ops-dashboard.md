---
title: Firewall Rules - Ops Dashboard
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, reports, fernleaf-ops, plans]
category: plans
---

# Firewall Rules: Ops Dashboard

Part of [Firewall Rules From the API](firewall-rules-from-api.md). A new "Firewall" system in Fernleaf Ops (Cloudflare
Worker, vanilla TypeScript, Tabler CSS, Chart.js through the UI kit), reading
[the API's figures](firewall-rules-reports-api.md). Built in the Fernleaf-Ops repo, following its AGENTS.md and
`docs/ui.md`; that repo's `docs/firewall.md` is the authority for what is built. Ops deploys only its `main` branch,
and always reads the live API.

Its job is to tell us which rules to change and whether a change worked. Every view ends in a decision we act on
through the API's rule metadata and publish step.

## Module

As every Ops system:
- `src/worker/firewall.ts`: routes `/api/firewall/*` to the API's `/api/apto/v1/firewall-ops/*` with `upstream()`,
  bearer `APTO_FIREWALL_OPS_TOKEN` (a new Worker secret), no redirects, 10 second timeout.
- `src/shared/firewall.ts`: strict parsers for each answer; anything unexpected fails closed.
- `src/client/firewall/`: `mount()`, lazy-loaded, with the views below as tabs. Ratios and thresholds are pure
  functions here (thresholds as named constants in `thresholds.ts`), tested under `test/client/`.
- `docs/firewall.md` (contract), an AGENTS.md section, README setup for the secret, and a CHANGELOG entry.
- Ops only reads. Changing a rule stays in the API's metadata and publish command, where the checks run.
- Refresh, freshness and "unavailable" follow Ops' shared resource behaviour (`docs/ui.md`), which keeps the last good
  data on screen when a refresh fails.

## Views

### 1. Overview: is the fleet healthy and are reports arriving?

- Tiles, in a strip above every tab: for the last whole day (two days before the latest rollup), networks reporting,
  the newest rule set's share of those reported, self-test failures, installs with the firewall off.
- Line chart: networks and installs reporting per day, 90 days. Installs are labelled as reported by sites.
- Stacked bars: hits per day by action.
- Each rule set is marked on the charts on the first day sites reported it.
- A table of plugin versions and `schema:sequence` in use, which tells us when a schema can retire.

### 2. Rules: which rules need a look?

One row per rule, from `/rules`:

| Column | From |
|---|---|
| Rule: name, ID, family, our default action | `/rules` |
| Networks where it acted | `networks_acted` |
| Pushback rate | `networks_pushback / networks_acted` |
| Trusted networks | `networks_trusted` |
| False-positive networks | `networks_fp` |
| Attack networks | `networks_attack` |

- Sorted by pushback rate.
- Two filters: **Needs a look** (pushback or trusted networks over their thresholds) and **Promotion candidates**
  (Log rules over the promotion threshold with no trusted networks).
- Clicking a rule opens its detail.

### 3. Rule detail: what exactly is wrong, and what's the fix?

- Hits per day by action, and trusted hits, 90 days, with rule sets marked. After we change the rule, this shows
  whether trusted hits drop and attack hits stay.
- Its places: path, parameter, networks, trusted networks, allows and reports. Exclusion candidates are marked.
  - Where the path and parameter are exact (no `{page}`, `{route}` or `{x}` in the path, and a named parameter with
    no `{x}` or `{n}`), the row shows the
    `excludes` entry to add to the API's metadata, ready to copy.
  - Otherwise it says why it can't be one exclusion (for example "front-end page: exclude the parameter on every path,
    or narrow the rule's audience").
- Its latest changes and false-positive reports from sites.

### 4. Places: which shipped exclusions are we missing?

`/places`, across all rules, by networks, paged, with the same candidate mark and copyable entry.

### 5. False positives: what are site admins telling us?

The false-positive reports, newest first, grouped by rule and place when the same place repeats, with what the admin
did (allowed, Log, Off, or only reported) and the counts they sent.

## Tests

- Parsers: each endpoint's shape, and a refused shape fails closed.
- Pure functions: pushback rate, both filters at their thresholds, and when an exclusion entry is offered.
- Worker: the routes send the bearer token, refuse redirects, and fail closed on an upstream error (Miniflare harness
  with `MockAgent`, as for AptoWeb).

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-reports-api]]
