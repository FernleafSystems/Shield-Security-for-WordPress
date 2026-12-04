---
title: Hotfix 22.4.5 Cleanup and Convergence
type: topic
created: 2026-12-02
updated: 2026-12-02
sources: []
tags: [cleanup, convergence, upgrade-safety, actions-queue, search, ips, setup-guide, two-factor, scans, import-export, tests]
category: plans
---

# Hotfix 22.4.5 Cleanup and Convergence

What to remove, converge or tidy after the 95 commits on `hotfix/22.4.5` (merge-base `eeab0953c`, master at 22.4.3), so the branch ships without leftovers from the work it replaced.

## Scope and Method

- Surface: every commit in `git log master..HEAD` up to `2fa7666a5` (959 files changed, about 21.7k lines added and 15.3k removed).
- Discovery ran in four areas: the status and attention surface; search, IPs and request handling; the setup guide, onboarding and two-factor; and the Plugin Check work, scans, import/export, bootstrap and test tooling. Every "unused" claim was checked with a whole-repo `git grep`, against master as well where it affects upgrade safety.
- The plan then went through a restart-on-fix review loop and an independent GPT-6.2 Sol review. Each review finding was checked against the code and accepted, narrowed or rejected on its merits; the rejected ones are in section 7 with the reason.
- The owner's decisions of 2026-12-02 are recorded in section 5 and folded into the items.
- Each item is labelled:
  - **[hotfix]**: introduced or touched by this hotfix.
  - **[pre-existing]**: older debt in a subsystem this hotfix reworked. Per the clean-as-you-go rule this is in scope, not a residual.
- Effort is S (under an hour, one area), M (a few files plus tests) or L (a design change across a subsystem).

## How to Read This Plan

- Section 1 is upgrade safety: small, and should go in first.
- Sections 2 to 4 are the work: removals, convergence, clean-up.
- Section 5 records the owner's decisions and the one question still open.
- Section 6 records what was checked and found clean, so it isn't audited again.
- Section 7 lists what was found but isn't worth changing, and why.
- Section 8 gives the order, in slices that can each be finished on their own.

## Progress

Uncommitted on `hotfix/22.4.5`:

- **Done:**
  - U1-U3.
  - W1.
  - C1: the shared facts are in `LoginGuard\Lib\TwoFactor\TwoFactorMethodFacts`.
  - C4-C7, C15 (the Traffic log table included), R3, R5, K3, and K4's `CredentialPublicKeyPolicy` note.
  - R1, R2, R4, R6, R7, K2 and K4.
- **Corrections found while doing it:**
  - `QueueProcessor::handleExpiredItems()` is not dead. The vendor `BackgroundProcess` registers it as the expired-items cron callback, so it stays.
  - `#wf-onboarding-banner` hides Wordfence's onboarding banner on Shield pages. The markup is Wordfence's own, so the rule stays.
  - Three tests in `ConfigureSeverityAssessmentTest` used the legacy zone classes' `components()`, not just their slugs. Nothing in src calls `components()`, so those tests went with the classes.
  - The stale "error_log" wording was in more `phpcs:ignore` reasons than K4 listed (`BotSignalsRecord`, `Snapshots\Store`, `BuildEncryptedFilePayload`, `ScansStatus`, `QueueItems`, `ExtractSubConditions`, `Hashes\Retrieve`). All now name `ErrorLog::write()`.
  - C11-C14. Two details:
    - C11 keeps label and alias words in `search_tokens`, because those tokens are the untranslated English keywords that match on a site in any language. It dropped only the "tool" tokens, words that stem to one already kept, and the words copied between the two logs by mistake. No alias was promoted.
    - C14 moved the tests it rewrote onto the shared stubs (see "Recorded and left as they are").
  - C2, C3, C8-C10 and K1:
    - **C3:** `Capabilities::hasCap()` now holds the "includes" rules that six `can*Level1` / `can*Local` methods each wrote by hand: MalAI includes local malware scanning, remote includes local plugin/theme scanning, and level 2 includes level 1 for MainWP. Every plan has level 1 of the REST API and WP-CLI, so those need no entry. Remote reports include local reports. Option-level `cap` checks now get the same answer.
    - **C2:** every scan kind this site can scan has one row in `scanState()`, in the state `clean`, `waiting` or `needs_attention`. The Actions Queue's passing rows map from it one to one. Clean rows take the kind's name as their title (for example "Malware"), with the verdict as the description.
    - `Counts::countPluginFiles()` and `countThemeFiles()` have no src callers now. They stay, because three tests use them to measure other behaviour.
- **Review of the implementation (GPT-6.2 Sol, and a convergence pass in five lanes). Fixed:**
  - `DeleteRule::unblock()` reported success when only some of the address's block rules were deleted. Removing a bypass gets the same rule through `removeBypass()`, which both the drawer and WP-CLI call.
  - `IsHighReputationIP::exemptsFromBlock()` stored the address's bot signals when nothing passed them in. It now only reads them, and the IP Rules table uses it in place of its own branch.
  - The WordPress scan kind was unavailable unless the core area was chosen, though WP root and wp-content findings are filed under it. Any of the three areas now makes it available. `BuildScanItems` reads Afs's named area checks, which also carry the root area's licence check through an in-place upgrade.
  - The email two-factor role names have one producer: `TwoFactorMethodFacts::emailRequiredRoleNames()`.
  - Wizard leftovers:
    - the `show_sidebar_nav` flag in `base.twig`;
    - `hrefs.dashboard_home` and `strings.privacy_policy` in `BaseRender`;
    - a `class_exists` check over the step list.
  - "Is the WordPress Files kind scanned?" has one answer, `Afs::isScanEnabledWpFiles()` (core, WP root or wp-content), read by the scan rail and by scan reports.
    - The report call checks the method exists, because a report can build while an earlier version's Afs is still loaded.
    - `isScanEnabledWpCore()` still answers "were core files checked?" for the row's wording.
  - Actions Queue leftovers:
    - `AssessmentRow.is_waiting` is now required;
    - the definitions' `zone` key is gone, and so is `deriveBucketFromItem()`;
    - the landing scan definitions are folded into `actionsQueueScanDefinitions()`;
    - `actionsLandingScanRailIconClass()` is gone;
    - scan row labels come from the definitions alone. The vulnerabilities row now reads "Vulnerabilities".
  - `Capabilities::canScanMalwareLocal()` and `canScanVulnerabilities()` have no callers now. They stay as `@deprecated 22.4.6` shells, because 22.4.3's `Afs` and `Wpv` call them.
  - A test now shows that a third-party two-factor method counts in administrator coverage.
  - The members of `Zone\Base` and `Zone\Secadmin` that nothing calls.
  - The loopback transient key is now `ScansBlockedCheck::LOOPBACK_TRANSIENT`.
  - The last stale "error_log" reason.
  - The search exempt label's text colour token.
