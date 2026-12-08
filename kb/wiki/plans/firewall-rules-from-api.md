---
title: Firewall Rules From the API
type: topic
created: 2026-12-04
updated: 2026-12-08
sources: []
tags: [firewall, waf, crs, shieldnet, telemetry, performance, plans]
category: plans
---

# Firewall Rules From the API

Replace Shield's hand-written firewall patterns with a set of OWASP CRS rules that the AptoWeb API (`api.orlesecurity.com`) sends out. Each rule
carries its own ID, plan (free or Pro), action and audience. Site owners can switch rules and allow false
positives. Sites that switch on firewall rule reports send hits and allows back to us daily, so we can fix noisy
rules for everyone.

## Why

The December 2026 evaluation (471,310 requests, `tmp/firewall-eval/findings.md` on
`feature/firewall-rule-evaluation`) found:

- Shield's default patterns block 12% of the MGM attack set and 6 of 28 WordPress exploits.
- A quiet core of 73 CRS rules blocks 90% of MGM attacks and 22 of 28 WordPress exploits, while blocking 0.02% of
  431,000 real browsing requests.
- Using only those rules, the kanopi/crs-engine PHP engine costs about 3.3 ms per request with parameters, without
  OPcache. That covers reading the rules from a 217 KB JSON file, building the engine and checking the request.
- Today's firewall skips all of `admin-ajax.php`, including anonymous visitors. It never checks values nested in
  arrays and decodes nothing.

## Goals

- Firewall rules arrive from the AptoWeb API, with a set bundled in each release for sites that can't reach it.
- The API checks every rule set and signs it. The plugin uses only sets whose signature verifies against the
  public keys it ships with. It doesn't check the rules itself.
- Every rule has a stable ID. CRS rules keep their CRS ID, and our own rules use IDs from 10000 to 99999 (the
  range ModSecurity keeps for local rules). Allows, overrides and reports all refer to that ID.
- Every rule is flagged `free` or `pro`. Pro rules only run on plans with the `firewall_rules_pro` capability. For
  now, the API flags every rule free.
- Every rule has a default action, set by us: Off, Log, Offense or Block. Site owners can change it, and their
  choice always wins over our default.
- Every rule has an audience: the visitor levels it acts on. For visitors outside that audience, a hit is only
  logged. This lets us limit a rule to visitors who aren't logged in, for example, when the reports show it
  getting in admins' way.
- A Firewall Rules page lists every rule with its action and hits, groups what's being blocked, and fixes a block in
  one step, from there or from the activity log.
- Reports go to the AptoWeb API under their own setting, Firewall Rule Reports, off by default for every site, as
  WordPress.org requires opt-in. A false positive the admin ticks is sent either way.
- The API response is cached for 6 hours at Cloudflare, and publishing a change purges that cache. Sites check the
  endpoint on their hourly cron, so a change we publish reaches every site with a working cron within about an
  hour.
- Requests without parameters cost nothing extra. Requests with parameters cost one file read and one engine run,
  with a target of about 5 ms or less, and no OPcache assumed.

## Non-Goals

- No automatic changes from reports. People on our side review the reports before changing any rule's defaults or
  adding an exclusion for everyone.
