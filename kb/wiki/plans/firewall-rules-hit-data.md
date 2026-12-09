---
title: Firewall Rules - Hit Data on the Site
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, activity-log, stats, plans]
category: plans
---

# Firewall Rules: Hit Data on the Site

Part of [Firewall Rules From the API](firewall-rules-from-api.md). This is the data the Firewall Rules page, the
activity-log fix drawer and the reports to the API all read. It defines what the site records about each hit, so the
other designs never record or count the same thing twice.

## The problem

Before this design, a hit was recorded only as an activity-log event:

| Event | Level | Written to the database? |
|---|---|---|
| `firewall_block` | warning | Yes, kept 730 days (it's on the high-value list) |
| `firewall_offense` | warning | Yes, kept 180 days |
| `firewall_hit` (Log) | info | **No.** Info events are only written with `WP_DEBUG` on (`ActivityLogRetentionPolicy::dbWriteLevels()`) |

So on a normal site nothing counts Log hits, and nothing counts the other rules that hit alongside the strongest one.
Neither the page ("how many hits") nor the reports (which Log rules are safe to promote) can work from that.

Writing every Log hit to the activity log isn't the answer. In the evaluation corpus, 2.5% of legitimate requests with
parameters hit a Log rule (534 of 21,597 in a 1-in-20 sample, mostly 943120, 931120, 942550 and 932130). Each activity
log row costs a log row, a request row and about 13 meta rows, and would fill the log with entries nobody acts on.

## Design

Two sources, each with one job.

### 1. Per-rule counters, for every hit

Every rule that hits a request is counted in Shield's existing event-stats table (`events`: `event` varchar(50),
`count`, `created_at`, indexed on `created_at, event`). That table is already written at the end of requests that fire
events, is compacted into daily rows by `ConsolidateAllEvents`, and is read by time range by the reports and charts.

- **Key:** `fwr:<rule id>:<action taken>:<visitor level>`, such as `fwr:942100:block:anon`. At most 25 characters.
  - `action taken` is the action after audience and kill switch: `block`, `offense` or `log`.
  - `visitor level` is the level the request was judged at (`Outcome::$level`). It's only worked out when there are
    hits, as now.
- **What's counted:** every rule in `Outcome::$hits`, not just the strongest, at most 10 rules a request (the
  strongest first). A request adds one to each key once. These are rule hits, not requests: a request that hits three
  rules adds three.
- **When:** at the end of the request, with the other event stats. `FirewallRulesCon` fires
  `StatsWriter::ACTION_ADD` (`shield/event_stats`) with its keys, which `StatsWriter` hooks to `addCounts()`, so they
  share its shutdown commit and its guards (plugin deleting, upgrading, table not ready).
- **Cost:** only requests with a hit pay anything: one multi-row insert for all their keys. `commitEvents()` inserts
  one row per event today, so it gains a multi-row insert, which the other stats then use too.
- **Kept out of ShieldNET telemetry:** `PluginTelemetry` sends `sumAllEvents()`, which would now include hundreds of
  `fwr:` keys. Those keys are filtered out there. They aren't events in `46_events.json`, so nothing else lists them.

Requests are already counted. `firewall_block`, `firewall_offense` and `firewall_hit` are stat events, so each request's
outcome is counted once in the same table, whatever level the activity log keeps.

Daily compaction keeps them per day (in the site's time zone), so "hits per rule per day" is one indexed range read.

### 2. Activity-log events, for Block and Offense only

Block and Offense keep writing their full event as today. They are what a person investigates, and they carry the
place: path, parameter, visitor level, silentCAPTCHA state and IP standing.

One addition to what's stored. `param` holds the argument name, or the engine's raw variable (such as
`REQUEST_HEADERS:User-Agent`) when the match wasn't in an argument, and nothing says which. Allows only work on
arguments, so the fix drawer and the reports need to know. A new `arg` param holds the argument name, or is empty
when the match wasn't in an argument. It's added to the three events' `audit_params`, since the event service only
stores declared params. `param` stays as it is, so the activity-log message, block page and email don't change.

`firewall_hit` stays info level. On a site with `WP_DEBUG` on, its rows show in the activity log as now, but nothing
else reads them.

### 3. Admin changes, as their own event

Every change a site admin makes to a rule writes one new activity-log event, `firewall_rule_changed` (notice level,
normal notice retention of 30 days). Params:

| Param | Value |
|---|---|
| `rule_id` | the rule |
| `change` | `allow_param`, `allow_page`, `allow_removed`, `action`, `action_reset`, or `none` (only reported as a false positive) |
| `path` | the normalised path the change was made from, whatever the change's scope |
| `param` | the argument name it was made from, when there was one |
| `action` | the new action, for `action` |
| `false_positive` | `Y` when the admin ticked "Tell the Shield team this was a false positive", else `N` |

The activity log is where an admin looks to see who changed what. The reports read the same event, so the two can't
disagree.

## Reading the data

| Question | Source | Query |
|---|---|---|
| Requests blocked, given an offense, or logged, over a period | event stats | `firewall_block`, `firewall_offense`, `firewall_hit` sums, the existing reporting query |
| Hits per rule, by action and level, over a period | counters | `SUM(count)` from `events` where `event LIKE 'fwr:%'` and `created_at` in range, grouped by `event`. Uses the `created_at, event` index |
| Hits per rule per day | counters | the same, grouped by day as well |
| Blocks and offenses by rule, path and parameter | activity log | `LogRows::read()`: the row IDs from `at_logs` filtered on `event_slug` and `created_at`, then their `at_meta` by `(log_ref, meta_key)` in batches of 1,000. Both indexes come with 22.5.2's log indexes (`ApplyDeclaredTableIndices`) |
| Admin changes | activity log | `firewall_rule_changed` rows, by `created_at` |

Every read happens on an admin page or the cron, never on a visitor's request.

## Limits, accepted

- Log hits have counts by rule, action and level, but no path or parameter. When a Log rule looks ready to promote,
  its places are checked against the corpus and the recorded WordPress traffic, as every rule change already is.
- Counters follow the event-stats table's retention and compaction. The page shows at most 30 days.
- Activity-log reads are bounded by the log's own retention.
- A blocked request's row names its strongest rule, plus the IDs of up to 5 others. Places are recorded for the
  strongest rule only.

## Tests

Written:
- Unit (`FirewallRulesTest`): the counter keys for an outcome with several hits, including one moved to Log by
  audience.
- Unit (`StatsWriterTest`): added keys are committed with the request's stat events.
- Integration (`PluginTelemetryIntegrationTest`): telemetry leaves out `fwr:` keys and the firewall options (marked
  `tracking_exclude`).

Not yet written:
- a counter key moved to Log by the kill switch;
- `arg` empty, and `param` holding the variable, when the match is in a header;
- a request hitting 12 rules writing 10 keys;
- an integration test that a blocked request writes its counters and one `firewall_block` row, and a Log-only
  request writes only counters.

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-page]]
- [[firewall-rules-reports-plugin]]