- **Still open, outside this cleanup:**
  - **Ignored plugin and theme file findings:** when they are all ignored, the Actions Queue offers no way back to them; a scoped asset link still opens them. WordPress files and malware have an ignored-only fallback group. Plugins and themes are per-asset cards, so this needs its own design. It was already in master.
  - **An old `nav=merlin` route rendered over AJAX** lands on Configure without the guide open. A real page load redirects with it open.
- **Recorded and left as they are:**
  - C14 moved only the tests it rewrote (`ConfigureSearchResultsBuilderTest`, `PageScansRunBehaviorTest`). Other inline stubs move when those tests are next touched.
  - "Never seen on your site" means no activity in the last month. Bot signals older than that are cleared.
  - The IP source option text says a source chosen by hand isn't checked again, but the monthly re-check runs whatever the source. The owner is keeping both wordings for now.
  - An IP search now loads the address's bot signals, and loading them reads its block rules, which drops a single-address manual block that a manual range block already covers. Master's `BotSignalsRecord::retrieve()` (now `load()` then `store()`) already did this every time; the address stays blocked by the range.
  - During the upgrade request, 22.4.3's `IpRuleStatus` has no `getRuleForBlock()`, so the signals' block times come only from lifted rules for that one request. The next load corrects them.
- **Recorded after the second convergence audit:**
  - The public `get_ip_state()` still answers `blocked` for an address a high reputation lets in. Changing a public API's answer isn't in proportion here.
  - "Blocked/High Reputation" is written in the four places that show it; the decision itself has one owner, `exemptsFromBlock()`.
  - `BuildAttentionItems::isSiteQueryCurrent()` returning false (an older `SiteQueryCon` loaded) has no test: both doubles force it true. The code shows it directly.
  - During the upgrade request, a new `ScansEnable` or `Afs` can meet 22.4.3's `OptsHandler::optValueHasAccess()`, which checks a choice's premium flag but not its `cap`. The next request corrects it.
  - Two scan log lines (`ScansController`, `AssetCoordinator`) shorten a message by hand. That's a different question from `ErrorLog::context()`.
  - Configure's file-areas option text still asks `canScanAllFiles()` / `canScanPluginsThemesLocal()` directly. It's text, not a gate.
- **Second convergence audit (five lanes), fixed:** the admin bar's "WordPress Core Files" row is "WordPress Files"; the WordPress results pane names core files in its all-clear only when they were scanned; the comments that still called the kind core files; the dead render flags `is_ip_whitelisted` / `is_ip_blocked` (and the `IpRuleStatus` each render built for them); one access rule in `OptsHandler` for an option and a choice; `INCLUDED_IN` lost two entries `hasCap()` never reaches; `toSeverity()` no longer repairs its input; the IP panel loads the bot signals once for score, history and exemption; the `merlin-welcome` browser fixture is now `unlicensed`; PurgeCSS's SmartWizard safelist is gone (the built CSS is byte-identical); stale `?? ''` reads in two tests.
- **Final GPT Sol pass:** the WordPress files kind also holds root and wp-content findings, so its findings are no longer called core files anywhere in the Actions Queue: the row, the group summary, the Fix now line and the group heading. Only the clean row still names core files, and only when they were scanned.
- **Fixed on the way:** tests that were already failing before this cleanup.
  - `DashboardOverviewRoutingIntegrationTest` still counted core per file, but `10fb8ff70` had changed that.
  - `IntegrationsConIntegrationTest` was broken by the guide now showing only on new installs.
  - `PageScansRunBehaviorTest` was missing a `_n` stub.
  - `ReportEmailHoldIntegrationTest` still checked Reporting's own rating, which `2fa7666a5` removed (its row is always neutral). The two status checks are gone; the test keeps what the report email filter does.

## 1. Upgrade Safety

The in-place upgrade rule: a class or public method that the previous release's code can still call after the files are swapped must stay as a deprecated shell, and new calls into a boot-loaded class need a `method_exists` guard. Where no such caller can run after the swap, the plan says so instead of adding a shell.

### U1. One boundary check in `BuildAttentionItems` instead of a half guard [hotfix] — S

- `src/Components/CompCons/SiteQuery/BuildAttentionItems.php:148-151` checks `method_exists( $siteQuery, 'scanState' )`, for a request in which 22.4.3's `SiteQueryCon` is already loaded and then builds the attention list with the new files.
- In that same request, `buildMaintenanceItems()` (`:179`) calls `maintenanceStates()`, which 22.4.3's `SiteQueryCon` doesn't have either, so the request still fails.
- Adding a fallback there doesn't close it. The maintenance checks reach other methods that are new in this hotfix on classes 22.4.3 loads at boot, for example `MfaController::isProviderOffered()` (through `AdminTwoFactorCoverage`), and `DbPasswordStrength` now passes a callable to `SiteQueryCache::remember()`, which took a string in 22.4.3.
- Do: replace the `scanState()` guard with one check at the top of `build()`. If the running `SiteQueryCon` has no `maintenanceStates()`, build the result from an empty item list. 22.4.3's `SiteQueryCon` keeps the attention list for that one request only, so nothing empty is kept, and the next request works it out in full.
- The other callers of new `SiteQueryCon` methods (`AdminBarMenu:108,228`, `ScansProgress:279`, `ActionsQueueIgnoredCounter:43`, `NavMenuBuilder:444`, `ActionsQueueLandingAssessmentBuilder:224`, `MaintenanceQueueItemDisplayNormalizer:677`) are page renders that run before the swap on `update.php`, or in a separate request. They need no guard.

