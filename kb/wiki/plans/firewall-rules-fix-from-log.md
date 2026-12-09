---
title: Firewall Rules - Fix From the Activity Log
type: topic
created: 2026-12-07
updated: 2026-12-09
sources: []
tags: [firewall, waf, crs, ui, activity-log, plans]
category: plans
---

# Firewall Rules: Fix From the Activity Log

Part of [Firewall Rules From the API](firewall-rules-from-api.md) (slice 3). It must take one click from "something
was blocked" to "here's why, and here's the fix".

Built with [the Firewall Rules page](firewall-rules-page.md), to the concept Paul approved on 8 December 2026.

## Where the fix starts

1. **The activity log.** Every `firewall_block` and `firewall_offense` row that has a rule ID gets a "Fix" button in
   its message cell. It's in the main activity log and in Investigate's panels, which build their rows from the same
   class (`InvestigationActivityLogTableData` extends `BuildActivityLogTableData`).
2. **The Firewall Rules page.** Each group in "Blocked requests", and each place in a rule's drawer.
3. **The block page.** When the blocked visitor is logged in and can manage Shield, the block page adds "Review this
   rule", linking to the Firewall Rules page with that rule's drawer open. The block page is drawn before the event is
   written, so it links to the rule, not to the log row. Other visitors see the block page as today.

The first two open the fix drawer for one log row (a group opens it for its newest row).

## The fix drawer

The drawer is built on the server from the log row's ID. The browser sends only that ID and the admin's choice, so
what's saved always matches what was logged.

**What happened.** The rule's name and ID, where the request was sent, the parameter, the matched text (the excerpt
already stored, which stays on the site), the visitor level and when.

Where a request was sent is named by its kind, from the normalised path (`Labels::place()`), and the same name is used
everywhere the UI shows a place: "AJAX action `wpforms_submit`", "admin-post action `x`", "REST API route
`/wp/v2/posts/*`", or "page `/product/*/reviews`". A number segment (`{n}`) shows as `*`.

