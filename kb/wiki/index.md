---
title: Wiki Index
type: index
created: 2026-04-07
updated: 2026-11-11
sources: []
tags: [index, catalog]
---

# Wiki Index

Master catalog of wiki pages. Read this first when answering wiki-based queries.

---

## How to Read This Index

Each entry follows this format:

```text
- [[filename]] - one-line summary | type | updated YYYY-MM-DD
```

Topic category order is defined in `REPO_WIKI_SPEC.md`.

---

## Core Files

| Page | Summary | Updated |
|---|---|---|
| [[index]] | Master catalog of wiki pages and categories | 2026-04-21 |
| [[log]] | Chronological record of wiki activity and maintenance | 2026-04-21 |
| [[overview]] | High-level synthesis of current wiki coverage | 2026-04-21 |
| [[glossary]] | Canonical terminology and style conventions | 2026-04-21 |

---

## Sources

One entry per raw document ingested.

(No sources ingested yet.)

---

## Features

One entry per feature-oriented topic page.

(Empty - will populate as source material is ingested.)

---

## Products

One entry per product or tool topic page.

(Empty - will populate as source material is ingested.)

---

## Plans

One entry per intended future work or execution design topic page.

- [[firewall-rules-from-api]] - Replace Shield's firewall patterns with CRS rules delivered by the AptoWeb API, each with an ID, plan, action and audience; site overrides and allows; reports back under their own opt-in setting. Start here: its Status says what's built where and what blocks release | topic | updated 2026-12-09
- [[firewall-rules-hit-data]] - What the site records per firewall hit: per-rule counters in the event stats, Block and Offense events, and the rule-change event | topic | updated 2026-12-09
- [[firewall-rules-page]] - The Firewall Rules page: every rule with its response and hits, blocked requests grouped for fixing, and allows | topic | updated 2026-12-09
- [[firewall-rules-fix-from-log]] - The Fix button on firewall activity-log rows and its drawer: allow a parameter or every parameter at a place, Log only, Off, and a false-positive tick | topic | updated 2026-12-09
- [[firewall-rules-reports-plugin]] - The daily firewall report from each site to the AptoWeb API, its opt-in setting and exact payload | topic | updated 2026-12-09
- [[firewall-rules-reports-api]] - How the AptoWeb API receives, stores and rolls up firewall reports, and its read endpoints for Ops | topic | updated 2026-12-09
- [[firewall-rules-ops-dashboard]] - The Firewall system in Fernleaf Ops: fleet health, rules needing a look, exclusion and promotion candidates | topic | updated 2026-12-09
- [[first-install-report-email-hold]] - Hold scan-driven alert and report emails for 24 hours after install until a report email is chosen, prompted first in the setup guide and top of Review next | topic | updated 2026-11-11

---

## Concepts

One entry per conceptual topic page.

(Empty - will populate as source material is ingested.)

---

## Style

One entry per style-rule topic page.

(Empty - will populate as source material is ingested.)

---

## Analyses

One entry per filed analysis page.

- [[firewall-rule-evaluation-2026-12]] - Shield's old firewall patterns, OWASP CRS and the kanopi PHP engine over 471,310 attack and real requests: detection, false positives, tuning, a quiet core set and speed | analysis | updated 2026-12-09
- [[wordpress-7-1-plugin-compatibility]] - Core and vendor evidence for WordPress 7.1.0 plugin compatibility risks and Shield's exposure | analysis | updated 2026-08-21

---

## Index Maintenance Notes

- add new pages immediately after creation
- update dates when a page changes materially
- keep sections aligned with `REPO_WIKI_SPEC.md`
- if a new category is needed, add it to `REPO_WIKI_SPEC.md` first
