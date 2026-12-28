# Malware noise fixtures

Read these gzip files as bytes only. Never include them as PHP. The hashes below cover the original bytes after decompression.

* [WordPress 6.8.3 German network admin](https://downloads.wordpress.org/translation/core/6.8.3/de_DE.zip) from the WordPress.org language pack (GPL). SHA-256 `59c3961904c1a4bedad9f81a731d1a51b1fa14c4169a41f5d7b92483175a86b8`.
* [WooCommerce 9.9.5 Polish](https://downloads.wordpress.org/translation/plugin/woocommerce/9.9.5/pl_PL.zip) from the WordPress.org language pack (GPL). SHA-256 `adc6e71917868efca7b5ea553f2fe7b261106cf3e53239bbdec26c14771cb675`.
* [dompdf v0.8.6](https://github.com/dompdf/dompdf/tree/v0.8.6/lib/fonts) font caches generated with PHP 8.4 by Cpdf::openFont from the bundled DejaVu 2.37 metrics in Unicode mode. DejaVuSansMono-Oblique uses compression, SHA-256 `d9550cb9a1b9533cc0d42b47e6a8d77ecced7504d6aa60dfea34f3328688a63a`. DejaVuSans uses an uncompressed map, SHA-256 `d5087de5511c828ab1110cb8d3cce726711a489fccfb3d585013ae26d34cf237`. See [the font license](font-license.txt).

* [Lato](https://github.com/google/fonts/tree/main/ofl/lato) with dompdf 1.2.2 and [Amiri](https://github.com/google/fonts/tree/main/ofl/amiri) with dompdf 0.8.3 cover version punctuation and an empty glyph-name table. PHP FontLib generated UFM data from the regular TTFs, then Cpdf::openFont wrote compressed caches. Their hashes are `5f67c21d9f4555c87dfecd7f2ccffbfbe0b1419b4419417b344cb9b4447354ab` and `4804d3db8092a9059d9f2774fddd11df3adf6b18c4e4abc6babf7297a3af0718` respectively. See the accompanying OFL notices.

The long quoted Base64 signature matched the font files in the WP-HASHES and fallback sets. The translations had no signature hits. The client test deliberately uses a translation header as a test signature so a passing result requires actual suppression.

`rules.json` is the unmodified output of AptoWeb's `NoiseRulesPublishCommand::rules()` encoded as JSON. Refresh it when changing the published matchers. Tests sign it with an ephemeral test key.

## Generated plugin files

Read the `.php.txt` files as bytes. Never include them. The fixtures came from a disposable, offline WordPress site running PHP 8.2 and MySQL 8.4 with synthetic users and no customer data. Keep the original line endings.

* The [BackupBuddy 6.1.0.5 DAT writer](https://github.com/wpclt/wpclt-beta/blob/master/wp-content/plugins/backupbuddy/classes/backup.php#L1108-L1250) generated the full manual backup fixture on an isolated WordPress installation. Only the writer method ran, with synthetic backup profiles, dummy credentials and stubbed plugin settings and logging. The replay also covered scheduled runs, database backups and multisite. Never use a customer DAT as a fixture.
* Matomo 4.15.3 and 5.3.2 wrote the locale and tracker fixtures through their Lazy and Eager caches using the file backend. Save a locale array with quotes and backslashes, then persist a tracker with plugin names and a demo site. The wider replay included 5.13.1 plugin metadata and search engine caches.
* Sucuri 2.8.2 wrote the audit queue on activation and through `SucuriScanCache('auditqueue')->set()` with an inert message quoting `@preg_replace`. Sucuri 2.5 wrote the failed login using `sucuriscan_log_failed_login()` with that fragment in the user agent.
* Wordfence 9.2.1 created the empty IP store. The replay also exercised 8.0.5 with a synthetic attack row written through `logAttack()`. The separate MALAI export replay below covered generated rules files.
* WP Super Cache 3.1.7 wrote the metadata on a home page request with simple caching enabled. The wider replay included 1.12.4, nested URLs, gzip and a page with 160 inline images. The unit test uses a reduced image fragment to exercise the real short signatures.
* The [WPBakery reference map](https://github.com/dmondma/js_composer/blob/master/vc_classmap.json.php) had SHA-256 `fcfcbc2ecfba35fa444c01de2f2efa5edc41016299949599b2a68f4dbe46c029`. The unit test generates a substitute with the same layout and checks the four-path limit.

The September 2026 MALAI export replay used the 167 settings backups, three guarded backups, five WP Reset scripts, four Virusdie connectors and 28 Wordfence rules files. Read samples as inert bytes and never commit customer data. All 207 triggered WP-HASHES signatures. The fallback signatures matched all except the 28 Wordfence files. Only the 170 guarded data files matched whole-file rules. Prefixing, appending or inserting PHP must defeat those rules. Unit tests generate dummy settings and backup envelopes, and integration tests use harmless markers for the executable files.

For the 37 executable samples, replay the WP-HASHES patterns without a cached set, with the signed API set and after a signed withdrawal. Use the standard `WP_CONTENT_DIR/wflogs/rules.php` path for Wordfence because the export only identifies the basename. All 28 Wordfence files contained exactly one `ZXhlY` hit in a query action comparison (20 compact arrays and eight expanded arrays). Only the signed API set should suppress that hit when there is no prior local verdict. A scanner unit test verifies that a local malicious verdict still alerts. Withdrawing the rule restored all 28 alerts. Adding a second occurrence or a different signature inside the file kept all 56 modified copies visible. All five WP Reset and four Virusdie files still triggered in each mode.

The earlier local replay used the real file scanner on 62 originals with both the WP-HASHES and bundled signature sets. Each original stayed quiet. All 496 checks of marked prefixes, suffixes, internal edits and renamed copies raised findings. This replay starts after file inventory. Site exclusions still determine which files reach that stage.

## Custom cache directories

Use the AptoWeb cache lab with the `custom` profile, Powered Cache 4.1.1, Autoptimize 3.1.18, WP Super Cache 3.1.7 and WP-Optimize 4.7.2. Replay the PHP files outside the standard cache using the signed fixture and again with an empty set. Each capture contained 37 file versions across 35 paths. With the signed map, 18 Powered Cache metadata paths, 10 exact Autoptimize wrappers, three WP Super Cache metadata paths and one WP-Optimize configuration were quiet. The three compressed WP Super Cache bodies stayed unidentified. In-memory storage received every forced signature and every copy marked before or after the original bytes. Withdrawing the map restored the unidentified findings.
