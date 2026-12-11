---
title: Firewall Rules - Reports From the Plugin
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, reports, plans]
category: plans
---

# Firewall Rules: Reports From the Plugin

Part of [Firewall Rules From the API](firewall-rules-from-api.md) (slice 4). Reports go to the AptoWeb API at
`api.orlesecurity.com`, the same API the rule set comes from. What the API does with them is
[Reports on the API](firewall-rules-reports-api.md).

## What the reports are for

Every field below is there because one of these questions needs it. Nothing is sent "in case".

| Question | Needs |
|---|---|
| Which rules get in the way of real people? | trusted hits per rule and place; site admins' changes and false-positive reports |
| Which places need a shipped exclusion? | the same rule, WordPress path and parameter across many sites |
| Which Log rules are safe to promote? | Log hits by visitor level, per rule, across sites |
| Do the rules stop attacks? | Block and Offense hits on anonymous visitors from IPs that already have offenses |
| Did a rule change help? | hits per rule per day, and each site's rule set sequence |
| Is the fleet healthy, and can a schema be retired? | plugin version, schema, sequence, download or bundled, self-test result |

**Trusted** means a logged-in `author`, `editor` or `admin`, or a visitor who passed silentCAPTCHA and whose IP has no
offenses. These are the people a false positive hurts.

## Two reports

| Report | Sent when | Consent |
|---|---|---|
| **Day report**: one day of hits and changes | each day, for sites that switch it on | its own setting, Firewall Rule Reports (`fw_rules_reports`, in the firewall section beside the master switch), off by default for every site, Pro included. The existing `shield/can_send_telemetry` filter can stop day reports, but never send them while the setting is off. WordPress.org's guideline 7 requires opt-in before a free plugin sends usage data. It doesn't follow Shield's general usage-data setting, so an admin can share one without the other |
| **False-positive report**: one change the admin ticked as a false positive | on the next hourly run after the tick | the tick itself, for that one change, whatever the setting |

They're separate because they have different consent and different lives: a day report replaces the day it covers;
a false-positive report must never be lost or replaced.

## Day reports

### When

- From the hourly cron, on the main site only, after the rule set download (`FirewallRulesCon::runHourlyCron`). Also
  while the firewall rules are off: the report says so (`site.enabled`), with any changes made.
- A day is a whole day in the site's time zone, as the event counters are compacted: from its midnight to the next
  (not 24 hours on, which differs when the clocks change at midnight). A day is sent once it has ended.
- `fw_rules_state.reports_sent_to` is the last day sent. On the first run it's set to yesterday, and nothing older is
  sent.
- Each run sends the days after `reports_sent_to` up to yesterday, **one request per day**, oldest first, and at most
  the last 7 days. After a longer break, older days are skipped.
- After each day:
  - `200`: `reports_sent_to` moves to that day.
  - `400` or `413`: the API refused the report. That won't change by retrying, so `reports_sent_to` moves on. The API
    counts refusals; the site keeps no record of them.
  - anything else, such as the API's `429` once its daily allowance is used up, or a database read that failed:
    stop, and try from that day on the next hourly run. A day is never sent from part of its rows.
- Without consent, `reports_sent_to` moves to today without sending. A site that opts in part way through a day never
  sends that day; its first report is the next whole day. Switching Firewall Rule Reports on also sets
  `reports_sent_to` to today, in the same save, so this holds even when no cron ran between midnight and the switch.

### Payload, format 1 (exact)

`POST https://api.orlesecurity.com/api/apto/v1/firewall-reports/day`, JSON, `User-Agent: Shield/<version>`, timeout 15
seconds, no redirects.

```json
{
  "format": 1,
  "install": "3f1c2a9e-0d4b-4b8e-9a51-2c7d9b0e6f13",
  "date": "2026-12-10",
  "site": {
    "plugin": "22.6.0", "php": "8.3", "wp": "6.9",
    "enabled": true, "schema": 1, "sequence": 12, "source": "download", "selfTest": true, "killSwitch": false
  },
  "rules": [
    { "rule": 942100, "action": "block", "level": "anon", "hits": 12 }
  ],
  "places": [
    { "rule": 942100, "action": "block", "path": "/wp-admin/admin-ajax.php?action=wpforms_submit",
      "param": "wpforms", "requests": 4, "trusted": 1, "attack": 2 }
  ],
  "placesTruncated": false,
  "changes": [
    { "id": 81234, "rule": 942100, "change": "allow_param",
      "path": "/wp-admin/admin-ajax.php?action=wpforms_submit", "param": "wpforms", "action": null }
  ]
}
```