### U2. Give `runUpgradeMigrations()` a default argument [hotfix] — S

- `src/Controller/Config/Opts/OptionsCorrections.php:34` now requires `string $previousVersion`. 22.4.3's `HandleUpgrade` calls it with no argument.
- That needs the upgrade cron to run in the request that swapped the files, so it is very unlikely. But `= ''` costs nothing. A call without the version skips only the new `actionsQueueKinds()` step.
- The scheduled event already carried `[ $prev ]` in 22.4.3 (`HandleUpgrade.php:34`, unchanged context in the diff), so an event left pending by 22.4.3 reaches the new callback with a version.

### U3. Deprecation labels read 22.4.6 [hotfix] — S

- The next release is 22.4.6 (owner, 2026-12-02). `@deprecated 22.4.4` appears at `src/Modules/HackGuard/Scan/Results/AdminBarScanSummaryCache.php:6`, `Results/Counts.php:76,89` and `Scan/ScansController.php:149`. Relabel all four `22.4.6`, and use `22.4.6` for every deprecation in this plan.
  - Superseded 2026-12-03: the release is 22.5.0, so every deprecation from this hotfix reads `@deprecated 22.5.0`.
- `Counts::countAbandoned()` (`Counts.php:41`) lost its last src caller this hotfix. 22.4.3's `ScansProgress`, `ScanResultsApc` and `BuildForScans` called it, so mark it `@deprecated 22.4.6` rather than delete it. Its only remaining reference is `tests/Integration/Scans/AbandonedPluginIgnoreIntegrationTest.php:123`; move that test onto the counter that replaced it.
- `ScansController::getAdminBarScanSummaryCache()` can't be reached even during an upgrade. `ScansController` is loaded at boot on every request, so the old class's own method is the one that runs. Delete it. Keep the `AdminBarScanSummaryCache` class shell for one release.
  - Superseded 2026-12-03: this only holds for the request doing the upgrade. A request that starts while the folder is being replaced can get the old `AdminBarMenu` from opcache and the new `ScansController` from disk. The method is kept as a `@deprecated 22.5.0` shell.

### Deleted classes and methods that need no shell

These were deleted this hotfix. Their 22.4.3 callers run only in page renders before the swap on `update.php` (`admin_enqueue_scripts`, the admin header), in search or table AJAX requests, or behind the `shield/show_site_health` filter. The worst case is one failed AJAX response that is in flight at the moment of the swap. No shells:

- `TourManager`, `PluginMarkTourFinished`, `PluginURLs::dashboardTour()`
- `SearchTextTokenBuilder`, `SelectSearchData::build()`, `ConfigureSearchResultsBuilder::build()`
- `ActionsQueueAllClearDataBuilder`
- `SiteHealthSecurityStatusBuilder`, `SiteHealthSecurityTabRenderer`
- The `SiteSyncStatusBuilder` SQL and search-pane helpers removed in `cf10be290`

The same test applies to everything this plan removes.

Superseded 2026-12-03: this test misses requests that start while the plugin folder is being replaced. They mix opcache-cached old files with new files, and "Replace current with uploaded" turns on no maintenance mode. 22.4.3's `AssetsCustomizer` creates a `TourManager` on every page load. An upload upgrade to 22.5.0 under load gave 110 `TourManager not found` fatals, against 1 for 22.4.2 → 22.4.3. `TourManager` and the `HighReputation` notice (22.4.3's notices handler creates every notice on admin pages) are kept as `@deprecated 22.5.0` shells. So are `PluginNavs::NAV_WIZARD` and `SUBNAV_WIZARD_WELCOME`, which 22.4.3's `AssetsCustomizer` also reads on every page load. The others above are reached only from admin screens, search or table requests, or behind the Site Health filter, so they stay deleted.

## 2. Removals

Dead code, with the grep evidence that it is dead. None of these has a caller in 22.4.3 either, unless the item says otherwise, so removing them is upgrade-safe.

### W1. Retire the welcome wizard [pre-existing; owner decided 2026-12-02] — M

- `Wizards::WIZARD_STEPS_WELCOME` (welcome video, newsletter, thank-you, plus the shared steps) is still routed through `PluginNavs::NAV_WIZARD` → `PageMerlin`, but nothing links to it. The only definition pointing at it, `StaticToolDefinitions.php:144`, has its href replaced with `setupGuide()` in both `NavMenuBuilder.php:249` and `SelectSearchData.php:36`. Activation lands on the dashboard (`CaptureRedirects.php:62-66`). It lacks the new two-factor and Leaked Passwords steps.
- Keep the shared submission path. The setup guide and the Configure protection level picker still submit through `MerlinAction` → `MerlinController::processFormSubmit()` (`PageConfigureLanding.php:96`, `AssetsCustomizer.php:319`), and the step handlers they use stay.
- Remove:
  - the wizard's step list and route: `WIZARD_STEPS_WELCOME`, the `NAV_WIZARD` page (`PageMerlin`, `container.twig`), and the wizard-only steps `GuidedSetupWelcome`, `NewsletterSubscribe` and `ThankYou` with their templates;
  - the wizard list in `MerlinController::getAllHandlers()`, and the `canRun()`/`run()` pair, which only enqueues the Vimeo player;
  - the Vimeo player include (`plugin-spec/10_includes.json:7`) and the two unread `vimeo_id` keys (`plugin-spec/34_options.json:749,2513`). The only user of `window.Vimeo.Player` was the deleted `PluginOnboarding.js`;
  - the wizard part of `Merlin.js` and its asset component (`AssetsCustomizer.php:311`), and only the wizard shell's selectors in `merlin.scss`, which also styles the shared step forms;
  - the comments that say "the guide or the wizard".