If other rules also matched that request (the row's `others`), the drawer lists them: "Rules 941100 and 942200 also
matched this request. If it's blocked again after this fix, that block will have its own Fix button."

**How often.** "In the last 30 days, this rule matched the same parameter, sent to the same place, in 14 requests:
12 anonymous, 2 author." The same grouped query as the page's Blocked requests tab.

**What to do,** one choice, narrowest first. Each allow names the place in full, as above:

| Choice | What it saves | Shown when |
|---|---|---|
| Whitelist parameter `wpforms` on AJAX action `wpforms_submit` (recommended) | allow `{rule, path, param}` | the match was in an argument (`arg` isn't empty) |
| Whitelist every parameter on AJAX action `wpforms_submit` | allow `{rule, path, page: true}` | always |
| Log only, everywhere | override `rule => log` | always |
| Turn this rule off, everywhere | override `rule => off` | always |
| Leave the rule as it is | nothing | always; only useful with the tick below |

- Both allows are for this rule only, and each says so: the parameter allow still checks every other parameter there,
  and the every-parameter allow covers everything sent there, headers included, while other rules still check it.
- The parameter is the top-level argument, as allows work. When the match was deeper (`wpforms[fields][3]`), the
  choice says it covers `wpforms` and everything in it.
- When the match wasn't in an argument (a header), the first choice isn't shown, and the drawer says where the match
  was.
- If an allow or override already covers this, the drawer says so instead ("Whitelisted on 3 Dec by paul"), with
  an Undo.
- **"Tell the Shield team this was a false positive"**: a checkbox, unticked. Ticked, the report is sent even when the
  site's Firewall Rule Reports setting is off; that click is the consent for that one report. The drawer says in one line what's
  sent: the rule, the WordPress page and parameter names, what you changed, and the counts above. Never the matched
  text or any visitor data. With "Leave the rule as it is", the tick is what makes Apply do anything.

**Apply** calls `FirewallRuleChange` (security admin, nonce), which:
1. checks the log row is a firewall event with a rule ID, and the rule is in the current set;
2. saves the allow or override, built from the log row;
3. writes `firewall_rule_changed`, with the row's path and parameter and `false_positive`;
4. when ticked, adds the report to the false-positive queue (see
   [Reports From the Plugin](firewall-rules-reports-plugin.md));
5. answers with a toast, "Rule updated", or "Reported to the Shield team" for a report alone, and redraws the row.
   A fixed row shows "Whitelisted", "Set to Log" or "Turned off" instead of "Fix"; after a report alone it keeps
   its Fix button.

The set is recompiled inside the option save, so the next request already runs with the change.

## Allows made from the UI

Allows in `fw_rule_allows` gain one optional key, `page: true`, for "this rule doesn't run on this path". Without it,
an allow names one argument.

- **Parameter allows from the UI are literal.** `Compiler::selectorFor()` reads a name wrapped in slashes as a regex;
  that stays for our shipped excludes only. An allow saved from the UI is compiled as an exact name, whatever
  characters it holds.
- **Page allows** are compiled apart, as rule IDs per path (`Compiler::pageAllows()`), and
  `Inspector::rulesFor()` leaves those rules out of the list it hands the engine for a request on that path. That
  covers matches in headers too, which an excluded argument can't, and chained rules are unaffected because the whole
  rule goes.
- Every allow made from the UI stores `at` (timestamp) and `by` (the admin's username) for the Whitelist tab. They don't
  count when comparing allows.
- Legacy allows (carried over from the old firewall) match their name exactly, ignoring case, whatever characters it
  holds, as the old firewall did. Only the rule set's own exclusions read a name in slashes as a regex.
- An allow that isn't one (not an array, or a rule that isn't a whole number) is ignored when compiling, never read as
  rule 0 (every rule). Import only takes options an export can contain, so internal state such as `fw_rules_state`
  can't be imported.

## Building each change

`RuleChange` works out everything a change needs, including the false-positive report's 30-day counts (only that place's
rows are read), before it sets any option, so a change that fails sets nothing. `firewall_rule_changed` is
`audit_multiple`, so a batch of changes keeps a row for each. The action reads its fields with `RequestFields`: an
explicit `rule_action` (`default` to reset) and `false_positive` as `Y` or `N`.

Not enforced, by choice: a Free site's security admin sending a Pro rule's ID by hand can store an override for it.
The compiler drops Pro rules without the capability, so it does nothing unless the site later has Pro, and then it's
the admin's own choice.

## Only security admins

Every change goes through `FirewallRuleChange`, which requires the security admin, as every Shield setting does. A
site without a security admin PIN lets any administrator make the change, as it does for every setting. The Fix
button is shown to anyone who can see the activity log; the drawer explains when the security admin PIN is needed.

## Not included

- Undo history beyond removing an allow or resetting an action. The activity log records each change.
- Fixing `firewall_block` rows from before the upgrade (no rule ID). They have no Fix button.
- Fixing Log hits from the activity log. They're only in the log with `WP_DEBUG` on, and they block nothing.

## Tests

Written:
- Unit (`PlaceStateTest`): an already-allowed place, and one set to Log or Off.
- Unit (`FirewallRulesTest`): a `page` allow drops the rule on that path only; a UI allow for a parameter named
  `/x/` matches only that exact name.
- Integration (`FirewallRuleChangeIntegrationTest`): a change refuses a non-firewall row and an unknown rule; saves
  each kind; writes the event; queues a ticked report; and the next request on that path and parameter passes while
  the same parameter on another path still hits.
- Browser (`firewall-rules.spec.js`): Fix on an activity-log row opens the drawer and Apply turns the row to
  "Whitelisted".

Not yet written:
- the drawer's choices for a match in an argument, a nested argument and a header;
- a header match on a page-allowed path no longer hitting;
- the block page showing "Review this rule" only to a user who can manage Shield.

## Related Pages

- [[firewall-rules-from-api]]
- [[firewall-rules-page]]
- [[firewall-rules-reports-plugin]]
