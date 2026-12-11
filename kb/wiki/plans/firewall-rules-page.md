---
title: Firewall Rules - The Firewall Rules Page
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, ui, plans]
category: plans
---

# Firewall Rules: The Firewall Rules Page

Part of [Firewall Rules From the API](firewall-rules-from-api.md) (slice 3). Data comes from
[Hit Data on the Site](firewall-rules-hit-data.md). Fixing a single block is
[Fix From the Activity Log](firewall-rules-fix-from-log.md), and this page opens the same drawer.

Built to the concept Paul approved on 8 December 2026.

## What a site owner must be able to do

1. See that the firewall is on, which rule set it runs and when it last updated.
2. Scroll and search every rule, and see for each one what it's doing now and how often it hits.
3. Change a rule's response, and put it back to our default.
4. See what's being blocked, grouped so one noisy rule on one form shows as one line, and fix it in one step.
5. See and remove every allow.

## Where it lives

- A page of its own in the Configure area, registered in `PluginNavs` like Rules Manager's page
  (`PageFirewallRules`, route `rules/firewall`).
- The Configure Firewall panel keeps the master switch (`fw_rules_enabled`) and gains a "Manage firewall rules" link
  (`ConfigureZoneDiagnosisBuilder::buildGoalLinks()`). The switch's own description links to the page too.

## The page

### Header

One compact status card: a title, one line of status, a Settings button, and a row of four numbers along its foot.

- **Status:** "Firewall rules are on", or off; when the rules were published and last checked for updates; and only
  when true:
  - "Rule updates can't be checked on this host" (self-test failed);
  - "Blocking is paused by Shield's team" (kill switch on);
  - "Using the built-in rules" when no download has verified yet.
- **Reports:** whether reports to the Shield team are on, and that false positives you report are sent either way.
- **Settings** opens the Configure drawer on this page with the two firewall rules switches, Firewall Rules
  (`fw_rules_enabled`) and Firewall Rule Reports (`fw_rules_reports`). Saving reloads the page, as on the scans page.
- **Last 7 days**, one row of numbers in the card's foot: requests blocked, requests given an offense and requests
  logged (from the event stats, one per request), and rules that hit (from the counters).
- The page and its tables use the full width, as the activity log does.

### Tab 1: Rules

A table of every detection rule in the set this site holds (downloaded or bundled), Off rules included.

| Column | Content |
|---|---|
| Rule | Name, then ID and family as small text. A Pro badge on Pro rules |
| Response | A select: Block, Offense, Log, Off. When it differs from our default: "Our default: Block" and a "Use default" link |
| Hits (7 days) | Times the rule matched, with the split by response on hover. A request that matches three rules counts once for each. Zero shows as a dash |
| Last hit | Relative time, from the counters |

The column is "Response", not "Action": it's what the firewall does when the rule matches. The code keeps `action`.

Wherever a rule's ID shows, it reads as an ID: the line under a rule's name starts "Rule ID `920350`", with the ID in
code markup (`Labels::ruleLine()`), and a sentence that names a rule puts its ID in code markup (`Labels::ruleCode()`).

- Search over name, ID and family. Filters: family, response, "Has hits".
- Sorted by hits, most first, so the rules doing something come to the top.
- On plans without `firewall_rules_pro`, Pro rules show their badge and a disabled select.
- The action shown is the one in force: when the master switch is off every row says so, and with the kill switch on
  Block and Offense rows say "Log (paused)".
- Every family stays, Java and Node.js included: their rules are in the quiet set (near-zero false positives on
  431k real requests), and they catch Log4Shell and other probes that hit WordPress sites too.
