# Firewall pattern evaluation

Measures how well firewall rules block attacks and let legitimate requests through. It runs the same corpus
of HTTP requests through several engines and compares the results:

- Shield's own patterns (`plugin-spec/37_defs.json`), matched the way production matches them
- the OWASP Core Rule Set, run by the official `owasp/modsecurity-crs` Docker image as the reference
- [kanopi/crs-engine](https://github.com/kanopi/crs-engine), a pure-PHP CRS evaluator (MIT, PHP 8.1+),
  to see how close a PHP implementation gets to the reference

Research tooling only. Nothing here ships in the plugin.

## Sources

Downloaded into `tmp/firewall-corpus/` (ignored by git), one folder per source:

| Folder | Source | Used for |
|---|---|---|
| `coreruleset` | <https://github.com/coreruleset/coreruleset> at tag `v4.31.0` | Regression-test attacks whose payload is in a query or form parameter |
| `WAF-Payload-Collection` | <https://github.com/mgm-sp/WAF-Payload-Collection> | Attack payloads, plus a small set of tricky legitimate ones |
| `gotestwaf` | <https://github.com/wallarm/gotestwaf> | Attack payloads, plus the `false-pos` prose set |
| `theme-test-data` | <https://github.com/WordPress/theme-test-data> | Real WordPress post titles, block markup, excerpts and comments |
| `openappsec/Legitimate` | The legitimate dataset from open-appsec's WAF comparison project | About 1M requests recorded while browsing 692 real sites; the 431k unique ones with query or form parameters are used |

`fixtures/*.json` in this folder are curated WordPress requests: ordinary traffic, technical-site traffic,
and the shapes of well-known WordPress plugin exploits.

```sh
mkdir -p tmp/firewall-corpus && cd tmp/firewall-corpus
git clone --depth 1 https://github.com/coreruleset/coreruleset.git
git -C coreruleset fetch --depth 1 origin tag v4.31.0 && git -C coreruleset checkout v4.31.0
git clone --depth 1 https://github.com/mgm-sp/WAF-Payload-Collection.git
git clone --depth 1 https://github.com/wallarm/gotestwaf.git
git clone --depth 1 https://github.com/WordPress/theme-test-data.git
mkdir openappsec && curl -fL -o openappsec/legitimate.zip \
  https://downloads.openappsec.io/waf-comparison-project/legitimate.zip   # 1.2 GB, 6.9 GB unpacked
(cd openappsec && unzip -q legitimate.zip)
mkdir -p ../php-engines && git clone --depth 1 --branch v1.2.0 https://github.com/kanopi/crs-engine.git ../php-engines/kanopi-crs-engine
```

Some security software (Malwarebytes, for one) blocks `downloads.openappsec.io` by reputation, as it also
hosts open-appsec's attack dataset. Downloading from inside a container gets around it:
`docker run --rm -v "$PWD/openappsec:/out" curlimages/curl:8.11.1 -fsS -o /out/legitimate.zip <url>`.

## Run

From the repository root:

```sh
# 1. Build the corpus (needs js-yaml: run `npm install` first, or point NODE_PATH at a node_modules that has it)
node tools/firewall-eval/build-corpus.cjs

# 2. Shield's patterns
php tools/firewall-eval/run-shield.php --name=shield-default
php tools/firewall-eval/run-shield.php --name=shield-all --groups=dir_traversal,sql_queries,field_truncation,php_code,aggressive

# 3. CRS reference containers (Git Bash: MSYS_NO_PATHCONV=1 stops /tmp being rewritten)
for pl in 1 2; do
  MSYS_NO_PATHCONV=1 docker run -d --name crs-pl$pl -p 1808$pl:8080 \
    -e BLOCKING_PARANOIA=$pl -e ANOMALY_OUTBOUND=1000 \
    -e MODSEC_AUDIT_LOG=/tmp/audit.log -e MODSEC_AUDIT_LOG_RELEVANT_STATUS='^403' -e MODSEC_AUDIT_LOG_PARTS=ABHZ \
    -e MODSEC_REQ_BODY_NOFILES_LIMIT=2097152 -e MODSEC_REQ_BODY_LIMIT=4194304 \
    owasp/modsecurity-crs:nginx
done
node tools/firewall-eval/run-crs.cjs --name=crs-pl1 --port=18081
node tools/firewall-eval/run-crs.cjs --name=crs-pl2 --port=18082

# 4. kanopi/crs-engine, in a PHP 8.2 container with no network and the engine mounted read-only
for pl in 1 2; do
  MSYS_NO_PATHCONV=1 docker run --rm --network none --read-only --tmpfs /tmp \
    -v "$PWD/tools:/w/tools:ro" \
    -v "$PWD/tmp/php-engines/kanopi-crs-engine:/w/tmp/php-engines/kanopi-crs-engine:ro" \
    -v "$PWD/tmp/firewall-eval:/w/tmp/firewall-eval" \
    php:8.2-cli php -d memory_limit=1G /w/tools/firewall-eval/run-kanopi.php --paranoia=$pl
done

# 5. Report
php -d memory_limit=4G tools/firewall-eval/report.php shield-default shield-all crs-pl1 kanopi-pl1 crs-pl2 kanopi-pl2
```

The report is written to `tmp/firewall-eval/report.md`.

`ANOMALY_OUTBOUND=1000` turns off CRS's response-side blocking. The containers have no backend, and the
resulting error pages otherwise trip the response rules.

## How requests are judged

- Shield: a request is blocked when any enabled pattern matches a parameter value, after Shield's
  whitelisted paths and excluded parameters are applied. `--leaves` also checks values nested in arrays,
  and `--no-exclusions` drops the path and parameter exclusions.
- CRS: a request is blocked when the container answers 403. Rule IDs come from its audit log.

Only query and form parameters are compared, because those are all Shield's patterns look at. CRS
regression tests with payloads in headers, cookies, the URL path, or JSON, XML or multipart bodies are left out.

## Analysis and timing

Each script's header gives its usage. They read the results in `tmp/firewall-eval/`.

| Script | What it does |
|---|---|
| `analysis/agreement.php` | Where two engines' verdicts differ, and the rules behind it |
| `analysis/openappsec-breakdown.php` | open-appsec false positives split into the recorded sites' own hosts and third-party traffic |
| `analysis/openappsec-www.php` | Blocks on each recorded site's main web host, with sample values |
| `analysis/tune-crs.php` | Re-scores recorded CRS rule hits offline to try dropped rules, exclusions and thresholds |
| `analysis/safe-subset.php` | The rules that fired on few or no legitimate requests, and what blocking with only those does |
| `bench-kanopi.php`, `bench-subset-load.php`, `bench-rule-first-use.php` | kanopi/crs-engine build, load and first-use timings |

The findings are in the wiki's `analyses/firewall-rule-evaluation-2026-12.md`. Everything under `tmp/` (the corpus,
results, `report.md` and the WordPress plugin lab in `tmp/plugin-lab/` that recorded the WordPress traffic) is
ignored by git. The December 2026 run is archived under `D:/Work/Dev/Archives/WP_Plugin-Shield/2026-12-14/firewall-tmp/`.
To reuse the data, copy the required subdirectories into the checkout's `tmp/` directory.

The new firewall rules aren't run here: `run-shield.php` runs only the old `firewall_patterns`. The AptoWeb API's
publish checks run the shipped rule set against this corpus (`firewall-rules:publish`, see its
`docs/firewall-rules.md`).