- Redirect `nav=merlin` to `setupGuide()` for old bookmarks, and give `tool_guidedsetup` its href directly instead of overriding it in two places.
- Keep the `merlin_step_newsletter_subscribe` flag only if the newsletter prompt moves somewhere else. Regenerate `plugin.json`.

### R1. Dead user-meta properties [hotfix + pre-existing] — S

- `src/Users/ShieldUserMeta.php:34,64`: the `tours` property and its `case 'tours':` in `__get`. Nothing reads them since the tour went.
- `u2f_secret`, `u2f_validated`, `u2f_regrequests` and `wc_social_login_valid` in the same docblock have no readers or writers.
- Stored values sit inside each user's single serialised `<prefix>-meta` array, so dropping the code needs no data migration. `PluginDelete` already removes the whole array.

### R2. U2F leftovers [pre-existing] — S

- Shield's U2F provider was removed long ago (`f3f7f57e2`), and nothing in Shield renders `provider_u2f.twig` any more. A provider added through the `shield/2fa_providers` filter with the slug `u2f` would resolve it, but the template's form needs U2F scripts that no longer exist (nothing in `assets/js` handles `icwp_wpsf_new_u2f_response`), so it can't work for anyone.
- Remove `templates/twig/user/profile/mfa/provider_u2f.twig` and `templates/twig/admin/user/profile/mfa/mfa_u2f.twig`.
- Leave the `'u2f'` label and icon in `BaseForm.php:109,120` and the slug in `login_intent/form.twig:1`. They are harmless defaults for any provider that uses that slug.
- Keep the `2fa_u2f` licence capability (`License/Lib/Capabilities.php:160`), per the keep-capabilities rule.

### R3. Redundant two-factor provider overrides [pre-existing] — S

- `Provider/Passkey.php:209` `isProviderEnabled()` runs `PasskeyCompatibilityCheck` a second time; `ProviderEnabled()` at `:31-35` already includes it.
- `Provider/BackupCodes.php:113` repeats `AbstractShieldProvider::isProviderEnabled()` exactly.
- Do: delete both overrides.

### R4. Unused members found in the sweep [hotfix + pre-existing] — S

Each one is used only by its own test, or not at all. Move or delete the test with it.

- `PluginNavs::actionsLandingScanRowIcon()` (`src/Controller/Plugin/PluginNavs.php:620`) [hotfix]: its last src caller went in `adbf2199e`. Point `ActionsQueueItemIconsTest.php:26` at `ActionsQueueItemIcons::iconForKey()`. 22.4.3's `ActionsQueueCardDataBuilder:390` called it, but `PluginNavs` is loaded at boot, so an old caller reaches the old class's own method; delete it.
- `PluginNavs::actionsLandingScanDefinitionForSummaryKey()` (`:580`) [pre-existing].
- `PluginURLs::investigatePluginVulnerabilities()`, `investigateThemeVulnerabilities()`, `trafficLog()`, `trafficLive()` (`PluginURLs.php:224-252`) [pre-existing].
- `Counts::all()` (`Results/Counts.php:25`) [pre-existing]: no caller in 22.4.3 or HEAD.
- `EnumEnabledStatus::NEUTRAL_ENABLED` [pre-existing]: nothing produces it, and the only references are its own `case` and `EnumEnabledStatusTest:17`. Also remove the `$defaultSeverity` parameter of `toSeverity()`: its only caller that passes one (`ConfigureZoneTilesBuilder:438`) passes the default.
- `SecurityZonesCon::enumZones()` (`src/Zones/SecurityZonesCon.php:32`) and the private `rawEnumZones()` that only it calls [pre-existing]. With them go the seven legacy zone classes `Zones\Zone\Firewall`, `Ips`, `Scans`, `Login`, `Users`, `Spam` and `Headers`: their only other reference is `tests/Unit/Zones/Component/ConfigureSeverityAssessmentTest.php:60-62`, which uses them only for their slugs; give it the slug strings. Neither 22.4.3 nor HEAD references them anywhere else. Keep `Zone\Secadmin` and `Zone\Base`: `Secadmin::Slug()` has five production callers. Remove the `enumZones()` overrides in `tests/Unit/Support/UnitTestZonesComponent.php:24` and `StaticToolDefinitionsTest.php:108`.
- `QueueProcessor::handleExpiredItems()` (`:139`) [pre-existing]: a one-line wrapper over `QueueWatchdog::runScheduled()`. Move its two tests (`ScanQueueLifecycleIntegrationTest.php:529`, `ScanQueueAsyncLifecycleTest.php:803`) onto `runScheduled()` so the behaviour stays covered.
- `Hashes\Retrieve::bySlug()` (`:49`) [pre-existing, test-only].

### R5. Dead CrowdSec branch in `IpRuleStatus::isUnBlocked()` [pre-existing] — S

- At `src/Modules/IPs/Lib/IpRules/IpRuleStatus.php:235-249`, the `elseif ( hasCrowdsecBlock() )` branch is never reached: its only caller (`BuildTrafficTableData.php:313`) calls it inside an `isAutoBlacklisted()` branch, so the first branch always applies.
- Do: reduce the method to the auto-block case.

### R6. `importexport_whitelist_notify` option [pre-existing] — S

- `plugin-spec/34_options.json:2738`. No reader in src since `bbfaf737a` (June 2026). Only `PluginOptionsSchemaTest.php:585-586,625` refer to it.
- Do: remove the option and those assertions, and regenerate `plugin.json`. This doesn't touch the legacy sync list migration, which stays (section 5).

### R7. Small leftovers [pre-existing] — S

- `src/Rules/RulesController.php:97`: commented-out `error_log( ... var_export( $rule ) )`.
- `assets/css/plugin-main.scss:1080`: `#wf-onboarding-banner`, with no markup or script that uses it.
- `SiteHealthController::isSiteHealthAdminPageContext()` (`:51`) [hotfix]: its only caller is `isSiteHealthAdminOrAjaxContext()` (`:46`). The split existed for the removed Site Health display hooks; inline it.
- `SiteSyncStatusBuilder::escHtml()` / `escAttr()` (`:630-636`): pass-throughs to `esc_html()` / `esc_attr()` with 8 uses. Call the WordPress functions directly. The deliberate `htmlspecialchars()` at `:446` stays.