- Clicking a rule opens its drawer:
  - hits per day for 30 days by action (Shield's bundled chart.js line chart, as the dashboard uses);
  - its blocked places (from Tab 2's data, this rule only; places are recorded for the strongest rule of each
    request), each with the fix actions;
  - its allows, each with Remove.

Changing the select saves straight away (security admin and nonce, as every Shield action), writes
`firewall_rule_changed` and shows a toast. The option save recompiles the set through the existing
`pre_options_store` hook.

### Tab 2: Blocked requests

The triage view. Block and Offense events for the last 30 days, grouped by rule, path and parameter:

| Column | Content |
|---|---|
| What | Rule name and ID |
| Where | The place, named as the fix drawer names it, and the parameter: `wpforms_submit`, with "AJAX action · wpforms" underneath. A page shows only its parameter underneath |
| Who | Requests by visitor level (12 anonymous, 2 author) and how many had passed silentCAPTCHA |
| Requests (30 days) | Requests in the period, and last seen |
| | A "Fix" button that opens the fix drawer for that group |

Sorted with groups that include logged-in or silentCAPTCHA-passing visitors first, then by count. Those are the ones
most likely to be false positives. Groups from IPs that already have offenses sort last.

`firewall_block` rows from before the upgrade have no rule ID, and are left out.

### Tab 3: Whitelist

The UI calls allows the whitelist ("Whitelist", "Whitelisted"), as admins know the word; the code and options keep
`allow`. Every allow: the rule, the place, the parameter (or "Every parameter"), when and by whom, and Remove. Remove writes
`firewall_rule_changed` (`allow_removed`).

Allows carried over from the old firewall's whitelisted parameters (`page_params_whitelist`) apply to every rule. They
show as "Every rule", "From your old firewall's whitelisted parameters", and match as the old firewall did: "Every
page" for `*`, otherwise "Pages containing `/path`".

### Reports

Firewall reports have their own setting, Firewall Rule Reports (`fw_rules_reports`), off by default, reached from the
header's Settings button and the Configure Firewall panel. See [Reports From the Plugin](firewall-rules-reports-plugin.md).

### Drawers

The fix drawer can open on top of a rule's drawer, in the same place. The rule's drawer shows to its left as it
was, up to 120px of it, darkened and in the top drawer's shadow, so it reads as behind. This is `OffCanvasService`, so
any drawer opened from another does the same. Clicking the drawer beneath, clicking outside or pressing Escape goes back
to it; the close button closes them all. Where the drawer fills the screen, as on a phone, nothing shows beneath and
Back is the way back.

What shows beneath is a copy of the drawer, taken as it's left: no IDs or data attributes, so no script acts on it, and
charts kept as images. It's inside the drawer, for the drawer's styles, so tests and scripts look for the drawer's own
header and body as its direct children.

## Kept out of the older telemetry

`fw_rules_state`, `fw_rule_overrides` and `fw_rule_allows` are marked `tracking_exclude`, so Shield's older ShieldNET
telemetry doesn't send them.

## How it's built

- Page: `PageFirewallRules` with its Twig template; three tables using `ShieldTableBase` (DataTables, server side),
  like the Rules Manager and IP Rules tables.
- One table action, `FirewallRulesTableAction`, with sub-actions `rules`, `blocked` and `allows` for the table data.
- One change action, `FirewallRuleChange` (security admin), shared with the fix drawer. From this page it takes a
  rule ID and an action (or reset), or an allow to remove; from the drawer, a log row ID and a choice. It checks the
  rule is in the current set and applies the change to `fw_rule_overrides` or `fw_rule_allows`.
- The rule drawer and fix drawer are `OffCanvasBase` subclasses rendered through `OffCanvasService`.
- Counts are read once per table load. Nothing on this page runs on visitors' requests.
- Changes from the page are sent one at a time, as each saves the whole option.

## Known and accepted

- The Blocked requests tab and the drawers read the newest 20,000 Block and Offense rows of the last 30 days. A site
  with more than that loses the oldest places from the tab; their activity log rows keep their Fix buttons.
- Once a place is fixed, its activity log row shows the fix as a badge. Undo is in the rule's drawer and on the Whitelist
  tab, not on the row.
- "Review this rule" on the block page shows for anyone with Shield's base permission. On multisite, that can include
  a subsite administrator who can't open the network admin page.
- With no rule set at all, the header still follows the switch, and the page says no rule set is available. Once
  Shield ships its built-in set, this happens only when that set can't be read. Until then it is every site's
  state (see Status in [Firewall Rules From the API](firewall-rules-from-api.md)).

## Not included

- Editing a rule's audience or pattern. Those are ours to change in the rule set.
- Making allows for every rule (`rule 0`) from the UI. They're too broad; legacy ones can only be removed.
- Exporting hits. The activity log already exports.

## Tests

- Unit (`RuleRowsTest`): the rules table rows reflect overrides, Pro gating, the master switch and the kill switch.
- Unit (`BlockedGroupsTest`): the blocked-requests grouping and sort order.
- Integration (`FirewallRuleChangeIntegrationTest`): a change through `RuleChange`, which the `FirewallRuleChange`
  action calls, writes the option, the event and a recompiled set, and the next request gets the new action.
- Browser (`firewall-rules.spec.js`, `test:browser`): the page loads, the select saves, the rule drawer opens.

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-hit-data]]
- [[firewall-rules-fix-from-log]]