| Field | Source | Notes |
|---|---|---|
| `install` | `InstallationID` | Shield's random per-install UUID. A cloned site gets a new one |
| `date` | the day reported | |
| `site` | the firewall state at send time | The API counts its rule set on the UTC day the report arrived, so a new set shows from the day sites had it, and the rest on `date` |
| `rules` | the `fwr:` event counters for that day | every rule, action and visitor level with hits. Counts rule hits, not requests |
| `places` | `firewall_block` and `firewall_offense` rows for that day, grouped by rule, action, reduced path and parameter | `requests`: rows. `trusted`: rows from trusted visitors. `attack`: rows from anonymous visitors whose IP already had offenses. These are the strongest rule of each blocked request, as logged |
| `placesTruncated` | | true when places were left out (below) |
| `changes` | `firewall_rule_changed` rows for that day, except `none` and legacy allows (rule 0) | `id` is the activity-log row ID. `change` is `allow_param`, `allow_page`, `allow_removed`, `action` or `action_reset`; `action` is the new action for `action`, else null. `path` and `param` are where the change was made from, whatever its scope. Whether it was ticked as a false positive isn't repeated here: that's the false-positive report's job |

`trusted` and `attack` are worked out on the site, where each row's visitor level, silentCAPTCHA state and IP standing
are still together. The API never needs the separate parts.

**Choosing places,** after grouping by the reduced path and parameter: places with any trusted row first, then by
requests, at most 200. A scanner hitting thousands of paths can't push out the one place where a real user was
blocked.

**Limits** the plugin keeps to, and the API enforces: 3,000 rule rows, 200 places, 100 changes. The API also refuses
a body over 256 KB. The plugin doesn't measure it: a real report is far smaller, but one at every limit with long
names can pass it, and is then refused with a `413` and that day skipped.

### What's sent of paths and parameter names

Paths can hold usernames, tokens, order keys and page slugs, so only WordPress's own entry points are sent as they are:

| Request | Sent as |
|---|---|
| `wp-login.php`, `xmlrpc.php`, `wp-comments-post.php`, `wp-cron.php`, and any `/wp-admin/<script>.php`, `/wp-admin/network/<script>.php` or `/wp-admin/user/<script>.php` | the path |
| `admin-ajax.php` and `admin-post.php` | the path with `?action=<action>`, the action reduced as a name below |
| REST, WordPress's own namespaces (exactly `wp/v2` and `oembed/1.0`) | the namespace, the resource reduced as a name, and each later segment as `{n}` when it's a normalised number, else `{x}`: `/wp-json/wp/v2/posts/{n}`, `/wp-json/wp/v2/users/{x}` |
| REST, any other namespace | `/wp-json/<first segment>/{route}`, such as `/wp-json/wc/{route}` for `/wp-json/wc/store/v1/cart`. Where a namespace ends and a route begins isn't in the path, so only the first segment is sent |
| Anything else (pages, posts, archives, front-end forms) | `{page}` |

Names (AJAX actions, REST resources, parameter names) are kept when each `.`-separated part is a plain identifier
(letters, digits, `_` and `-`, at most 40 characters, and no 16 or more hex digits in a row once `-` and `_` are taken
out, which catches UUIDs); a part that's a number becomes `{n}`, as it can be an ID or part of an IP address used as
a key; any other part becomes `{x}`. A name over 100 characters once reduced is `{x}` whole, and a
WordPress REST path over 200 characters keeps only its resource (`/wp-json/wp/v2/posts/{route}`). That keeps every
value inside the API's limits and 200 places well inside the size limit. Parameter names are top-level argument names, or a JSON body field's path (`json.post.title`), as
allows use them. A match outside the arguments (a header) is sent with an empty `param`.