## 3. Convergence

Places that answer one question must read the producer that drives the behaviour. Ordered by value.

### C1. One producer for each two-factor method's facts [hotfix] — M

| Place | What it works out |
|---|---|
| `src/Zones/Component/TwoFactorAuth.php` | `isUsable`, `isTakenOut`, `hasEmailAudience`, `isSwitchedOnAndOffered`, `hasNoMethod()` (`:213`), and the "not working" reasons in `otpPasskeysConfigureStatus` / `emailConfigureStatus` |
| `src/ActionRouter/Actions/Render/Components/OffCanvas/AdminTwoFactorDetails.php:184-196,259` | its own `$isTakenOut`, `$isEmailForNobody`, `$isEnabled`, and `notWorkingStatus()` for the email, Yubikey and passkey reasons |
| `src/Modules/LoginGuard/Lib/TwoFactor/AdminTwoFactorCoverage.php:61-77` | `canAnyMethodBeSetUp()`, a third variant |
| `src/Modules/Plugin/Lib/Merlin/Steps/TwoFactorEmail.php:32` | asks the Configure zone class, `TwoFactorAuth::hasNoMethod()` |

- All of them read `MfaController::isProviderOffered()` for "offered at login", but each builds the rest itself, and they don't all agree. `hasNoMethod()` counts passkeys as a method once they are switched on and offered, whether or not this server can use them, while the drawer reports passkeys that the server can't use as not working.
- Do: one LoginGuard class beside `MfaController` that gives each method's facts: switched on, offered at login, usable on this server, who email reaches, and why it isn't working. The Configure zone, the drawer, `AdminTwoFactorCoverage` and the setup step read those facts.
- Each place keeps its own decision. "Is the setup guide's step in place?", "how is the Configure row rated?" and "can this administrator set a method up?" are different questions over the same facts. Coverage also counts providers added by other plugins and treats email forced by role separately from methods people set up themselves. Keep both.
- Login and the profile page already use `getProvidersAvailableToUser()` / `getProvidersActiveForUser()`; leave them as they are.

### C2. One producer for "does this scan kind pass?" on the Actions Queue [pre-existing] — M–L

- Failing scan rows come from `SiteQueryCon::scanState()` (`ActionsQueueScanStateBuilder`, through `ScansResultsRailTabAvailability` and `ActionsQueueScanAssetCardsBuilder::buildSummaryRecords`).
- Passing rows come from `ActionsQueueLandingAssessmentBuilder::buildRowsForDefinition`, which runs the MeterAnalysis `ScanResults*` components (`PluginNavs.php:637-686`). These query `Counts` uncached, and check availability differently (`isScanEnabledWpCore()` and so on).
- They disagree in at least one case: `buildSummaryRecords` skips results whose plugin or theme no longer resolves (`ActionsQueueScanAssetCardsBuilder.php:72`), but `Counts::countPluginFiles` still counts them. The kind then shows as neither passing nor failing, or as both.
- Do: give each scan kind one state from the shared producer: not available on this plan or switched off, available and clean, waiting (File Locker before its first lock), or needs attention. Passing and failing rows both read it, and availability comes from the same check (after C3).
  - `scanState()` today leaves most zero-count kinds out, and File Locker has its own unlocked-files warning and pending first-lock state (`ActionsQueueScanStateBuilder.php:220`, `ActionsQueuePassiveGroupSeedSupplementer.php:256`). These must be states of the producer, not special cases beside it.
  - Verify that a kind whose results are all ignored (for example a single abandoned plugin) still shows its ignored items so they can be restored.
- The `ScanResults*` components (`Mal`, `PluginFiles`, `ThemeFiles`, `Wcf`, `Wpv`, `Apc`, `FileLocker`, `Base`) then have no users. 22.4.3 created them only from the landing builder, a page render, so delete them with no shells.

### C3. One answer to "can this plan use this scan?" [hotfix + pre-existing] — M

- `src/ActionRouter/Actions/ScansEnable.php:39` `isInPlan()` (new, also used by `ProtectionEnableDialogBuilder.php:180`) has its own switch over `caps->canScanMalwareLocal()`, `canScanPluginsThemesLocal()` and `canScanVulnerabilities()`.
- `OptsHandler::optValueHasAccess()` (`src/Controller/Config/OptsHandler.php:374`) checks only a choice's `premium` flag. It ignores the per-choice `cap` in `plugin-spec/34_options.json:645-669` (`scan_malware_local`, `scan_pluginsthemes_local`, `scan_files_everywhere`). It drives Configure (`BuildOptionsForDisplay.php:138`), `Afs::getFileScanAreas()` (`Afs.php:238`) and `Zones/Component/FileScanning.php:142`.
- `Afs::isEnabledMalwareScanPHP()` and its siblings (`Afs.php:173-207`) then check the capabilities again by hand.
- So Configure, the Turn-on dialog and the scanner each decide with their own rule. A licence with Pro active but without, say, `scan_files_everywhere` would see the wp-content and WP root areas offered in Configure and refused by the scanner. Per the keep-capabilities rule, the capability is the gate even if every current plan has it.
- Do:
  - make `optValueHasAccess()` honour the choice's `cap` through `caps->hasCap()`, as `optHasAccess()` does for the option itself;
  - in `ScansEnable::isInPlan()`, ask `optValueHasAccess( 'file_scan_areas', … )` for file areas and `optHasAccess()` for the on/off switches. The switches store `Y`, which isn't one of the file area choices;
  - drop the hand-written capability checks in `Afs::isScanEnabled*`, keeping the cache-directory check;
  - in the same slice, make the scan rail's upgrade messages and the vulnerability scan's option-level gate read the same answer.