- No learning on the site itself (it won't propose allows from its own traffic). That can come later if the reports
  show it's needed.
- No anomaly scoring. Each rule's action decides what happens, so one noisy rule can be demoted without
  re-balancing scores.
- No cookie inspection, and no blocking on headers alone for now. The evaluation only measured request arguments,
  so rules that read only headers ship as Log, and rules that read only cookies aren't shipped. A rule that reads
  arguments and headers, such as 933100, acts on a match in either.
- No change to how Shield blocks IPs. The Offense and Block actions feed the existing offense count.
- No Windows command rules. WordPress very rarely runs on Windows, so they could only log, and each costs every
  inspected request a regex run.
- No exclusions carried over from the old firewall. Its built-in list (`default_whitelist`) was made for its own
  patterns, so the shipped exclusions come only from testing WordPress's own requests against these rules. See
  Shipped exclusions.

## Rule Set Format

The API and the bundled file share one format, set out exactly in Contract for schema 1, below. What its fields
mean:

- `id`
  - CRS rules keep their CRS ID. If a CRS rule's pattern is updated, the ID stays the same.
  - If we change a rule's meaning, we give it a new ID from our own range. Allows that point at the old ID then no
    longer apply, which is the right outcome.
- `family`: groups rules in the UI (`sqli`, `xss`, `php`, `rce`, `lfi`, `rfi`, `protocol`, `scanner`, `session`,
  `java`, `nodejs`, `generic`).
- `plan`: either `free` or `pro`.
- `action`: our default, one of `off`, `log`, `offense` or `block`.
- `audience`: the visitor levels the action applies to. Outside them, a hit is only logged. The levels are taken
  from capabilities, not role names, so custom roles work. Each visitor counts at the highest level they qualify
  for:

  | Level | Who |
  |---|---|
  | `anon` | Not logged in |
  | `user` | Logged in, but can't `edit_posts` |
  | `author` | Can `edit_posts` |
  | `editor` | Can `edit_others_posts` |
  | `admin` | Can `manage_options` |
- `excludes`: built-in parameter exclusions we ship for everyone (see Shipped exclusions). The set carries the ones
  for every rule once; a rule carries only its own.
- `killSwitch`: when true, every Block and Offense acts as Log. It's our emergency brake if a rule set goes out
  wrong.
- `schema`: the schema version. See Schema versions, below.

### Contract for schema 1 (exact)

This is what the API produces and Shield reads. Both repos code to it.

**Envelope.** The same shape as virtual patching's `orle-vp-signed/1` envelope, under its own format string, so a
signature for one can never pass as the other:

```json
{ "format": "orle-fw-signed/1", "keyId": "<16 hex>", "context": "ruleset", "payload": "<base64>", "signature": "<base64>" }
```

- `signature` is the 64-byte Ed25519 detached signature over `orle-fw-signed/1` + `\n` + `ruleset` + `\n` + the
  exact decoded payload bytes.
- `keyId` is the first 16 hex characters of the SHA-256 of the raw 32-byte public key.
- Base64 is standard base64 with padding.
- The whole envelope must be 2 MB or less.

**Payload.** A JSON object:

| Field | Type | Meaning |
|---|---|---|
| `schema` | int | `1` |
| `sequence` | int | Rises with every publish. A site ignores a set whose sequence is lower than the one it holds |
| `issuedAt` | string | ISO 8601 UTC, such as `2026-12-10T12:00:00Z` |
| `crsVersion` | string | CRS version the rules come from, such as `4.30.0` |
| `engineVersion` | string | kanopi/crs-engine version the set was checked with, such as `1.2.0` |
| `killSwitch` | bool | When true, every Block and Offense acts as Log |
| `excludes` | list | Exclusions for every detection rule, each `{ path, param }` as below. Shipped once here, not in each rule |
| `rules` | list | All rules, in CRS order, so the engine's flow control works |

There are two kinds of entry in `rules`:

- **Detection rule:**

  ```json
  { "id": 942160, "role": "detect", "name": "...", "family": "sqli", "plan": "free", "action": "block",
    "audience": ["anon","user","author","editor","admin"], "excludes": [],
    "engine": { ...kanopi compiled rule... } }
  ```

  A rule's `excludes` holds only its own exclusions, beyond the set's.

- **Support rule:** flow control the engine needs. It isn't shown or switchable, and its action is ignored.

  ```json
  { "id": 942011, "role": "support", "engine": { ...kanopi compiled rule... } }
  ```

Rules for the entries:

- `engine.id` equals `id`.
- CRS's `SecMarker` entries (the targets of `skipAfter`) are support entries with `id` 0 and `engine.marker` set.
  They must be kept, in order: without them, a skip jumps past every rule after it. IDs other than 0 are unique.
- `family` is one of `sqli`, `xss`, `rce`, `lfi`, `rfi`, `php`, `java`, `nodejs`, `generic`, `protocol`, `scanner`,
  `session`, `other`.
- `plan` is `free` or `pro`.
- `action` is `off`, `log`, `offense` or `block`.
- `audience` holds levels from `anon`, `user`, `author`, `editor`, `admin`.
- `excludes[].path` is a normalised path (see Path normalisation) or `*` for any path.
- `excludes[].param` names a query or form argument by its top-level name, and covers everything nested under it
  (reported as `ARGS:a.b`). A JSON body field is named by its full path as the engine names it, such as
  `json.post.title`.
  - A value that starts and ends with `/` is a case-insensitive regex on the name, such as `/^et_/`, for a family
    of names.
  - A plain name matches exactly and is case-sensitive, as PHP's argument names are.
- In a detection rule, `engine.logdata` is `%{MATCHED_VAR_NAME}`, so each hit reports the parameter it matched.

**Endpoint.**
- `GET /api/apto/v1/firewall-rules/{schema}`.
- `200`: the envelope, byte for byte.
- `404`: carries the header `X-Orle-Firewall-Rules: schema-retired` for a retired schema, and
  `X-Orle-Firewall-Rules: none` before a first publish.
- Both carry `Cache-Control: public, s-maxage=21600, max-age=300`.
- Any other answer leaves the site's stored set as it is.

### Schema versions

Each plugin version reads exactly one schema version, and only ever downloads and uses rule sets of that version.

- **In the plugin.** One constant states the schema version the plugin reads, for example
  `FirewallRules::SCHEMA = 1`. The bundled file is built for that schema.
- **Download.**
  - The plugin asks only for its own schema: `GET /v2/firewall/rules/1`.
  - The schema is in the URL path, so Cloudflare caches each schema separately and never mixes them.
- **Inside the signed payload.** The payload states its own `format`, and the plugin refuses a set whose `format`
  doesn't equal its constant. Because `format` is covered by the signature, a set for one schema can't be served
  under another schema's URL.
- **What changes the schema.** Anything an older plugin couldn't read or run correctly:
  - a new field the plugin must act on;
  - a changed meaning;
  - a newer engine version, with new operators or transformations.

  Adding or changing rules within the same schema doesn't change it.
- **On the API.**
  - Each schema is tied to the engine version that reads it.
  - The API keeps publishing every schema still in use by sites, building and testing each set with that schema's
    engine version before signing.
  - A rule change (or the kill switch) is published to every live schema. A rule a schema's engine can't run is left
    out of that schema's set.
  - A schema is retired once its plugin versions are no longer reported in use.
- **Plugin upgrade to a new schema.**
  - The stored download is for the old schema, so it is discarded.
  - The site runs the new bundled file until the next hourly cron downloads the new schema.
- **Plugin downgrade.** The same happens in reverse: the stored set doesn't match the constant, so the bundled file
  is used until the next download.

## Engine

Vendor kanopi/crs-engine (MIT; requires PHP 8.1 or later, and develop's floor is 8.2) through Composer, prefixed by
Strauss like Shield's other libraries.

Changes we make in the vendored copy, and offer upstream:

1. Add the matched variable name (`ARGS:foo[bar]`) to each matched rule. The engine already has it internally
   (`OperatorMatch::$matchedName`); we need it for allows and reports.
2. Don't ship argument-length rules 920360 and 920370. They were the engine's main source of extra false positives
   in the evaluation.
3. Before any of the four rules it missed on CRS regression tests (932140, 944120, 942360, 933150) ships as Block,
   fix that rule or ship it as Log.

Shield runs the engine in monitor mode and reads `matchedRules`. Shield's own code then works out the action for
each hit.

The engine gets:

- the method and URI;
- query and form arguments, including nested arrays, which the engine flattens;
- JSON bodies;
- `Host`, `User-Agent`, `Content-Type` and `Referer`;
- no cookies.

The engine applies each rule's CRS transformations (URL decoding, HTML entity decoding and so on). That fixes the
"nothing is decoded" gap.

## Request Path (the part that must be fast)

The firewall rule in Shield's rules engine keeps these gates, checked in this order before anything is loaded:

- the master switch `fw_rules_enabled`;
- `RequestBypassesAllRestrictions` (whitelisted IPs and the like);
- something to inspect: query parameters, form fields, or a JSON body (`Content-Type` contains `json` and the body
  isn't empty).

  `RequestHasAnyParameters` only sees query and form fields, so on its own it would skip REST writes that send JSON.
  Requests with none of the three never load anything.

When it runs:

- **Ordinary requests:** the rule moves from `after_setup_theme` to `init` at priority `INIT_DEFAULT_RULES_HOOK`
  (-2000).
  - A visitor's level is only reliable from `init`; `IsLoggedInNormal::MinimumHook()` already requires it.
  - That's one hook later than today, and still before nearly every plugin's `init` work.
- **REST requests:** checked on `rest_authentication_errors`, the hook `AnonRestApiDisable` already uses, at
  priority 101.
  - Application Password requests only authenticate once WordPress knows it's a REST request, so at `init` they
    look anonymous.
  - Priority 101 is after WordPress's cookie check (100), which treats a cookie sent without a REST nonce as
    anonymous. It's still before any endpoint callback, so audiences and reports see the user WordPress serves.
  - Only a request to the front controller (`index.php`, outside wp-admin) is treated as REST. Any other script
    carrying `rest_route`, such as admin-ajax.php, is inspected at `init`, since WordPress never dispatches it as
    REST.

A new `RequestTriggersFirewallRules` condition replaces `RequestTriggersFirewall` and `FirewallPatternFoundInRequest`.
On each request that has something to inspect, it does four things:

1. Reads the compiled set (see Caching).
2. Applies the exclusions and allows that match this request's path:
   - One for every rule is applied by dropping the argument before the engine runs. That costs nothing per rule. A
     JSON body is the exception: the engine names its fields itself (`json.a.b`) while it runs, so an exclusion that
     names one of this body's fields is written into every rule instead. One that names none of them needs nothing.
   - One for a single rule is added to that rule's targets as an excluded target (`!ARGS:name`), which the engine
     already supports. This is how CRS itself excludes a parameter from one rule. Every other parameter is still
     checked by that rule, and chained rules work as normal, because nothing is re-run.
3. Builds the engine and checks the request, with two speed-ups that give the same results as the engine's own:
   - Phrase matches (`@pm`, `@pmf`) run from an index built at compile time (`PhraseOperator`). Each phrase is
     filed under its least common byte, such as `/`, `$` or `.`, and only phrases filed under a byte the value
     contains are tested. The engine tests every phrase starting with a byte the value contains, which on CRS's
     lists of a thousand paths is most of them: rules 932160 and 930120 took a third of the engine's time.
   - Each transform remembers its result for each value it has seen in the request (`RememberedTransform`). Many
     rules run the same transforms over the same arguments.

   For each hit, the action is:
   - the rule's compiled action;
   - Log if the visitor's level is outside the rule's audience;
   - Log for every rule while the kill switch is on.
4. Applies the strongest action across all hits. Each request adds at most one offense and writes at most one
   event:
   - **Block:**
     - the existing `firewall_block` event (offense count 1), then the existing `FirewallBlock` response and
       block page;
     - the legacy audit params (`name`, `term`, `param`, `value`, `scan`, `type`) are still filled in, so the
       block page, the email alert, CrowdSec signals and custom rules that fire `firewall_block` keep working;
     - the new params are added and declared in `46_events.json`.
   - **Offense:** a new `firewall_offense` event (offense count 1, no block page). The request carries on, so it
     doesn't count as a block on the dashboard.
   - **Log:** a new `firewall_hit` event, with no offense.
   - The event holds the strongest hit in full, plus the IDs of up to 5 other rules that hit.

Each event's audit params carry the following:

- the rule ID and name;
- the action taken;
- the parameter name;
- the matched excerpt, truncated as today;
- the normalised path;
- the visitor level;
- whether the IP has passed silentCAPTCHA (`notbot` or `altcha` signal);
- the IP's Shield standing: high reputation, normal, or has offenses.

The excerpt stays on the site; reports never include it.

What a request with parameters costs:

- loading the compiled set: nothing with OPcache, about 0.8 ms without (see Caching);
- one engine build and evaluation;
- reading the user only once a hit needs its audience (cheap at `init`);
- at most one activity-log event per request, as today for blocks.

Nothing else touches the database.

### Path normalisation

Paths are matched exactly after normalisation, never with "contains". Today's "contains" matching lets
`/wp-admin/post.php` match far more than intended.

- `admin-ajax.php` and `admin-post.php` include their `action` value, as in
  `/wp-admin/admin-ajax.php?action=elementor_ajax`. Without it, one allow would cover every AJAX action on the site.
  The value is read from `$_REQUEST['action']`, the same one WordPress dispatches on.
- REST requests use the route, such as `/wp-json/wp/v2/posts/{n}`.
- Path segments that are all digits become `{n}`.
- Query strings are dropped.
- Paths are relative to where WordPress is installed, from `site_url()`: on a site in `/blog`, the login page is
  `/wp-login.php`. Shipped exclusions then work on every install, and on each site of a subdirectory network.
- Legacy allows are the exception: they keep the old firewall's "contains" match on the request's own path.

### What replaces `whitelisted_paths`

- The blanket exemptions (`admin-ajax.php`, `post.php` and others) go.
- Their purpose moves into data:
  - Rule audiences cover it. For example, the bundled set ships XSS rules with an audience that leaves out
    `editor` and `admin`, who are trusted with content (on a single site they hold `unfiltered_html` and can
    publish HTML anyway).
  - Shipped `excludes` cover specific fields on the pages that send them, such as passwords on the login page.
- Admins stay protected from reflected attacks through links they click. The audience applies per rule, and the
  SQL injection, PHP injection and file-inclusion rules apply to every level.

### Shipped exclusions

None of the old firewall's exclusions carry over. They were made for its own patterns. Each shipped exclusion is
here because testing WordPress's own requests, with no exclusions at all, showed it was needed (December 2026,
`MetadataGenerator::WORDPRESS_EXCLUDES` in the API):

| WordPress request (visitor level) | Requests | Blocked or Offense with no exclusions |
|---|---|---|
| Login password, WordPress's own generator with special characters (anon) | 100,000 | 255 (942540, 933180, 932330, 933100, 932270) |
| Profile password change (user) | 20,000 | 57, from the same rules |
| Plugin and theme file editor, 400 real PHP files (admin) | 400 | 400 (933100, 933210 and others) |
| Classic and block editor saves, theme unit test content (author, editor) | 297 | 0 |
| Comments, theme unit test comments (anon) | 33 | 0 |
| Custom CSS: customizer, global styles, theme editor (admin) | 18 | 0 |
| General settings, ping sites, login redirects | 15 | 4, all from a URL to an IP address or `localhost` |

The same test ran on a site with 56 popular plugins (WooCommerce, Yoast SEO, Elementor, Contact Form 7, WPForms,
Ninja Forms, Fluent Forms, Formidable, Rank Math, AIOSEO, WPCode, Code Snippets, Ultimate Member, BuddyPress, Easy
Digital Downloads, LearnPress, The Events Calendar, MailPoet and others). A recorder logged each request as Shield
sees it while a browser opened every admin screen and saved each settings form as admin, editor and author, and
scripted flows ran checkout, account sign-ups and password changes, the form plugins, Elementor, code snippets and
the editors. Each password field found was then replayed with 5,000 generated passwords:

| Plugin requests | Requests | Blocked or Offense with no exclusions |
|---|---|---|
| Every admin screen and settings save of 56 plugins (admin, editor, author) | 3,900 | 0 |
| Checkout, forms, sign-ups, editors, Elementor, header scripts (anon to admin) | about 500 | 0, apart from the code and password fields below |
| An author's post containing `<script>` | 2 | 2 (941110, 941390): the XSS rules working, as authors can't publish scripts |
| PHP saved in WPCode and Code Snippets (admin) | 2 | 2 (933130, 942170, 933100) |
| Each plugin's password field, 5,000 generated passwords | 10 fields | 0.26% on every field |

Two licensed page builders were tested the same way: Bricks 2.4.6 and Divi 5.20.1, taken from the API's stored
premium ZIPs. Admin, editor and author each built and saved a landing page (headings, rich text with links and HTML
entities, a button with a tracking URL, a code element or module with a `<script>`, and a contact form). Bricks saved
through its builder's own save (`bricks_save_post`, the elements as a JSON string). Divi opened a Divi 4 layout,
converted it as on any upgraded site, and saved through its Save button (`/wp-json/divi/v1/sync-to-server`). A
visitor then sent each builder's contact form:

| Page builder requests | Requests | Blocked or Offense with no exclusions |
|---|---|---|
| Bricks and Divi builder loads, previews and saves; both contact forms (anon to admin) | 176 | 4, all an author's request carrying a `<script>` (941110) |

The four are Bricks' save and its two previews of the code element, and Divi's save, all sent by an author. They are
the same block as the author's post above. One case goes further: Bricks and Divi resend the whole page on every
save. So an author who edits only the text on a page where an admin placed a script has the whole save blocked.
That needs an author-level role with builder access on a page holding a script, and Divi drops the author's script
when it saves anyway. It is left as it is. Editors, the usual role for clients, are not checked by the XSS rules.

So the set excludes:
- `pwd`, `pass1`, `pass1-text` and `pass2` on `/wp-login.php`, and `pass1`, `pass1-text` and `pass2` on
  `/wp-admin/profile.php`, `user-edit.php` and `user-new.php`, and on multisite's `network/user-edit.php` and
  `user/profile.php`, which load the same form. WordPress only ever hashes a password.
- A post's own password: `post_password` and `hidden_post_password` on `/wp-admin/post.php`, `json.password` on the
  posts and pages REST routes, and `post_password` on `/wp-login.php`, where visitors enter it.
- Plugins' password fields. WooCommerce's checkout `json.customer_password` and My Account `password` sit on fixed
  paths. Where the site chooses the page, the plugin's own password field names are excluded on every path:
  WooCommerce's `account_password`, `password_current`, `password_1` and `password_2`, Ultimate Member's
  `user_password-<form ID>` family, BuddyPress's `signup_password` pair and Easy Digital Downloads' `edd_user_pass`
  pair. These are the only exclusions on every path, and they only ever name password fields.
- Code editors: `newcontent` on the plugin and theme file editors, `wpcode_snippet_code` on `/wp-admin/admin.php`
  and Code Snippets' `json.code`. Saving code needs a capability that can already run any code.

With these, every group above has no blocks apart from the author's script. `install.php` and `setup-config.php`
send passwords too, but WordPress loads no plugins there, so they need nothing.

The evaluation corpus agrees. Run with no exclusions, none of its legitimate requests was blocked on a field that
one of the old list's `*` exclusions named, and the old `url` exclusion would have hidden 17 attacks.

Rules 931100 and 934110 ship as Log rather than getting exclusions. 931100 flags any URL to an IP address, and
934110 URLs to `localhost`, loopback and cloud metadata addresses. WordPress sends these on any site served from
such an address (a login's `redirect_to`, the site URL, menu links). In the 39,000-attack corpus, the only attacks
no other rule caught were CRS's own 934110 tests.

Comments are scanned. The old firewall skipped them, but the comment field is like any other field an anonymous
visitor fills in. In the evaluation corpus, one technical comment ("Never use eval() on user input") reached Block,
through 933160 and 941390. Reports will show if that happens often.

Two things stay as they are:
- Allows a site admin made in the old firewall (`page_params_whitelist`) become legacy allows on upgrade (see
  Upgrading from the old firewall). We can't tell what each was for, so they stay until the admin removes them.
- Password and secret fields of plugins beyond those tested, and pages a site has renamed (such as WooCommerce's
  My Account login), aren't covered. Reports will show those, and a shipped exclusion is then a rule-set change, not
  a plugin release. API keys in settings were tested with random strings including symbols, which blocked at the
  same rate; real keys use letters, digits and dashes, so they aren't excluded.

## Caching (no OPcache assumed)

Three layers, following the hourly-rebuild pattern `RulesController` already uses:

1. **The downloaded set.**
   - The hourly cron fetches the set from the API every run. Cloudflare answers from its cache, so this is cheap for
     us. A changed `version` replaces the stored set.
   - The request is the same URL for every site, free or Pro.
     - The client (`RuleSetClient`, a plain `wp_remote_get`) sends no site parameters at all: no URL, install ID or
       nonce.
     - An identical URL is what lets Cloudflare cache it.
   - It runs from the main site's cron, as Shield's other network crons do.
   - A set whose signature verifies (see Signed rule sets) is stored in a non-autoloaded option,
     `fw_rules_download`.
   - If the download fails or doesn't verify, the plugin keeps the last verified set. If it has never had one, it
     uses the bundled file.
2. **The compiled set.** The cron also builds the set this site actually runs, and writes it to the cache
   directory twice, as `rules-<token>-<hash>.php` and `rules-<token>-<hash>.ser`. The build:
   - starts from the downloaded or bundled set;
   - drops Pro rules on plans without the capability;
   - applies the site's overrides;
   - drops Off rules, so they cost nothing;
   - keeps the exclusions for every rule on every path once, rather than in each rule; folds one rule's exclusions
     on every path into that rule; keeps the rest by path;
   - indexes the phrase lists and lists the transforms the rules use (see the request above);
   - adds the support rules.

   Two files, because what loads fastest depends on the server. Measured on the 142-rule set (compiled, 350 KB as
   JSON), per request:

   | Format | With OPcache | Without OPcache |
   |---|---|---|
   | PHP file returning the array (`include`) | 0.00 ms (OPcache keeps it in shared memory) | 3.4 ms (compiled every time) |
   | Serialized file (`unserialize`) | 0.8 ms | 0.8 ms |
   | JSON file (`json_decode`) | 2.1 ms | 2.1 ms |
   | Database table, one row per rule | 2.2 ms (local MySQL, no network) | 2.2 ms |

   A request includes the PHP file where OPcache is on, and unserializes the other where it isn't. A database
   table is no faster than the JSON file, even with MySQL on the same machine: every row still has to be decoded.
   Before this change, the shared exclusions were copied into every rule and the compiled file was 1 MB.

   Each file is named for its content, so OPcache never serves an old set, even on servers that don't check files
   for changes. The previous files are deleted when new ones are written.

   The cron rebuilds it on every run. It is also rebuilt whenever an override or allow changes, through the
   `pre_options_store` hook. That runs inside the save, before its values are gathered, so the save itself stores
   the compiled file's path; the build never starts a second save.
   - The build writes the file only when it differs from the file on disk, so a damaged file is always replaced.
   - It writes to a temporary file and renames it into place, so a request never reads half a file.
   - The files' path, under a random token, is saved in Shield's options, so requests know which files are current.
3. **The request.** It reads the current compiled file.
   - If `cache_dir_handler` has no usable directory, the compiled set goes in a second non-autoloaded option
     instead. That costs one indexed query on requests that have something to inspect.
   - If the file is missing or unreadable (a cache cleanup or a deployment, say), the request compiles from the same
     inputs the cron uses (the last good downloaded set, or the bundled file if there is none, plus the site's
     settings), writes the file and stores its path. The request is slower, but it keeps our exclusions, the kill
     switch and the site's allows. Requests arriving together may each rebuild until one has stored the path; each
     writes through a temporary file, so none reads half a file. Not worth a lock or a scheduled rebuild.

`plugin.json` never holds firewall rules. Shield's rules option (`icwp-wpsf-rules`, loaded on every request) holds
only the small firewall rule wrapper, as it does today.

### Signed rule sets

The API checks the rules (see Publishing on the API). The plugin's only job is to prove that a set came from us,
unchanged.

**Signature scheme.**
- Ed25519 detached signatures: the scheme WordPress core has used since 5.2 to verify update packages
  (`verify_file_signature()`).
- Verification is `sodium_crypto_sign_verify_detached()`, from PHP's sodium extension (bundled with PHP since 7.2).
  Where a host has left it out, WordPress's bundled `sodium_compat` (`wp-includes/sodium_compat/autoload.php`)
  supplies it, loaded the way `SolidSecurityBridge` already does.
- No third-party library.

**What's signed.** The envelope in the schema contract above (`orle-fw-signed/1`, built by the API's
`RuleSetSigner`): the signature covers the format, the context and the exact decoded payload bytes, and the plugin
verifies it before it decodes the payload.

**Public keys.**
- The plugin ships two public keys as constants: the current one and the next one, so a key can be rotated
  without a plugin release in between.
- `keyId` says which key signed the set. A set signed by an unknown key is refused.

**Where the private key lives.**
- Only in the API's publish step, never in the code that answers site requests or on Cloudflare.
- The private key is used only to sign a set that has passed every check.

**When the plugin verifies.**
- Only on the hourly cron, when a new `version` arrives. `sodium_compat` is slow (pure PHP), but it never runs on
  a visitor's request.
- Only a verified payload is stored in `fw_rules_download`. The request path and the compile step trust that
  option, as they trust Shield's other stored data.
- The bundled file is the same signed envelope, made by the same publish step, and goes through the same check.
  That's one code path, not a security gain: anyone who can change the plugin's files can change its keys too.

**If verification fails.** The download is dropped and the last verified set is kept.

### Checking the site can verify, before the firewall uses downloads

Before the firewall uses any downloaded set, the plugin runs a self-test.
- It verifies a short test message against a test signature shipped with the plugin, using the same keys and code
  path.
- It runs on upgrade, when the firewall is switched on, and once a day on the cron. The result is stored.
- **If the self-test passes:** downloads are used.
- **If it fails** (no sodium extension and no `sodium_compat`, which is very unlikely on WordPress 5.2 or later):
  - no new download is used. A set already stored stays in use: it was verified when it was stored, and the bundled
    file needs the same check, which this host has just failed;
  - the Firewall Rules section says that rule updates can't be checked on this host, and why.

## Settings and Storage

New options in `plugin-spec/34_options.json` (section `section_firewall_rules`, zone component
`web_application_firewall`):

| Key | Type | Default | Purpose |
|---|---|---|---|
| `fw_rules_enabled` | checkbox | `Y` | Master switch for the firewall rules |
| `fw_rule_overrides` | array, hidden | `[]` | Map from rule ID to the site owner's action (`off`, `log`, `offense`, `block`) |
| `fw_rule_allows` | array, hidden | `[]` | List of `{rule, path, param, at, by}`: "rule X doesn't apply to param P on path Y", or `{rule, path, page: true, at, by}`: "rule X doesn't run on path Y". `rule` 0 means every rule (legacy allows only) |
| `fw_rules_state` | array, hidden | `[]` | Internal: the compiled file's path and token, the self-test result, the last download, the migration marker |

All are small and live in Shield's options store, like `page_params_whitelist` today. Overrides and allows are
hidden from the options form (the firewall pages edit them) but are transferable, so import/export carries them. The
downloaded set and the compiled fallback live in their own non-autoloaded WP options, and so stay out of the options
store. On multisite they're network options, where Shield's settings are, so every site runs the same set. The old `block_*` options and `page_params_whitelist` move to `section_deprecated`, not transferable.

### Upgrading from the old firewall

Run once, by the first compile after the upgrade (`FirewallRulesCon::compile()`), whether that's the cron or a
visitor's request, so no request runs the rules without the old settings. The upgrade's own scheduled step can run
after the first requests, so it isn't used:

- The old categories (`block_sql_queries` and the rest) don't carry over. The rules are a new system: every rule starts
  with our action for it, whatever the old firewall's categories were set to.
- Each `page_params_whitelist` entry becomes an allow for all rules (`rule: 0`) on that path and parameter.
  Migrated allows keep the old matching: page `*` means any path, other pages match if the path contains them, and
  parameter names ignore case. They're marked `legacy`. Allows made in the new UI match the normalised path
  exactly.
- The WAF zone status (`Zones/Component/WebApplicationFirewall`), the Configure panels and the security profiles
  (`SecurityProfilesCon`) move from the `block_*` options to `fw_rules_enabled`.
- The old `block_*` options and `page_params_whitelist` stay readable but are hidden, so code from an older version
  that is still running mid-upgrade keeps working. They are removed in a later release.
- `firewall_patterns`, `whitelisted_paths` and `default_whitelist` leave `37_defs.json` once nothing reads them.

Old classes that older code calls get deprecated stubs instead of being deleted, per the in-place upgrade rule.

## Plans: Free and Pro

- Add a premium-only capability `firewall_rules_pro` to `Capabilities::isPremiumOnlyCap()`.
- The compiled set includes a `plan: pro` rule only when `hasCap( 'firewall_rules_pro' )` is true.
- The rule list shows Pro rules with a Pro badge. On plans without the capability they can't be switched on.
- The API flags every rule `free` for now, so nothing changes for anyone today.
- The rule download and the reports setting are the same for free and Pro sites.

## Firewall Rules Page, Fixes and Reports

Designed in their own pages (December 2026):

- [Hit Data on the Site](firewall-rules-hit-data.md): per-rule counters for every hit, the activity-log events, and
  the `firewall_rule_changed` event. Log hits never reach the activity log on normal sites, so they're counted
  separately.
- [The Firewall Rules Page](firewall-rules-page.md): the page in Configure with the rules, blocked requests and allows.
- [Fix From the Activity Log](firewall-rules-fix-from-log.md): the Fix button and drawer, the every-parameter allow,
  and the false-positive tick.
- [Reports From the Plugin](firewall-rules-reports-plugin.md): the daily report to the AptoWeb API and its exact
  payload, under its own opt-in setting (`fw_rules_reports`).
- [Reports on the API](firewall-rules-reports-api.md): receiving, storage, the rollups, and the Ops endpoints.
- [Ops Dashboard](firewall-rules-ops-dashboard.md): the Firewall system in Fernleaf Ops.

## API Server (AptoWeb, outside this repo)

Most of the work is here. Sites only verify and run what the API has already checked and signed.

### Publishing on the API

A rule set reaches sites only through one publish step. The step runs every check below with the same engine
version the plugin uses for that `format`. If anything fails, the set isn't signed or published:

1. **Structure:**
   - the `format` is valid;
   - the set is under 3 MB, with between 1 and 2,000 rules;
   - no rule ID appears twice;
   - each wrapper ID matches its engine rule's ID;
   - every operator and transformation is one the engine supports (the engine silently skips unknown ones);
   - every regex compiles;
   - rules are in CRS order.
2. **Nothing blocks everything:**
   - **Common requests never blocked.** Requests every WordPress site serves must never be blocked or reach
     Offense: `?p=1`, `?s=garden+chairs`, paging, the login form, the comment form, `wp-cron.php`, an empty POST,
     common `utm_` links, a block-editor save, WooCommerce add-to-cart.
   - **Low block rate on real traffic.** The legitimate corpus (open-appsec browsing traffic plus recorded
     WordPress traffic) must stay at 0.05% blocked or less overall, and at zero on the recorded WordPress flows.
   - **No single rule goes wild.** No rule with action Block or Offense may hit more than 0.01% of the legitimate
     corpus.
3. **Still detects:** the attack corpus stays at or above its last published level; for MGM, at least 88%.
4. **No slow rules:**
   - each regex is timed against long and adversarial inputs (repeated characters, deep nesting), with a hard
     limit per regex;
   - the whole set is timed on the corpus, with a limit on the slowest 1% of requests.
5. **Sign and publish:**
   - sign with the private key;
   - store the envelope;
   - purge Cloudflare.

The kill switch goes through the same step, but switching it on republishes the rules already live, unchanged, and
checks only their structure. No behaviour check can refuse it, it never ships unpublished rule changes, and it can be
signed and live within minutes. The switch is read from the published set itself. Switching it off builds and checks
the rules in full.

Shield passes the rules a fixed list of standard request headers, the ones the publish checks send. Headers a proxy
or host adds, such as one repeating the URL, are left out, as are cookies and credentials.

The checks are the evaluation harness (`tools/firewall-eval/`), turned into the publish step's test suite. The
plugin repo runs the same suite against the bundled set before each release.

### Endpoints and analysis

- `GET /api/apto/v1/firewall-rules/{schema}`: public and the same for every site. It serves the signed envelope as
  stored. Cloudflare caches it for 6 hours, and publishing purges it.
- `POST /api/apto/v1/firewall-reports` and the analysis: see [Reports on the API](firewall-rules-reports-api.md).
  Changes a person can make from the analysis:
  - add a shipped exclude;
  - narrow a rule's audience;
  - change its default action;
  - promote a Log rule that has stayed quiet;
  - set the kill switch.

## Delivery Slices

Each slice can be shipped and checked on its own.

1. **Engine and bundled rules.**
   - Vendor and prefix the engine, with the matched-variable change.
   - Build the first bundled set:
     - Block: the core rules of critical severity. The 73-rule figures came from CRS's threshold of 5, where only
       a critical rule blocks on its own.
     - Offense: core rules of lower severity.
     - Log: the remaining PL1 argument rules and header rules.
   - Add the `RequestTriggersFirewallRules` condition, the compiled cache, the `firewall_hit` and
     `firewall_offense` events, and the upgrade migration.
   - **Done when:**
     - the evaluation harness, re-run against the bundled set through Shield's own condition, gives MGM at 88% or
       more, WordPress exploits at 22 of 28 or more, and real browsing at 0.05% blocked or less;
     - recorded WordPress traffic from the test site has no blocks. It covers:
       - block-editor and classic-editor saves (REST with JSON, and form posts);
       - logged-in and anonymous AJAX;
       - WooCommerce cart and checkout;
       - contact forms;
       - comments;
       - a page builder.

       This set is new: the evaluation had only 715 WordPress-shaped requests;

       Measured (2026-12-06, the API's publish checks on the full 471,310-request corpus, the shipped set): every
       publish check passes. Legitimate requests blocked 0.0174% (75 of 432,017; top rule 920250 at 0.0035%),
       MGM 89.82%, no recorded WordPress request blocked, p99 12.1 ms. WordPress exploits are 21 of 28, one short
       of the target above: the misses are the boolean and comment-obfuscated SQL injections (no libinjection),
       remote file inclusion and SSRF (Log rules by design), an `<iframe>` in a contact form (941160, left out
       as slow), and the two command-injection fixtures (see Open Questions);
     - a no-OPcache benchmark of the shipped set, with event logging on, shows a median of about 5 ms or less per
       request with parameters.

       First measurement (2026-12-04, Docker `php:8.2-cli`, the 160-rule evaluation set, a fresh process per
       request, code copied into the container): about 14 ms per request with parameters. Of that:
       - about 8.4 ms is PCRE compiling the 135 `rx` patterns. OPcache doesn't help, but PHP keeps compiled
         patterns for the life of the process, so a PHP-FPM or mod_php worker pays it once, not per request;
       - about 3.5 ms is compiling the engine's PHP files, which OPcache removes;
       - 1.4 ms is reading the 450 KB compiled JSON. Writing the compiled set as a PHP file instead would let
         OPcache keep it in shared memory;
       - about 1.1 ms is the engine's own work.

       So: FPM with OPcache about 2.5 ms; FPM without OPcache about 6 ms; one process per request (CGI) about
       14 ms. The gate still needs a measurement through a real FPM site with event logging on.
2. **Signed rules from the API.**
   - The download client on the hourly cron; Ed25519 verification with the shipped public keys and the
     `sodium_compat` fallback; the site self-test; the kill switch; the `firewall_rules_pro` capability.
   - **Done when:**
     - a correctly signed set is accepted;
     - each of these is refused and the last verified set kept:
       - a set with one byte changed;
       - a set signed by an unknown key;
       - a set in the wrong format;
     - verification passes both with the sodium extension and with `sodium_compat` alone;
     - after an upgrade to a new schema, the stored set of the old schema is discarded, and the bundled file is used
       until the next download;
     - a failed self-test leaves the site on the bundled set;
     - the kill switch turns every Block into Log.
3. **Firewall Rules page and fixes.** [Hit data](firewall-rules-hit-data.md), [the page](firewall-rules-page.md) and
   [fixes from the activity log](firewall-rules-fix-from-log.md), built to the approved concept.
   - **Done when:** an override or allow made on the page or from a log row changes the next request's outcome, hit
     counts include Log hits, and the screens match the concept.
4. **Reports.** [From the plugin](firewall-rules-reports-plugin.md).
   - **Done when:** reports carry no values, IPs or URLs; nothing but ticked false positives is sent without
     consent; a failed send is retried; a resend never double counts.
5. **Server.**
   - The publish step with its checks and signing.
   - [Receiving and processing reports](firewall-rules-reports-api.md), and the
     [Ops dashboard](firewall-rules-ops-dashboard.md).
   - Cloudflare caching with purge on publish.
   - The publish step's checks must be in place before the first set is served. They also produce the signed
     bundled file for slice 1.

Slices 1 to 3 ship together. New blocking must arrive with its recovery controls (the master switch, rule actions
and allows) and our kill switch. Slice 4 can follow in the next release.

## Tests

- **Unit:**
  - compiling the set: plan gating, overrides winning, Off rules dropped, allows and excludes folded in;
  - working out each hit's action: audience, kill switch, strongest action wins;
  - allows as excluded targets: an allowed parameter is skipped, while another matching parameter in the same
    request still hits;
  - one event and at most one offense per request; Log adds no offense;
  - path normalisation, and the reduction of paths and names for reports;
  - the upgrade migration;
  - signature verification: valid, tampered, unknown key, wrong format;
  - building the reports.
- **Integration:**
  - the cron's download, verify and compile path against a stubbed HTTP response;
  - verification with PHP's sodium extension and with WordPress's `sodium_compat` alone;
  - a request with parameters through the real rules engine: allowed, logged, offense and blocked;
  - a REST JSON write with no query string;
  - a REST request authenticated by Application Password, which must count at the user's real level.
- **Can't take a site down:** the publish step's suite (see Publishing on the API) runs before every rule set is
  signed, and in the plugin repo against the bundled set before every release. It covers common requests that must
  never be blocked, the legitimate-traffic block rate, a hit-rate ceiling per rule, attack detection, and regex
  timing.
- **No tests on wording.**

## Open Questions

- Family names and rule names for the UI: generate them from CRS messages, then check them by hand.
- Whether a lighter "watch" rule set should sit apart from the blocking set, if the timing with all PL1 argument
  rules as Log goes over the target. Measure in slice 1 before deciding.
- A JSON body over the engine's 128 KiB limit has none of its fields inspected; the engine reports the truncation
  in its verdict, which Shield doesn't act on yet. Decide whether such a body should be logged, inspected in part,
  or blocked, weighing large block-editor saves.
- Gaps the first rule set leaves, to close with our own rules (IDs 10000 to 99999) in a later set:
  - no Block or Offense rule catches a SQL tautology such as `1' OR '1'='1`. CRS catches it at paranoia 1 with
    libinjection (942100), which the engine doesn't have. WordPress core uses prepared statements, so this matters
    for vulnerable plugins only;
  - Unix command substitution such as `$(curl …|sh)` and backtick commands are caught only by rules left out as
    slow (932230, 932235, 932250, 932260, 932340). Measured in December 2026:
    - Their shared "command start" pattern (a separator such as a newline, `;`, `{`, `$(` or `${`, then any
      whitespace and shell syntax) restarts at every character of a long run. Newline runs are cubic: 3 s at
      4 KB, 54 s without PCRE JIT. Runs of `{`, `${`, `$(`, `|`, quotes and `a=b` pairs are quadratic, about
      1–3 s at the engine's 128 KB argument limit.
    - A pre-check that skips the rule unless a cheap condition holds can't bound that: an attacker adds whatever
      it looks for. PCRE's step limit counts per start position, so it doesn't bound it either. Collapsing
      whitespace runs first, with a possessive rewrite of the shared pattern, fixes the newline case only.
    - Speed aside, they are too noisy to block. Added as Block, they blocked 0.41% of the corpus's legitimate
      requests (932235 alone 1,539) and 11 theme unit test posts, for MGM 89.8% → 91.6% and WordPress exploits
      21 → 23 of 28.

    So they stay out. The gap is better closed by a narrow rule of our own for the high-signal shapes (`$(` or a
    backtick followed by a downloader or shell), built to run in linear time and checked on the corpus.
- Seen in the slice 1 review and left for now, as rare:
  - a host that loses both sodium and `sodium_compat` after a download keeps running the downloaded set;
  - a carried-over whitelist entry whose path has digit-only segments no longer matches, because paths are matched
    after normalising (`/{n}`);
  - imports apply every option the import data names, not only transferable ones. Export sends only transferable
    options, so this needs a hand-made file or a compromised master site.

## Related Pages

- [[first-install-report-email-hold]]