A place on `{page}` still says which rule and parameter trouble real users, which is what a shipped exclusion on every
path needs (WooCommerce's password fields are one).

**Never sent:** parameter values, matched text, visitor IPs, user names or IDs, the site's URL, page slugs, cookies or
headers. A parameter name a visitor chose can still survive reduction (see Known and accepted).

### Reading the data

All on the cron, once a day per site, never on a visitor's request.
- Counters: one grouped query on `events` for the day.
- Places: `LogRows::read()` takes the row IDs from `at_logs` (`event_slug` in the two events, `created_at` in the
  day), then their `at_meta` (`rule_id`, `action`, `path`, `arg`, `visitor`, `captcha` and `standing`) in batches of
  1,000. A failed query stops the day's send. It uses 22.5.2's log indexes. If a day has
  over 50,000 such rows, only the newest 50,000 are read and `placesTruncated` is set. The rows are reduced and
  grouped in PHP.
- Changes: `firewall_rule_changed` rows for the day.

## False-positive reports

When an admin ticks "Tell the Shield team this was a false positive" in the fix drawer, `FirewallRuleChange` adds the
report to `fw_rules_state.fp_pending`, a list capped at 20 (the oldest dropped first). Nothing depends on the activity
log write succeeding.

`POST https://api.orlesecurity.com/api/apto/v1/firewall-reports/false-positive`:

```json
{
  "format": 1,
  "install": "3f1c2a9e-0d4b-4b8e-9a51-2c7d9b0e6f13",
  "plugin": "22.6.0",
  "sequence": 12,
  "report": {
    "id": "b7e2c4d1a9f04e3c", "at": "2026-12-10T14:03:00Z",
    "rule": 942100, "change": "allow_param", "action": null,
    "path": "/wp-admin/admin-ajax.php?action=wpforms_submit", "param": "wpforms",
    "requests30d": 14, "trusted30d": 12
  }
}
```

- `id` is random, made at the tick, so a resend is recognised.
- `change` is what the admin did, including `none` when they only reported it.
- `requests30d` and `trusted30d` are that place's rows in the 30 days before, so a report stands on its own.
- The hourly cron sends each pending report, one request each. A `200`, `400` or `413` removes it; anything else leaves
  it for the next run.

For sites that also send day reports, the same change arrives in that day's `changes` too, as a change. The figures
count it as a change from there, and as a false positive from here.

## Kept out of ShieldNET telemetry

`PluginTelemetry` sends options to ShieldNET unless they're marked `sensitive` or `tracking_exclude`. `fw_rules_state`
(which holds the compiled file's token and path), `fw_rule_overrides` and `fw_rule_allows` are marked
`tracking_exclude`. The `fwr:` counter keys are filtered from its event stats.

## What the opt-in says

The Firewall Rule Reports setting says what's sent: a daily summary of the rules that matched, how often, and the
page and parameter names they matched on; never the matched text, nor anything about visitors. Its "see the exact
data" link is the usage-data setting's (`PluginDumpTelemetry`), with `report=firewall_rules`, and shows yesterday's
day report. The readme has no section on external services yet (none for ShieldNET either). It needs one before
release, covering these reports and the rule download, which is on by default.

## Known and accepted

- The sender stores `fw_rules_state` the way every Shield cron stores options: from this request's copy. An admin
  saving settings in the seconds while a report is in flight can have that save undone, as with the rule set
  download. Not worth a different write path.
- A parameter name built from a word a visitor chose, such as a JSON body keyed by username, is sent when that word is
  a plain identifier. Plugins rarely key fields by visitor data, and keeping only names on a list of known ones would
  lose the plugin field names that make a report useful.
- An admin who switches reports on from WP-CLI before the option was ever saved, and whose first cron runs after a
  whole day has passed, loses that day's report: the change from no value isn't seen, so today isn't passed over
  and the first run starts from yesterday. One day, once.
- The reports setting transfers in imports and sync, as the usage-data setting does. An admin can leave it out of a
  sync profile.

## How it's built

- `Firewall\Rules\Reports\DayReport`: builds one day's payload.
- `Firewall\Rules\Reports\Reduce`: the path and name rules above.
- `Firewall\Rules\Reports\Sender`: sends due days and pending false-positive reports, and keeps the state.
- Called from `FirewallRulesCon::runHourlyCron`.

## Tests

- Unit (`ReportsTest`): reduction: entry points kept; front-end paths become `{page}`; other REST namespaces
  become `{route}`; tokens, emails and hex runs in actions and parameter names become `{x}`.
- Unit (`ReportsTest`): place selection keeps one trusted place over many anonymous ones; places that reduce to the
  same key are merged before the limit.
- Unit (`ReportsTest`): day selection: first run, a gap of over a week, a refused day, a failed day, no consent, and
  the day of opting in.
- Unit (`ReportsTest`): false-positive reports stay queued until the API accepts or refuses them; the 21st drops the
  oldest.
- Integration (`PluginTelemetryIntegrationTest`): neither telemetry payload part contains firewall state, settings or
  `fwr:` keys.
- Integration (`FirewallRulesDayReportIntegrationTest`): a day with a block, a Log hit and a change builds the
  expected payload (`DayReport::build()`; nothing is posted).

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-reports-api]]
- [[firewall-rules-hit-data]]
