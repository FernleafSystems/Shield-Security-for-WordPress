---
title: Wiki Log
type: log
created: 2026-04-07
updated: 2026-04-21
sources: []
tags: [log, history]
---

# Wiki Log

Append-only chronological record of wiki activity.

Use this file to understand recent wiki changes before making new ones.

---

## [2026-04-07] init | Wiki created

Pages created: `wiki/index.md`, `wiki/log.md`, `wiki/overview.md`, `wiki/glossary.md`
Pages updated: none
Key notes: Initialized self-contained wiki structure under `kb/`.

## [2026-04-21] schema | Normalize wiki instructions and control page contracts

Pages created: none
Pages updated: `AGENTS.md`, `wiki/index.md`, `wiki/log.md`, `wiki/overview.md`, `wiki/glossary.md`
Key notes: Replaced copied-template wording, made `index` and `log` first-class page types, preserved raw-only ingest, and added ASCII-first maintenance rules.

## [2026-04-21] schema | Split universal schema from repo-local spec

Pages created: `REPO_WIKI_SPEC.md`
Pages updated: `AGENTS.md`, `wiki/index.md`, `wiki/log.md`, `wiki/overview.md`, `wiki/glossary.md`
Key notes: Moved repo-local category configuration into `REPO_WIKI_SPEC.md`, simplified the universal schema, and adopted portable `type` plus `category` rules for future content pages.

## [2026-04-21] schema | Tighten repo spec split

Pages created: none
Pages updated: `AGENTS.md`, `REPO_WIKI_SPEC.md`, `wiki/index.md`
Key notes: Kept `sources` and `analyses` as universal categories, limited `REPO_WIKI_SPEC.md` to topic categories only, and simplified the portable model further.

## [2026-04-21] schema | Replace personas with plans

Pages created: none
Pages updated: `REPO_WIKI_SPEC.md`, `wiki/index.md`, `wiki/log.md`
Key notes: Dropped `personas` from the repo topic categories and added `plans` for intended future work and execution design pages.

## [2026-08-21] analysis | Research WordPress 7.1 plugin compatibility

Pages created: `wiki/analyses/wordpress-7-1-plugin-compatibility.md`
Pages updated: `wiki/index.md`, `wiki/log.md`, `wiki/overview.md`
Key notes: Recorded official WordPress 7.1 compatibility changes, a vendor-confirmed WP Rocket hook-callback fatal, and the source/runtime assessment for Shield.

## [2026-11-11] plan | First-install report email hold

Pages created: `wiki/plans/first-install-report-email-hold.md`
Pages updated: `wiki/index.md`, `wiki/log.md`
Key notes: Planned a 24-hour hold on scan-driven alert and report emails for new installs with no report email set, released by choosing an address from a top-of-queue Actions Queue item.

## [2026-11-11] update | Record the implemented report email hold

Pages created: none
Pages updated: `wiki/plans/first-install-report-email-hold.md`, `wiki/index.md`, `wiki/log.md`
Key notes: Aligned the plan with the implementation: `getChosenReportEmail()` and `ReportEmailHold` own the rule, alert handlers declare holds through `isSendHeld()`, the queue link uses `setup_step`, and the test coverage list.

## [2026-12-04] plan | Firewall rules from the API

Pages created: `wiki/plans/firewall-rules-from-api.md`
Pages updated: `wiki/index.md`, `wiki/log.md`
Key notes: Planned replacing the firewall patterns with CRS rules run by the kanopi PHP engine and delivered by ShieldNET (6-hour CDN cache, hourly compile on the site), with free/Pro flags, per-rule actions and audiences, site overrides and allows, and opt-out hit and allow reports.

## [2026-12-07] plan | Firewall rules page, fixes, reports and Ops dashboard

Pages created: `wiki/plans/firewall-rules-hit-data.md`, `wiki/plans/firewall-rules-page.md`, `wiki/plans/firewall-rules-fix-from-log.md`, `wiki/plans/firewall-rules-reports-plugin.md`, `wiki/plans/firewall-rules-reports-api.md`, `wiki/plans/firewall-rules-ops-dashboard.md`
Pages updated: `wiki/plans/firewall-rules-from-api.md`, `wiki/index.md`, `wiki/log.md`
Key notes: Designed slices 3 to 5: per-rule hit counters (Log hits never reach the activity log), the Firewall Rules page, the Fix drawer from the activity log with a false-positive tick, daily reports to the AptoWeb API under Shield's usage-data consent, the API's storage and rollups, and the Fernleaf Ops views.

## [2026-12-08] plan | Firewall rules review changes

Pages created: none
Pages updated: `wiki/plans/firewall-rules-from-api.md`, `wiki/plans/firewall-rules-page.md`, `wiki/plans/firewall-rules-fix-from-log.md`, `wiki/plans/firewall-rules-reports-plugin.md`, `wiki/index.md`, `wiki/log.md`
Key notes: After the UI review, firewall reports have their own opt-in setting (`fw_rules_reports`, off for every site) instead of the usage-data consent; the page header is one compact card with a Settings drawer; "Action" is "Response"; places are named by kind (AJAX action, REST API route, page) everywhere; the old firewall's whitelisted parameters and family settings are explained; a stacked drawer shows the one beneath, and clicking outside closes only the top one.

## [2026-12-08] update | Firewall rules second review

Pages created: none
Pages updated: `wiki/plans/firewall-rules-from-api.md`, `wiki/plans/firewall-rules-page.md`, `wiki/plans/firewall-rules-fix-from-log.md`, `wiki/log.md`
Key notes: The old firewall's category settings no longer carry over as family overrides: every rule starts with our action, and only the old whitelist carries over. A drawer opened from another now lies in the same place, with the one beneath showing to its left as a darkened copy that goes back when clicked. Selected filter rows keep their colours under the pointer. Rule IDs read "Rule ID" in code markup, and the UI says "whitelist" for allows.

## [2026-12-08] update | Firewall report allowances

Pages created: none
Pages updated: `wiki/plans/firewall-rules-reports-api.md`
Key notes: The API caps what anonymous reports can store per UTC day, per sender network and overall, and answers `429` past either; the plugin retries hourly.

## [2026-12-09] update | Firewall rules docs checked against the code

Pages created: `wiki/analyses/firewall-rule-evaluation-2026-12.md`
Pages updated: `wiki/plans/firewall-rules-from-api.md`, `wiki/plans/firewall-rules-hit-data.md`, `wiki/plans/firewall-rules-page.md`, `wiki/plans/firewall-rules-fix-from-log.md`, `wiki/plans/firewall-rules-reports-plugin.md`, `wiki/plans/firewall-rules-reports-api.md`, `wiki/plans/firewall-rules-ops-dashboard.md`, `wiki/index.md`, `wiki/log.md`
Key notes: The main plan has a Status section: what's built in which repo, the release blockers (no production key or bundled set, the readme's external services, unconfirmed Cloudflare setup) and the tests not yet written. The evaluation's findings, which were only in a git-ignored file, are filed as an analysis. Claims that no longer matched the code were corrected, the API Server section now points to the API's own docs, and each plan lists which of its tests exist.

## [2026-12-14] update | Firewall evaluation archive

Pages created: none
Pages updated: `wiki/analyses/firewall-rule-evaluation-2026-12.md`, `wiki/plans/firewall-rules-from-api.md`, `wiki/index.md`
Key notes: The evaluation data and plugin recordings moved to `D:/Work/Dev/Archives/WP_Plugin-Shield/2026-12-14/firewall-tmp/` before the worktree was removed. All 4,293 file hashes matched after the move.
