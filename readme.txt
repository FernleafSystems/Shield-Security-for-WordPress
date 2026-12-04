=== Shield – Multi-Layer Site Security & Expert Guidance in One ===
Contributors: paultgoodchild, getshieldsecurity
Donate link: https://clk.shldscrty.com/bw
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl.html
Tags: firewall, bots, activity log, 2fa, security
Requires at least: 5.7
Requires PHP: 7.4
Recommended PHP: 8.2
Tested up to: 7.2
Stable tag: 22.5.2
Blocks bots and attacks automatically, finds what's wrong with your site, and shows you only what needs your attention.

== Description ==

Shield protects your WordPress site in layers: a firewall and bot blocking at the front door, two-factor authentication (2FA) for your logins, file scanning, and an activity log of what happens on your site. When something needs you, it tells you what to do and how.

https://vimeo.com/1251652995

= Can I use it on my site? =

Yes. Shield is free, and needs no account, no API keys and no outside service. It works inside WordPress, alongside any firewall your host provides.

= Is it easy to use? =

Yes. Shield starts protecting your site the moment you activate it, with no settings to change first:

* The **firewall** blocks common attacks.
* **Bots** are stopped at your login page.
* Visitors who keep misbehaving are blocked.
* Your WordPress files are checked for changes.

**Get started with the setup guide**

The setup guide takes you through the choices that matter most and explains each one as you go. You can skip any step and come back to it later.

* Where security reports go
* A PIN that locks Shield's settings
* How strict to be
* Two-factor authentication (2FA) for logins
* Refusing leaked passwords

= How do I use it day to day? =

Mostly, you don't need to. The **Actions Queue** tells you what needs doing, and when:

* **Fix now**: anything urgent, such as malware or a vulnerable plugin.
* **Review next**: things to do when you have time, such as updates and settings.

Each item explains how to put it right. When nothing needs you, the queue says so.

Everything else lives in three more areas:

* **Investigate**: search for a user, IP address, plugin or theme, and read the activity log of what happened.
* **Configure**: your protection grouped by goal, with each setting rated by how much it matters.
* **Reports**: email summaries and alerts, and charts of what Shield blocked and found.

= What does it protect against? =

Each layer covers a different way sites get hurt, so one gap doesn't leave your site open.

**Keep hackers out**

* **silentCAPTCHA** stops bots on login, registration, lost password and comment forms. Visitors never see a puzzle.
* **Firewall** rules block common WordPress attacks such as SQL injection and directory traversal.
* **Automatic IP blocking.** Failed logins, firewall hits and bot signals add up, and a visitor who keeps misbehaving is blocked.
* **CrowdSec** blocks IP addresses already caught attacking other sites.
* Search engines and services such as ManageWP, Pingdom and Stripe are recognised and never blocked.

**Protect your users**

* **Two-factor authentication (2FA)** by email code, authenticator app or YubiKey, with backup codes.
* **Leaked passwords are refused**, using Have I Been Pwned.
* **Security Admin PIN** stops other administrators changing Shield's settings.
* **Passkeys**, session locking, password strength rules and suspension of idle accounts (ShieldPRO).

**Find what's wrong**

* **WordPress core files** are checked against the official copies. Restore a changed file with one click.
* **Abandoned plugins** are flagged, because they no longer get security fixes.
* **To-dos** list plugin and theme updates, inactive plugins and themes, and settings that leave gaps.
* **Malware scanning** with MAL{ai}, **vulnerability scanning** with automatic updates for vulnerable plugins, and plugin and theme file checks (ShieldPRO).

**Recover when things go wrong**

* **Activity log** of logins, user changes, and plugin, theme and post activity, so you can see what happened.
* **ShieldBACKUPS** (ShieldPRO): encrypted off-site backups for recovery after a hack, a broken update or a server failure. No storage costs, and no storage keys kept on your site.
* **Automatic file repair** (ShieldPRO) restores changed core, plugin and theme files.
* **Site Lockdown** (ShieldPRO) shuts the site to everyone but you while you deal with an attack.

= What's free and what's in ShieldPRO? =

Everything above is free unless it's marked ShieldPRO. ShieldPRO also adds spam protection for WooCommerce, Contact Form 7, Elementor and other form plugins, traffic rate limiting, live traffic, MainWP integration and White Label for client sites.

= silentCAPTCHA partners =

These form plugins support Shield's [silentCAPTCHA](https://clk.shldscrty.com/ol) natively, alongside Google reCAPTCHA and Cloudflare Turnstile:

* [Everest Forms](https://wordpress.org/plugins/everest-forms/) v3.5+
* [Easy Form Builder](https://wordpress.org/plugins/easy-form-builder/) v4+

== Installation ==

1. In your WordPress admin, go to Plugins > Add New.
1. Search for `Shield Security`.
1. Click Install Now, then Activate.
1. Open Shield from the admin menu and follow the setup guide.

== Frequently Asked Questions ==

The [help centre](https://clk.shldscrty.com/firewallhelp) covers every feature in detail.

= My host already has a firewall. Do I need Shield? =

Your host's firewall protects the server. Shield works inside WordPress, where it can see logins, users, plugins and files. The two complement each other.

= Can I use Shield alongside another security plugin? =

We don't recommend it. Two plugins controlling the same logins and requests block things twice and are harder to troubleshoot. If you keep another one, switch off the features that overlap.

= How does silentCAPTCHA tell bots from people? =

It runs a small check in the visitor's browser and looks at how the request arrives. There is nothing for a person to solve, no site keys to set up, and nothing is sent to an outside service.

= Can Shield block comment spam? =

Yes. silentCAPTCHA protects the WordPress comment form in the free plugin. ShieldPRO adds Contact Form 7, WooCommerce and many other form plugins.

= How does automatic IP blocking work? =

Each time a visitor triggers a security rule, such as a failed login, a firewall block or a silentCAPTCHA failure, they collect offense points. When they reach the limit, they are blocked. You can review blocked IP addresses, change the limit, or add your own rules under IP Rules in Investigate.

= Does the IP bypass list support ranges? =

Yes. Use CIDR notation for ranges. Bypass entries always take precedence over block rules.

= I've locked myself out. What do I do? =

1. Using FTP or your host's file manager, open `wp-content/plugins/wp-simple-firewall/`.
1. Create an empty file called `forceoff`.
1. Load any page on your site. Shield is now switched off.

Delete `forceoff` once you are back in.

= I'm not receiving my two-factor email code. =

Email delivery depends on your site's mail setup, not Shield. Use a transactional email service, or switch to an authenticator app.

== Screenshots ==

1. The Actions Queue puts urgent problems first: here, suspected malware and a vulnerable plugin (ShieldPRO).
2. The same problems in the sections layout, with Review next and passing checks below.
3. Review next holds the to-dos: plugin updates and inactive plugins.
4. The same to-dos in the sections layout.
5. All clear: nothing to fix, nothing to review, and every check passing.
6. All clear in the sections layout.
7. The dashboard shows your site's status at a glance, with the last 7 days of blocks and offences.
8. When something needs you, the dashboard says what and takes you straight to it.
9. Two-factor authentication (2FA) on each user's profile: email codes, authenticator apps, backup codes and passkeys (ShieldPRO).
10. Charts of what Shield blocked over time: logins, IP offences, bots and more.
11. The activity log records logins, changes and blocked attacks: who, what and from where.
12. Hide Login moves the WordPress login page to an address only you know.

== Changelog ==

#### [View Shield Security Changelog](https://clk.shldscrty.com/shieldwporgfullchangelog)