### C4. One unblock [pre-existing, made more pressing by `UnblockConfirmation`] — S

- The same "delete every `getRulesForBlock()` record" loop is at `src/ActionRouter/Actions/IpAnalyseAction.php:84-87`, `src/Modules/IPs/Components/UnblockIpByFlag.php:31` and `src/WpCli/Cmds/IpRuleRemove.php:28-35`.
- The new `UnblockConfirmation` tells the user, before they confirm, exactly what that loop removes. If one copy changes, the question goes out of step with what happens.
- Do: one method (for example on `DeleteRule`, taking an `IpRuleStatus`) that all three call, and that `UnblockConfirmation` names as what it describes.

### C5. One "has this address been active on the site?" [hotfix] — S

- The search answer says Shield has no record of the address when there is no IPs-table row (`IpLookupAnswer::hasRecord()`, `src/Modules/Plugin/Lib/IpLookupAnswer.php:89`).
- The IP analysis panel says the address has never been seen when there are no timed bot signals (`IpAnalysisDataBuilder::hasSignalHistory()`, `:234`).
- An address with a row but no signals gets no "no record" note in search, then "never seen" in the panel the result opens.
- Do: share the test over the address's existing signal record, and let both screens say the same thing about activity. The search must stay read-only: don't reuse the panel's loader, because `BotSignalsRecord::retrieve()` stores a record when there is none (`BotSignalsRecord.php:129`).

### C6. One IP lookup branch for search and Investigate [hotfix] — S

- "Whole address gives an answer, otherwise list partial matches" is in both `SelectSearchData::ipResults()` (`:100-118`) and `InvestigateLookup::searchIps()` (`:96-116`). Both arrive trimmed and sanitised (`InvestigateLookup.php:49`); the site search also lower-cases.
- Do: `IpLookupAnswer` returns the answer or the matches, and each view maps the result. Keep each caller's result limit, and cover mixed-case IPv6 and partial matches in the tests.

### C7. Bot signals take the deciding block rule [hotfix missed it] — S

- This hotfix added `IpRuleStatus::getRuleForBlock()` because `current( getRulesForBlock() )` can pick a lifted rule, and moved `IpGetIp.php:58` and `getBlockType()` onto it.
- `src/Components/CompCons/SilentCaptcha/Signals/BotSignalsRecord.php:99` still uses `current( getRulesForBlock() )` to copy `blocked_at` / `unblocked_at`.
- Do: take the times from the deciding rule while a block is in force. Once it is lifted (`getRuleForBlock()` is then null), take them from the most recently lifted block rule, auto-block or CrowdSec, so CrowdSec history isn't lost.

### C8. Dashboard strip reads `attentionCounts()` [hotfix] — S

- `ActionsQueueCardDataBuilder::buildDashboardStrip()` and its `criticalCount()` recompute the critical / to-do split that `SiteQueryCon::attentionCounts()` returns to the sidebar and admin bar. Its own comment says it is "the sidebar's and admin bar's two counts".
- They can drift: the card normalises severity with `sanitize_key`, `attentionCounts()` compares `=== 'critical'`.
- Do: one pure function of the attention list that both use, or pass the counts into the card builder.

### C9. The maintenance drawer reads the kept state [hotfix] — S

- `OffCanvas/MaintenanceItemDetails.php:59-60` runs `(new MaintenanceIssueStateProvider())->buildStates()[$key]`: every maintenance check, including the full Configure tile build, to show one row.
- The drawer opens from a queue row, and the queue works that state out afresh on every load and refresh and keeps it in `site_query->maintenanceStates()`. The other three readers already use it.
- Do: read `maintenanceStates()`; keep the provider for `guidanceFor()`. The drawer then shows the state the row it was opened from shows. Any change Shield hears about makes the kept state stale at once, and a change it can't hear about is at most 2 minutes old.

### C10. One scheduled-scan interval [hotfix] — S

- `ScansBlockedCheck.php:44` recomputes `DAY_IN_SECONDS / scan_frequency`, which `ScansController::setCustomCronSchedules()` (`:80-83`) uses to set the real cron.
- Do: one `ScansController` method that both read.

### C11. Trim the second keyword list for search destinations [hotfix + pre-existing] — S

- `SearchAliases` (new) holds translated synonyms per destination, which count as the name when typed in full. `StaticToolDefinitions` `search_tokens` (`:33-116`) and the inline word lists in `SelectSearchData.php:52-87` hold untranslated English keywords that count as body text.
- The two weigh differently on purpose (`SearchRanker::WEIGHT_BODY`), so moving a common word such as "block" into an alias would promote it to a name match everywhere.
- Do: drop the stale or redundant tokens (every "tool", left from the old "Security Tools" group, and words the aliases or summaries already carry). Promote a term to an alias only where the search golden test (`SiteSearchGoldenIntegrationTest`) shows it is needed.

### C12. Configure search results use the destination's `kind` [hotfix] — S

- `ConfigureSearchResult.type` (`zone` / `topic` / `option`, set at `ConfigureSearchResultsBuilder.php:97,161,232`) repeats the destination's `kind` (`goal` / `topic` / `setting`) in a second vocabulary. Its only reader is `SearchResultsList.php:72`. `configure.label` likewise repeats the destination's `label`.
- Do: drop both from the contract (`ConfigureLandingRenderContracts.php:91`) and read `kind` and `label`.

### C13. One log-context formatter [pre-existing, next to the ErrorLog work] — S

- `formatLogContext()` and `normaliseLogValue()` are identical apart from the key list in `Modules/AuditTrail/Lib/LogHandlers/LocalDbWriter.php:181-199` and `Modules/Traffic/Lib/LogHandlers/LocalDbWriter.php:209-227`.
- Do: one helper, for example `ErrorLog::context( array $context, array $keys )`.

### C14. One way to stub WordPress escaping in unit tests [hotfix made it worse] — M, incremental

