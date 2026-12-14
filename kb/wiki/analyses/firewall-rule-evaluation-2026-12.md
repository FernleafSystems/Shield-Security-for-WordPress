---
title: Firewall Rule Evaluation, December 2026
type: analysis
created: 2026-12-09
updated: 2026-12-14
sources: []
tags: [firewall, waf, crs, evaluation, performance]
category: analyses
---

# Firewall Rule Evaluation, December 2026

Shield's old firewall patterns, OWASP CRS and the kanopi/crs-engine PHP engine, run over the same 471,310 requests
on 3 and 4 December 2026. These results led to [[firewall-rules-from-api]].

The harness is `tools/firewall-eval/`, and its README says how to download the sources and rerun everything. The
harness writes the corpus, per-engine results and full `report.md` to `tmp/firewall-eval/` (ignored by git).
The December run is archived at `D:/Work/Dev/Archives/WP_Plugin-Shield/2026-12-14/firewall-tmp/firewall-eval/`.

## Attacks blocked

| | Shield defaults | Shield all groups, no char-class | Shield all groups, with char-class | CRS PL1 | kanopi PL1 (PHP) | CRS PL2 |
|---|---:|---:|---:|---:|---:|---:|
| MGM (36,962) | 12.2% | 19.1% | 80.7% | 94.7% | 94.6% | 96.9% |
| WordPress exploits (28) | 21.4% | 32.1% | 57.1% | 100% | 96.4% | 100% |
| GoTestWAF (141) | 8.5% | 9.9% | 58.2% | 73.8% | 72.3% | 82.3% |
| CRS regression (2,162) | 1.9% | 3.7% | 27.2% | 69.6% | 59.3% | 94.9% |

## Legitimate requests blocked

| | Shield defaults | Shield all, no char-class | Shield all, with char-class | CRS PL1 | kanopi PL1 | CRS PL2 |
|---|---:|---:|---:|---:|---:|---:|
| Real browsing, sites' main hosts (110,442) | ~0% | 0.48% | — | 0.59% | 0.66% | — |
| Real browsing, first-party, artefacts removed (238,350) | 0.02% | 0.28% | 15.9% | 1.55% | 1.12% | 26.4% |
| Real browsing, third-party trackers (192,952) | 0.01% | 0.19% | 25.6% | 4.04% | 3.32% | 52.3% |
| Ordinary WordPress requests (46) | 0% | 8.7% | 30.4% | 2.2% | 4.3% | 34.8% |
| Technical-site requests (18) | 11.1% | 27.8% | 83.3% | 50.0% | 44.4% | 100% |
| WordPress post content, sent as a form field (214) | 0% | 2.8% | 57.0% | 47.7% | 51.4% | 67.8% |

Real browsing is open-appsec's legitimate dataset: 431k unique requests with parameters, recorded on 692 sites.
"Artefacts removed" drops 943120, which needs a Referer the runner never sends, and kanopi's argument-length rules
920360/920370, which CRS leaves off unless configured.

## Conclusions

1. CRS PL1 blocks five times the attacks of Shield's patterns, with about the same false-positive rate on sites'
   own pages as Shield's all-groups set. PL2 is unusable.
2. The char-class pattern removed in 22.5.1 blocked 86,000 real requests on its own.
3. CRS PL1's false positives on sites' own hosts are GraphQL in query strings (942290, 932235), JSON in query
   strings (942550) and pipe-delimited tracking strings (932235, 932380). On WordPress they are block markup and
   HTML in rich-text fields (941180, 941160, 941100).
4. libinjection (942100) is the largest single source of first-party false positives at PL1. A PHP engine without
   it loses little detection and gains on false positives.
5. kanopi/crs-engine runs CRS in PHP 8.2 and matches the reference on MGM. It turns on argument-length rules
   920360/920370 by default, which must be off, and misses 932140, 944120, 942360 and 933150 on CRS regression
   tests.
6. Whatever the rules, the old firewall skipped all of `admin-ajax.php`, never checked nested parameters and
   decoded nothing.

## Tuning CRS PL1

`tools/firewall-eval/analysis/tune-crs.php` re-scores the recorded rule hits offline. The re-scoring reproduces all
278,164 real verdicts.

| Scenario | MGM attacks | WP exploits (28) | Sites' main hosts | First-party | WP post content |
|---|---:|---:|---:|---:|---:|
| P. CRS PL1 without libinjection | 94.5% | 26 | 0.49% | 1.02% | 47.7% |
| Q. P, no XSS rules on rich-text fields | 94.5% | 26 | 0.49% | 1.02% | 8.4% |
| R. Q, minus 8 noisy rules | 93.0% | 25 | 0.16% | 0.21% | 3.3% |
| S. Q, block at 10, log and offense at 5 to 9 | 78.1% | 23 | 0.06% | 0.09% | 0.5% |
| Threshold raised to 10 | 78.9% | 24 | 0.06% | 0.09% | 27.1% |

Noisy rules, whose cost on legitimate traffic is over ten times the attacks only they catch: 932125, 932130,
932235, 932280, 932370, 941160, 941180, 942290 and 942550, plus libinjection 942100. The list is fitted on this
corpus. The two WordPress exploits lost without libinjection are boolean and comment-obfuscated SQL injection.

## A quiet core set

`tools/firewall-eval/analysis/safe-subset.php --max-legit=15` keeps the rules that fired on 15 or fewer of the
431k real requests: 73 rules. Blocking with only these catches 89.9% of MGM attacks and 22 of 28 WordPress
exploits, and blocks 98 of 431,128 real requests (0.02%) and 4 of 715 WordPress and prose requests. With zero
tolerance the set catches only 13% of MGM, about what Shield's patterns caught.

## Speed

kanopi engine, PHP 8.2, one CPU, files copied into the container:

- The trimmed set (198 rules with flow control, 217 KB JSON) in a fresh process without OPcache: 1.5 ms to load
  and build, 1.8 ms for the first evaluation, 3.3 ms in all.
- The full PL1 set in a fresh process without OPcache: 8.5 ms just to build the engine from its 1.6 MB PHP rule
  file.
- Warm evaluation of real requests: full PL1 median 1.2 ms and p99 8 ms; trimmed set median 0.8 ms and p99 5.4 ms.
- Docker bind mounts from a Windows drive add about 4 ms per file opened, which made early runs look 20 to 280 ms
  slow.

Later measurements of the shipped set, through Shield's own code and the API's publish checks, are in
[[firewall-rules-from-api]] under Delivery Slices.

## Not tried

CRS's official WordPress exclusion plugin, cloned into `tmp/firewall-corpus/wordpress-rule-exclusions-plugin`.
Rerunning CRS with it would show how many of the WordPress false positives it removes.

## Related Pages

- [[firewall-rules-from-api]]