- 35 unit test files stub `esc_html`, `esc_attr`, `wp_kses` and friends inline, with at least 7 different `esc_html` behaviours. This hotfix added about 30 of those inline stubs (including in `2690abe1f`). Four files use Brain Monkey's `stubEscapeFunctions()` / `stubTranslationFunctions()`.
- `tests/Helpers/BrainMonkeyWordPressWrapperFunctions.php` (new, 9 users) is the shared home for this.
- Do: add escaping and translation stubs there (Brain Monkey's two helpers plus `wp_kses` / `wp_kses_post`). Move the tests this cleanup rewrites now, and the rest when next touched.

### C15. Say when a blocked address isn't actually being blocked [pre-existing] — S–M

In plain terms: Shield can put an address on its auto-block list but still let it in, because the High Reputation Bypass option exempts addresses with a good record. The IP Rules table already says so. Other screens just say "blocked".

- Request handling applies the exemption (`ThisRequest.php:76-81`). The IP Rules table shows "Blocked/High Reputation" (`BuildIpRulesTableData.php:192`).
- The `HighReputation` notice was meant to tell an admin that their own address is on the list but not blocked, but it can never show. It requires `this_req->is_ip_high_reputation && this_req->is_ip_blocked_shield_auto` (`PluginNotices/HighReputation.php:10`), and `ThisRequest` sets `is_ip_blocked_shield_auto` to false for exactly those addresses (`ThisRequest.php:76-79`).
- Meanwhile the `IpStatus` notice (`IpStatus.php:34`, "It looks like your IP is currently blocked"), the search answer, the Investigate lookup and the IP analysis panel read only `IpRuleStatus::isBlocked()`. So an admin whose address is exempt is told it is blocked, and nothing says why they can still use the site.
- Do: where these screens describe the address's status, read the same high-reputation exemption as request handling and say it, as the IP Rules table does. Fold the `HighReputation` notice into `IpStatus`, so one notice describes the admin's own address and its condition reads the stored auto-block (`getIpStatus()->hasAutoBlock()`), not the request's result. Keep `isBlocked()` for choosing Block or Unblock, because that is about the stored rule, which is still there.
- Correct the `IpLookupAnswer` docblock (`src/Modules/Plugin/Lib/IpLookupAnswer.php:14-15`), which says the answer comes "from the same check that blocks requests".
- Leave out the `shield/is_ip_blocked_auto` filter and CrowdSec's own block setting. The filter applies to the current request only, and the CrowdSec rule decides for each request.

## 4. Clean-up

### K1. `KEY_SORT` lacks `configuration` [hotfix] — S

- `BuildAttentionItems::KEY_SORT` (`:58-81`) gained `scans_blocked` and `admin_two_factor`, but not `configuration` (added in `5c54fbfcf`). It only decides ties, but it's the one new key left out.

### K2. Remove everything on delete and reset [hotfix] — S

`681ea50c5` set out to remove everything Shield keeps. Two keys escaped:

- The legacy `<prefix>-meta-version` user meta: `fb088f53e` stopped deleting it on every request, and `PluginDelete.php:30` deletes only `<prefix>-meta`.
- The `site_loopback` transient that `ScansBlockedCheck.php:59` adds is missing from `PluginDelete.php:41-49`.

Do: add both to `PluginDelete`.

### K3. The IP source option text still judges by header name [pre-existing, contradicts `2fa7666a5`] — S

- `src/Controller/Config/Modules/StringsOptions.php:996-1009` says REMOTE_ADDR is the preferred source because it can't be spoofed, and to contact the host if the right setting isn't REMOTE_ADDR. Behind a proxy REMOTE_ADDR is the wrong answer, which is the judgement `2fa7666a5` removed from the code.
- Do: rewrite around auto-detect, under the minimal-copy rule.

### K4. Stale comments and docblocks [hotfix] — S

- `src/Controller/Dependencies/ClassDependencyGuard.php:18`: the suppression reason says callers log with `error_log()`; they use `ErrorLog::write()`.
- `src/Modules/LoginGuard/Lib/TwoFactor/Passkey/CredentialPublicKeyPolicy.php:21-25`: the future-removal note names `WebauthnLibAdapter::assertKeyAccepted()` and its call sites but not `assertStoredKeyAccepted()` (`WebauthnLibAdapter.php:117`).
- `ActionsQueueIgnoredCounter`'s docblock says it mirrors the queue's count, but shares no code with `ActionsQueueLandingSectionsBuilder::countIgnored()`. Say what it counts instead.
- `AGENTS.md:35` calls `bin/install-wp-tests.*` "exceptional local setup". The documented local integration lane (`LocalWpTestsInstallerCommandBuilder.php:56,83`) and `bin/run-tests-docker.sh:96` run them.

### K5. Regenerate the `.pot` at release — S

- `languages/wp-simple-firewall.pot` still has the "Tour Finished" string from `PluginMarkTourFinished` and the Site Health strings. It is a release-time artefact; regenerate it then, don't hand-edit it.

## 5. Owner Decisions

Recorded 2026-12-02:

- **Deprecation version**: deprecations read `22.4.6`, the next release (U3).
- **Welcome wizard**: retire it (W1).
- **Setup guide on established sites**: shown only on installs in their first week; an older site sees it only when it opens it from its link. Done in `SetupGuideDataBuilder::build()`, outside this plan's items.
- **Pre-22.2.2 sync site list migration**: keep it. A site upgrading from a much older version still needs it, and once a site has moved over it does nothing that causes a problem. The same reasoning keeps `OptionsCorrections::actionsQueueKinds()`.

Still open:

### Setup steps skipped on 22.4.3 now show "Done" [hotfix] — recommend leaving it

- In plain terms: 22.4.3's setup guide recorded "Skip" the same way as finishing a step. This hotfix records skips separately and shows them as "Skipped", but it can only read the old records as "Done". So on a site that skipped a step under 22.4.3, that step now says "Done".
- It affects any step the guide lets you skip (for example the protection level, Security Admin or the badge). It changes only that step's label in the guide, and has no effect on protection or settings.
- The guide now shows itself only on installs in their first week (owner, 2026-12-02). A site that used the guide under 22.4.3 is almost always older than that, so it sees the label only if it opens the guide from its link.
- It can't be corrected after the fact: 22.4.3 recorded a skip and a real save identically (`SetupGuideUpdate` and `MerlinAction` both call `markDone()`). Relabelling every old record "Skipped" would be wrong for every site that really did finish the step.
- Recommendation: leave it.

## 6. Checked and Found Clean

Recorded so they aren't audited again:

- The old search is gone; both search boxes rank through `SiteSearch` → `SearchRanker` → `SearchText`, and every `_search.scss` class is used.
- Every IP display reads `IpRuleStatus`; the UI unblock is one AJAX path (`IpAnalyseAction` "unblock").
- No name-based IP-source rating is left in PHP after `2fa7666a5` (only the option text, K3).
- `getZoneComponent()`'s new exception is checked or caught by every caller. `HttpRedirect`'s `{{request.*}}` has one parser. `AnonRestApiDisable` has one registration path.
- Twig templates and widget SCSS added for the Actions Queue are all used; the refresh payload keys are consumed; Configure severity has one producer (`ConfigureZoneTilesBuilder`); `ignored_count` is public REST and MCP output, so not dead.
- Scan count units have one source (`SiteQueryCon::scanState()`), except C2 and the reporting pass (section 7).
- The protection level picker, email verification and SSL certificate checks each have one producer. "Is the guide finished or dismissed?" is answered only by `SetupGuideState` / `SetupGuideDataBuilder`.
- The user records preload, `ProtectionLevelPicker` and `ReportEmailStep.js` are proportionate.
- `ErrorLog` is the only error-log route outside the intended `plugin_init.php:73-74`. The Plugin Check baseline lists only existing files and `report.php` already flags resolved entries. No `phpcs:` marker sits on a line whose flagged call has gone. Shipping `composer.json` is consistent across packager, `.gitattributes` and docs.
- New test helpers and support classes all have callers; no tour or intro.js leftovers in the build config; dropped workflow outputs have no consumers.

## 7. Found but Not Recommended

True, but not worth the change, or rejected on review:

- **Shells for the deleted classes in section 1**: render-before-swap or separate-request callers only.
- **Replacing `Base::configureStatus()` with `status()`**: five components (`ActivityLogging`, `InstantAlerts`, `RequestLogging`, `Scans`, `Whitelabel`) override `enabledStatus()` without `status()`, so `configureStatus()` is the right combination of the two. It does work out `status()` twice for the rest, which is a small cost.
- **Completing the `BuildAttentionItems` fallbacks, and giving `SiteQueryCache::remember()` both signatures**: U1's single check covers both. After the swap, the maintenance checks (and `DbPasswordStrength` with them) are reached only through that build; their other caller, the Configure page, renders in its own request.
- **Replacing a pending 22.4.3 upgrade event** (review suggestion): 22.4.3 already scheduled the event with the previous version (U2), so a pending event isn't missing it.
- **The queue not updating in place after a setup guide save** (review gap): saving the report email in the guide refreshes the guide, but an Actions Queue open on the same page waits for `shield:options-saved`, which only the options form sends. A reload shows it, and the owner's rule for such cases is to report, not fix.
- **The admin bar scan menu not adding or removing kinds in place** (review gap): the refresh updates counts that are already in the menu, and a kind that goes from none to some, or back, shows on the next page load. Same reasoning.
- **Removing the `'u2f'` label and icon defaults** (R2): harmless for a provider added by another plugin with that slug.
- **Two "N ignored" counters** (`ActionsQueueIgnoredCounter` per zone, `countIgnored()` per lane): they count different groupings, and there's no clean merge. K4 corrects the docblock; add a lane-total-equals-zone-total test only if the numbers are ever seen to differ.
- **Reporting's own units grouping** (`BuildForScans::buildAfsGroupedEntry()`, `:288-334`): reporting needs its own pass for items new since the last notification and for alert deferral. Revisit only if the counts drift again.
- **`ConfigureAttention` builds topic detail the meter doesn't need**: split it only if profiling shows the status rebuild is slow.
- **Renaming `SelectSearchData`** into `Search\`: the name is dated, but a rename needs a shell for in-place upgrades and gains nothing behavioural.
- **Merging `SearchRanker`'s `alert` and `signal` weights**: cosmetic.
- **A helper for "interactive admin page" (`is_admin() && !isAjax() && !isWpCli()`)**: two uses, and the two sites without the WP-CLI part don't redirect.
- **A dismissible-notice contract on `PluginNotices\Base`**: there are two dismissible notices; generalise at the third. Factoring the IP link markup repeated three times in `IpStatus.php` is a nit.
- **Deleting stored `tours` meta**: a write per user to remove one key from an array that `PluginDelete` already removes whole.

## 8. Suggested Order

Each slice can be done, tested and committed on its own.

1. **Upgrade safety**: U1, U2, U3. Unit tests and PHPStan.
2. **Welcome wizard**: W1, with a regenerated `plugin.json`. Targeted unit and integration tests for the setup guide and the protection level picker, and the setup guide browser spec.
3. **Removals**: R1–R7 and K1, K2, K4. Unit tests, PHPStan, a regenerated `plugin.json`, and the integration tests R4 and U3 move.
4. **IP convergence**: C4, C5, C6, C7, C15 and K3. Targeted unit and integration tests for IPs and search.
5. **Scan access**: C3 and C10. Unit tests for `optValueHasAccess()` and `isInPlan()` per plan.
6. **Status convergence**: C8, C9, then C2, which needs C3's availability answer. C2 needs integration coverage of each scan state, including File Locker and an all-ignored kind, and the Actions Queue browser lane.
7. **Two-factor convergence**: C1. Integration tests for the zone, drawer, coverage and setup step.
8. **Search and smaller items**: C11 (with the search golden test), C12, C13, C14 (as touched).

## Related Pages

- [[first-run-ux-improvements]]
- [[first-install-report-email-hold]]
- [[first-run-ux-audit-round3-2026-11]]
