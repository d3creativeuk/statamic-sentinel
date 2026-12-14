# Changelog

All notable changes to `d3creative/statamic-sentinel` are documented here.

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
[Semantic Versioning](https://semver.org/spec/v2.0.0.html). Releases are git-tag driven
(`composer.json` carries no `version` field).

## [3.2.0] - 2026-12-09

### Added

- **The status and update reports say how far behind each platform is.** Statamic, Laravel and
  PHP rows show "· 30 behind" after the version, as the utility does beside the label. The update
  report takes the count from the current scan when it's sent, and only for the version the row
  ends at.
- **The update report says when a Statamic update included a security fix.** An update across a
  release the Statamic team marked as a security release read only "Updated". The Statamic row
  now shows a green tick and "Security update applied" in place of the "Updated" pill, which it
  implies, and statamic/cms reads "(security update)" in the package list. This works even when
  the site was updated before any scan saw the advisory, such as a monthly update a week after
  the release. Laravel gets the same tick when its update clears an advisory a scan had seen,
  and PHP's "Security fix applied" pill is now the same tick. The marketplace's security
  releases are stored by the scan, so the first report after upgrading needs a scan on this
  release.

### Changed

- **The status report gives the update size in words beside a status pill.** A "Major" pill next
  to "Security only" or "Up to date" read as a second status. After a status pill the row now
  reads "major update available"; with no status pill the "Major", "Minor" or "Patch" pill stays.
- **"Security only" says until when.** The pill for a PHP or Laravel version that only gets
  security fixes now reads "Security fixes until Feb 2027", from PHP's published lifecycle or
  Laravel's yearly release cadence. Audits from before this release read "Security fixes only"
  until the next scan.
- **"End of life" says when security fixes ended.** The status report's red pill now reads
  "Security fixes ended Dec 2025", and the utility shows "8.1.34 → 8.6.0 (security fixes ended Dec
  2025)" instead of "(EOL)", which clients didn't understand. Without a stored date it
  reads "No security fixes". The dashboard widget keeps it short: "EOL 8.1.34 → 8.6.0" in red, and
  "EOL Feb 2027 · 12.40.0 → 13.46.0" in amber for a version that only gets security fixes.
- **The utility says when security fixes end.** A version that only gets security fixes reads
  "12.40.0 → 13.46.0 (security fixes until Feb 2027)" in amber, as the status report does.
- **The PHP security pill carries the severity.** "8.5.11 → 8.5.12, critical" read as part of the
  version. The version line is now just "8.5.11 → 8.5.12" and the pill reads "Critical security
  update". The "check with host" note names the severity instead ("your host may have backported
  this critical security fix").

### Fixed

- **A fully patched PHP no longer reads as out of date in the status report.** PHP is compared
  with the newest branch, so a site on the latest patch of its own branch (8.5.13 with 8.6.0 out)
  showed only "Major, update available", which read as unpatched. The row now shows "Up to date"
  before the major update. An end-of-life branch is never shown as up to date. A PHP behind on
  its own branch now shows "Patch" pointing at that branch's latest release (8.5.12 → 8.5.13)
  instead of "Major" pointing at the newer branch, as the patch is the step to take first.
- **The utility's PHP row is judged on its own branch too.** A fully patched PHP reads "8.5.13 →
  8.6.0 (up to date on 8.5)" in green, one behind on its branch points at that branch's patch, and
  a security update points at the fix ("8.5.11 → 8.5.12 (critical security update)") rather than
  the newest branch. The "Security:" prefix on Statamic and Laravel rows is now "(security
  update)" after the version.
- **PHP's "behind" count only counts patches on its own branch.** Releases on newer branches were
  counted too, so 8.5.12 with 8.5.13 and 8.6.0 out read "2 behind", and a fully patched 8.5.13
  read "1 behind" beside "Up to date". 8.5.12 now reads "1 behind" and 8.5.13 shows no count. A
  newer branch is a separate upgrade, already called a major update. Audits stored before this
  release recount without a new scan.

## [3.1.0] - 2026-11-02

### Added

- **PHP security updates are flagged, with their severity.** PHP was only compared with the
  newest release, so a site one patch behind a security fix read as a routine "patch update
  available". Sentinel now reads PHP's published security advisories on GitHub, and when the
  site's PHP is older than a release that fixes one, such as PHP2Shell in October 2026, the PHP row
  in the widget, utility and status report shows a security update with the fix and its rating
  ("8.5.11 → 8.5.12, critical"). The utility lists each advisory, and the update report says
  "Security fix applied" once PHP is updated, which clears the flag without a scan. Sites on
  Ubuntu's or Debian's own PHP packages, which backport fixes without changing the version number,
  get a "check with your host" note instead. Each scan makes one request to `api.github.com`,
  which sends nothing about the site; `SENTINEL_PHP_SECURITY_CHECK=false` turns it off.

### Changed

- **The update report's opening says what was updated.** Under "Your Statamic website has been
  updated." it now reads, for example, "50 npm packages (1 major, 7 minor, 42 patch) and 20
  Composer packages (1 major, 5 minor, 14 patch) updated since the last report, including Statamic
  6.35.0 → 6.36.0."
- **The Plan Summary opens with the period and the size of the updates.** "Since your Core
  package started on 14 Jan 2026, your site has received 171 updates." now reads "In the last 10
  months d3creative.uk has received 171 updates (1 major, 7 minor, 42 patch).", rounded to the
  nearest month. The plan's name moves to the header ("Core package summary").

### Removed

- **The status report's opening summary.** "Your website is running Statamic 6.36.0. The latest
  version is 6.39.0." and "Your Statamic website needs attention." repeated what the rows below
  already show, so the report now starts with its "Did you know?" paragraph and the rows.
- **The Plan Summary's note on where Sentinel's records start.** "Sentinel's records for this site
  start on 5 May 2026, so updates made before then aren't included." is no longer shown.

## [3.0.0] - 2026-10-09

### Fixed

- **The status report's greeting could hide urgent problems.** When Statamic itself was up to date,
  the email opened with "the latest version" and never mentioned vulnerabilities, an
  end-of-life platform or a licence problem elsewhere. Those now follow the greeting, each named
  ("A security update is available for Laravel. PHP 8.1 has reached end of life."), and a Statamic
  update that includes a security fix says so. A Statamic patch release that isn't a security fix
  is called one ("1 patch version behind, not urgent").
- **Turning off activity tracking kept showing, and keeping, the activity already recorded.** With
  `SENTINEL_TRACK_ACTIVITY=false` the Users tab now drops its Status column and the stored activity
  is deleted. Activity older than 30 days also stops showing on a quiet site, rather than waiting
  for the next user to be recorded.
- **Private packages were compared with public packages of the same name.** A package installed
  from a path or VCS repository, or an npm scope served from a private registry, was looked up on
  Packagist, npm and the Statamic marketplace by name, so whoever owned that name publicly decided
  the "latest version" Sentinel showed, and could flag it as a vendor security update. These
  packages are now recognised and listed as not checked. A new `private_packages` config setting
  covers Private Packagist, Satis and private npm registries, and keeps those names out of the
  vulnerability lookup too.
- **The utility and every report, schedule, note, preview and freeze action failed on sites that
  store users in a database.** They checked for a super admin on the login guard's user, which on
  those sites is the app's own user model rather than a Statamic user, so each returned an error
  for everyone. If that model had an `isSuper` query scope, the check passed for any Control Panel
  user instead. Every check now goes through Statamic's user, and users who are super admins
  through a role now count as one, matching Statamic.
- **A full disk could wipe Sentinel's saved data.** When the server ran out of space mid-save, the
  half-written file replaced the old one (or the old one was deleted), and the save still reported
  success: history, the sent log, notes, schedules or a scheduled freeze could vanish. A failed
  save now leaves the previous file in place and reports the error.
- **One failed email could empty the sent log.** A mail server error containing non-UTF-8 text
  made the log unwritable, and it was saved as an empty file. Such text is now stored with a
  replacement character.
- **Cancel and Mark complete reported success when the update record couldn't be removed.** The
  freeze then carried on (banner, heads-up email, activation). They now report the failure.
- **Scan now and Refresh failed on hosts that restrict PHP's file access (`open_basedir`).**
  Looking for npm settings in the server user's home folder raised an error there, so every scan
  started from the Control Panel failed. That check is now skipped when the folder can't be
  read, and any scan that does fail keeps the previous report and returns to the page instead of
  showing an error.
- **An unreadable `package-lock.json` read as "not found", and the next update report said every
  open npm vulnerability was resolved.** A lock file can be valid for npm but not for PHP's JSON
  decoder: a field copied from any installed package's manifest (such as an odd character in its
  licence), merge-conflict markers, or a byte-order mark. npm checks then switched off without
  warning. Now the check shows as failed, the report keeps the previous figures, and
  `sentinel:scan` exits with an error. Byte-order marks and deeply nested fields are now read
  normally. The same applies to `composer.lock`.
- **On Statamic 6 the freeze banner didn't appear on large pages.** Statamic 6 puts the whole page
  into one attribute of its Control Panel shell, and on pages over about 1 MB (large entries, or
  Sentinel's own report with a long history) the check for that shell gave up, so editors opening
  such a page saw no update banner. The check no longer depends on page size.
- **The update-scheduled email could name the wrong website.** With Statamic's default site URL
  (`/`), the site name in the email came from the address of whichever Control Panel request
  happened to send it. Someone browsing through another address (or deliberately faking one)
  could have that address appear in the email to your client. Emails now always use the site's
  configured address (`APP_URL`).
- **Email previews are sandboxed.** Previews, including stored copies of sent emails, load inside
  the Control Panel, so a fault in an email template could in principle have run script there.
  They now load in a sandbox where no script runs, whether opened in the preview window or
  directly. Nothing exploitable was found; this is a safeguard.
- **On Statamic 6 the freeze banner only changed when the page was reloaded.** Statamic 6 moves
  between Control Panel pages without reloading, so editors who already had it open never saw the
  amber "update in progress" banner when the freeze started, or the green one when it finished.
  The banner now updates as they move between pages, and turns amber at the start time even if
  they stay on one page. It never reloads the page or polls in the background, so unsaved edits
  are safe and idle sessions still time out as before.
- **A bad answer from the vulnerability database could hide or downgrade issues.** A response that
  wasn't a real answer (for example a network page in its place) read as "no vulnerabilities", a
  cut-off advisory was stored as "unknown severity, no fix" until the advisory next changed, and a
  very long result was counted only up to its first page. These now count as a failed check, or
  are fetched again on the next scan.
- **A damaged schedule file could stop every `artisan` command.** Sentinel registers its
  scheduled tasks while the console starts up, and an unexpected value in its saved schedule threw
  an error there, which stopped `schedule:run`, queue workers and migrations along with it. Bad
  values are now ignored, and nothing Sentinel registers can stop the console.
- **A crash mid-task could pause Sentinel's scheduled tasks for a day.** If `schedule:run` was
  killed while one was running (a deploy or server restart), Laravel's default overlap lock kept
  the task from running again for 24 hours. Freeze checks now recover after 10 minutes, scans and
  status reports after 2 hours.
- **A Packagist or npm outage looked like everything was up to date.** If a package registry was
  down or rate-limiting during a scan, Sentinel reported "0 updates available", the status email
  said "Up to date" (and could claim Statamic was on the latest version), and the update history
  recorded a false drop. Now the check shows as failed in the Control Panel and the email, the
  history keeps the previous figures, and `sentinel:scan` exits with an error. Packages that
  aren't on the public registry still don't count as a failure.
- **The update report could repeat an old report.** A scan where only package versions changed
  (for example updates within the same major version), or where one vulnerable package was
  swapped for another, left every total the same, so it wasn't recorded and the next update report
  described the previous changes instead. Those scans are now recorded.
- **Content Freeze emails were reported as sent when they'd only been queued.** On sites that send
  mail through a queue worker, the Notify tab and Mark complete said the email had been sent when
  it was still waiting for the worker. They now say "queued" there. The Notify tab also says the
  amber banner appears at the start time, since the blue planned-work banner already shows from
  the moment an update is scheduled.
- **A damaged data file was silently replaced.** If one of Sentinel's saved files (history, sent
  log, notes, user activity, freeze history) couldn't be read, it was treated as empty and the next
  save overwrote it with just the newest entry. A damaged file is now kept beside it as
  `<name>.corrupt-<date>` (and logged) before a fresh one is started, and if a file can't be read
  at all, the save is skipped and the file left alone.
- **Refresh could look like it did nothing.** If the cache refused to store a new scan (for
  example a cache file created by another server user, or a cache with an item size limit such as
  DynamoDB on Laravel Vapor) but still held the previous one, Sentinel kept showing the old results.
  It now notices the saved copy is newer and shows that, and stops retrying a cache that won't take
  the scan.
- **Content Freeze emails could go to clients more than once.** The update-scheduled email was
  sent before Sentinel saved that it had been, so if the save failed (for example storage the
  scheduler couldn't write to) every minute's check sent it again; a slow mail server could also
  outlast the lock and let a second check send it. Mark complete had the same shape for the
  all-clear. Sentinel now records that it's sending before it sends, sends nothing if it can't, and
  a second click on Mark complete can't send a second all-clear.
- **A failing mail server was retried on every Control Panel request.** If the update-scheduled
  email couldn't be sent, every page view by any editor tried again. It now retries once a minute,
  and the Notify tab says the email hasn't gone yet.
- **Two updates scheduled at the same moment could both report success**, with one silently
  replacing the other. Scheduling (and deleting a past update) now waits its turn like every other
  update action.

### Changed

- **The status report's opening drops the "Hi,"** and reads "Your website is running Statamic
  6.26.0. The latest version is 6.35.1." (or "…6.35.1, the latest version.").
- **The status report labels each Statamic, Laravel and PHP update as Patch, Minor or Major**, with
  "update available" beside it, instead of one "Update available" pill for everything. A routine
  patch no longer looks the same as a feature release, and a major gap is no longer worded
  differently from the rest. A security update overrides the tier and shows on its own.
- **The Statamic row in the status and update reports shows the Statamic icon**, taken from the
  site's installed Statamic and embedded in the email, so nothing is loaded from elsewhere when it's
  opened.
- **Fixed vulnerabilities show as security updates in the update report's package lists.** Any
  package update that fixed a vulnerability, including one pulled in by another package, is marked
  "(security update)" with the versions it moved between, instead of being repeated in a separate
  resolved list. The Vulnerabilities section now lists only new and still-open issues, and doesn't
  appear when there are none.
- **The developer link now carries UTM parameters**, including the site's domain, so D3 Creative,
  or an agency using `SENTINEL_DEV_URL`, can see which visits came from Sentinel. Nothing is sent
  unless someone clicks, and UTM values already on the configured URL are kept.
- **Setting only `SENTINEL_DEV_NAME` no longer keeps D3 Creative's link and support email.** A
  white-label name now stands alone; set `SENTINEL_DEV_URL` and `SENTINEL_DEV_EMAIL` for a link and
  the "Need help with your website?" button.
- **Scans give up faster on a service that's down.** Each request now waits at most 4 seconds to
  connect, and once a service has refused a connection during a scan, Sentinel doesn't wait on it
  again. With every service unreachable, a scan that took about 40 seconds now takes about 12.
  Sentinel also no longer follows redirects from the services it checks (none of them use them).
  If a scan is cut off by a server time limit, Scan now works again straight away instead of
  after five minutes.
- **Statamic marketplace checks run together.** Sentinel looked up each outdated addon on the
  Statamic marketplace one after another; they now go out at once, and a marketplace that refuses
  connections is skipped for the rest of the scan. With statamic.com unreachable and seven addons
  to check, that part of a scan drops from about 35 seconds to a few.
- **Faster vulnerability checks on large projects.** Sentinel sends packages to the vulnerability
  database in batches of 500, and waited for each batch before sending the next. They now go
  together: about 1 second instead of 5 for a project with 3,000 npm packages.
- **Scans can't run out of memory on an oversized response.** Sentinel read every response whole,
  however large; a few big npm registry documents could exhaust PHP's memory and kill the scan.
  Responses over 10 MB are now skipped (the update shows as "Unchecked"), and large documents are
  released as soon as they've been read.
- **Smaller queued report emails.** A queued status report carried the full scan (every advisory
  and package) twice, though the email only shows totals, which could exceed a queue's size limit
  (beanstalkd's is 64 KB) on a site with many advisories. It now carries just what the email shows,
  once. Stored send errors are also kept short, so one that quoted the whole message no longer
  bloats the Sent list.
- **A lighter dashboard.** Each time the dashboard or the Sentinel page loaded, Sentinel re-read
  `composer.lock` (twice) and all of `package-lock.json` to check whether anything had been updated
  since the last scan. It now skips that when neither file has changed since the scan.
- **Scan history is capped at 500 entries** as well as a year, and a failed Statamic licence check
  no longer adds an entry of its own. Users without super admin access no longer load the
  history, sent emails and schedules behind the scenes, since they can't see those tabs.
- **The Users tab lists Control Panel users only.** It listed every user on the site, front-end
  members included, and looked each one up on every load, which got slow on membership sites.
  On sites with more than 500 users it now lists the Control Panel users active in the last 30
  days, plus you.
- **A much lighter Sentinel page.** Every delete button and note editor carried its own copy of the
  same script, and the History tab listed a whole year of changes. Those now share one script,
  and History shows the 50 most recent changes (the reports still use them all). On a site with a
  year of daily changes and 100 vulnerable packages, the page drops from about 2.5 MB to 0.7 MB.
- **Fewer background processes.** The two every-minute Content Freeze checks used to start a
  full `artisan` process each, every minute, even with no update scheduled. They now only run
  when a freeze is actually due to change.
- **The Statamic licence key was visible to Sentinel users who aren't super admins.** When the
  licence needed renewing, the "View renewal date" link (whose address contains the licence key)
  showed to anyone with Sentinel access. It now shows only to super admins and users who can open
  Statamic's own Licensing utility, which is where Statamic shows the key.
- **Opening a report preview could start a full scan.** Before the first scan, the preview links
  ran one, bypassing the limits on Scan now (and a link on another site could open them for a
  signed-in super admin). Previews now only show the last scan, or ask you to run one first.
- **A malformed link could break the dashboard or the Notify preview.** Adding `[]` to the Scan
  now or preview parameters in the address bar caused a server error. They're now ignored.

### Removed

- **Support for Statamic 3.3 and 4.x, PHP 8.0 and 8.1, and Laravel 8 and 9.** Sentinel now needs
  Statamic 5 or 6 on PHP 8.2 or later. Statamic 3 and 4 no longer get security fixes: none of the
  2026 Statamic security advisories has a fix on either, so a site on them is exposed whatever
  else it runs. PHP 8.1 lost php.net security support at the end of 2025. Sites on those versions
  stay on Sentinel 2.x (Composer won't offer them 3.0), which keeps working but gets no further
  releases.

## [2.4.0] - 2026-10-06

### Added

- **Notes on packages.** Super admins can add a note to any package in the Security issues list,
  for example on `tailwindcss` to explain why `braces` can't be updated until a move to Tailwind v4.
  The update report lists each vulnerable package under the counts with its note underneath, while
  the issue is new or still open, so a client reads the reason rather than just a red count.
- **The update report names the parent package.** Vulnerable packages that come in through another
  dependency are grouped under it, e.g. "braces, postcss-selector-parser via tailwindcss", so it's
  clear which dependency needs the update. After updating Sentinel, hit **Refresh** once so the
  report that's already waiting picks this up.
- **The update report lists issues that are still open.** Alongside "resolved" and "new", the
  Vulnerabilities row shows "N still open" with the packages affected, so every update report
  says what's outstanding and shows any note explaining it, not just the report where the issue
  first appeared.

### Changed

- **The update report's opening counts only unexplained issues as needing attention.** It read
  "new security issues need attention" even when every issue had a note explaining it. It now
  counts new and still-open issues without a note ("…but 1 vulnerability needs attention. 1 more
  has a note below."), and when all of them have notes it says so instead ("…has been updated.
  2 vulnerabilities have notes below.").

### Fixed

- **The update report's pills are all the same height.** The Composer and npm summary pills were
  inline, so they sat shorter than the Statamic, Laravel, PHP and licence pills beside them.
- **The update report's vulnerability counts match the packages listed.** They were the change in
  each ecosystem's total, so a fixed issue and a new one cancelled out: "2 resolved, 3 new" read as
  "1 new", and a one-for-one swap read as "No changes detected".

## [2.3.0] - 2026-09-17

### Added

- **Scheduled scans (opt-in).** Set `SENTINEL_SCAN_SCHEDULE` to `daily`, `weekly` or a cron
  expression to have Sentinel scan unattended through Laravel's scheduler. Off by default.
- **Desktop / Phone toggle on email previews.** Every preview in the utility (status, update and
  Plan Summary reports, sent emails, and the Notify emails) can switch to a 375px phone width,
  which applies the emails' own phone layout, so you can check it without sending a test.

### Changed

- **The status email opens like a message.** It now reads, for example, "Hi, your Statamic
  installation is running version 5.73.2. The latest version is 6.33.0. That's 84 versions behind."
  instead of "Your Statamic website needs attention", as plain text rather than a coloured box.
  Underneath, a short "Did you know?" explains that a site is several pieces of software (Statamic,
  Laravel, PHP and smaller packages), each with its own updates. The update report's opening line
  is plain text too.
- **Security issues lead the status email's package rows.** When Composer or npm has security
  issues, the row shows just the security issues pill instead of "20 updates available" beside it,
  since the two counts measure different things and read as a contradiction side by side. Rows
  with no issues still show the updates count as their pill.
- **Report emails have a calmer, stacked layout.** In the status, update and Plan Summary emails:
  - Pills sit under each row's description at every screen width, instead of in a right-hand
    column that squeezed the description onto several lines. Package lists in the update report
    stay on one line.
  - Statamic, Laravel and PHP show their version beside the title, and "Major version behind" is
    always their first pill.
  - Row titles and descriptions are a size larger, a thin line separates each row, and pills use
    medium-weight, slightly smaller text.
  - Patch updates (e.g. PHP 8.5.7 → 8.5.10) get an "Update available" pill like other updates.
- **Tab links match their names:** Notify is now `#notify` (was `#content-freeze`) and Plan Summary
  is `#plan-summary` (was `#maintenance-report`).
- **Lighter scans.** Every registry request now asks for gzip (Packagist's laravel/framework
  feed drops from about 1 MB to 100 KB). The Statamic and Laravel Packagist feeds are downloaded
  once per scan instead of twice. Statamic marketplace security lookups now only run for
  `statamic/cms` and Statamic addons, instead of one request per outdated Composer package that
  was never going to be on the marketplace.
- **Vulnerability details are cached between scans.** Sentinel keeps a small summary of each
  OSV advisory and only refetches it when OSV reports it as new or changed. On a stale test
  site that cut a repeat scan from 270 requests to 41, and from about 6s to under 4s.
- **`ContentFreezeService::markNotified()` and `activate()` are now protected.** They're internal
  state transitions and must run under the freeze lock; use `tickNotifications()`,
  `tickActivations()`, `complete()` and `cancel()` instead.
- **Major version gaps get their own pill in the report email.** Statamic, Laravel and PHP rows
  a major version behind now show a solid red "Major version behind" pill (replacing "Outdated").
  It sits alongside "Security update" / "End of life" instead of being hidden by them, so a
  security flag no longer implies the fix needs the major upgrade.

### Security

- **Scans could be triggered by anyone who could see the dashboard, from any link.** Scan Now and
  Refresh ran a full scan (up to a few hundred outbound requests, inside the page load) for any
  request with `?d3_refresh`, including one started from another site while you were logged in,
  as often as it was loaded. A manual scan now needs Sentinel access and a link tied to your
  session, and runs at most once a minute with no two at the same time.
- **The dashboard widget now requires Sentinel access.** It shows the site's vulnerable packages,
  so users without the `access sentinel utility` permission (or super admin) no longer see it.
- **Hardening.** Sentinel's delete endpoints only accept super admins and their own delete action,
  rather than any registered action. The freeze banner, freeze check and activity tracking only run
  for users with Control Panel access, not any signed-in user (such as a front-end member).
- **Script injection through a CP user's name.** Statamic compiles the Control Panel's
  server-rendered utility and widget HTML as a Vue template (3.3-5 through the page shell, 6 through
  its dynamic HTML renderer), and Blade's escaping doesn't touch Vue's `{{ }}` syntax. A CP user
  could set their own name to a Vue expression and have it run in the browser of any super admin
  who opened Sentinel (the Users tab lists every user's name). The utility and widget now opt out
  of Vue compilation with `v-pre`.

### Fixed

- **Report emails clipped text on phones.** On narrow screens each row cell became full width plus
  its padding, so the right edge of descriptions (e.g. "runs everythi") was cut off by the rounded
  card. The cells now include their padding in that width.
- **Blocked npm updates missed on large packages.** The publish-time lookup fetched each
  package's full registry document, which for vite (about 39 MB) and tailwindcss (about 11 MB)
  timed out, so fresh releases showed as installable while npm's `min-release-age` guard was
  still refusing them. Sentinel now reads the publish time from the `/latest` manifest it
  already fetches, and only falls back to the full document when that's missing. If neither
  lookup works, the update is still listed but marked **Unchecked**, rather than looking
  installable.
- **Saved data stopped updating on Laravel 8 (Statamic 3.3).** Laravel 8's filesystem refuses to
  move a file over an existing one, so after each file's first write, the scan history, sent log,
  schedule, plan settings, user activity and Content Freeze state all silently stopped saving. The
  worst effect: a scheduled freeze never advanced past its heads-up, so the heads-up email was sent
  again every minute. Files are now replaced with a native atomic rename, and each write uses its
  own temp file so two overlapping saves can no longer wipe the sent log.
- **Content Freeze races that duplicated emails or revived a finished freeze.** Clicking Mark
  complete or Cancel while the heads-up email was sending could bring the freeze back, so its
  banner came on later and a second completion sent a second all-clear. The every-minute commands
  also skipped the lock the CP-request tick used, so both could send the heads-up email, and two
  admins completing at once each sent an all-clear. Every freeze state change now runs under one
  lock; Complete and Cancel wait briefly for an in-flight send and then re-check the freeze.
- **A vulnerability database outage looked like a clean site.** If OSV rate-limited or errored
  (429 / 5xx), the scan reported no vulnerabilities and cached that result. It now reports the
  check as failed. A failed check also no longer writes zeros into history, which made the update
  and Plan Summary reports claim every issue was resolved and then re-introduced on the next good
  scan; history keeps the previous figures for that ecosystem instead.
- **Nested npm packages were never checked for vulnerabilities.** A package installed inside
  another package's `node_modules` was sent to the vulnerability database under its whole install
  path, which never matches, so an older vulnerable copy deep in the tree went unreported (on one
  test site, a nested `qs` with its own advisory). npm aliases are now checked under the real
  package name, workspace folders are no longer sent as packages, v1 lockfiles are walked in full,
  and an advisory affecting two installed versions of a package is counted once.
- **Back button showed the wrong page after switching Sentinel tabs on Statamic 6.** Switching tabs
  cleared the browser history state that Statamic 6 uses to restore pages, so going to another CP
  page and pressing Back changed the URL but left that other page on screen.
- **Advisories without a GitHub severity were always "Unknown".** The fallback looked for a
  numeric score that OSV's CVSS vectors never contain. Sentinel now computes the CVSS 3.x (or 2.0)
  base score from the vector to place those advisories in Critical / High / Medium / Low. CVSS 4.0
  vectors are still reported as Unknown.
- **Stale security flags after a partial update.** Between scans Sentinel checks the installed
  versions, but a security flag, "N behind" count and support status only cleared when you
  updated all the way to the latest release. Updating past the security fix (but not to the
  newest version), or upgrading PHP or Laravel to a supported branch, kept the old warning until
  the next scan. Scans now store the version each fix arrived in, the newer releases and PHP's
  branch dates, so those details update as soon as the lockfile or runtime changes.
- **Branch installs were always outdated, with false security warnings.** A Composer package
  installed from a branch (`dev-main`, `2.x-dev`) always showed as outdated and picked up a vendor
  "security update" from every marketplace release. The vulnerability database also matched it
  against every old advisory (`laravel/framework` at `dev-master` returns 12). Branch installs are
  now left out of the update, vendor and vulnerability checks, since none of them can be compared
  with a release.
- **End-of-life versions didn't say so.** The version rows checked for an available update before
  end of life, and PHP always has a newer release, so an EOL PHP only ever showed as outdated. The
  widget also printed just the newest version, in red, so it looked like the site was already on
  it. Both now show the installed version, the latest version and "(EOL)" together.
- **The widget and full report disagreed on security issues.** The widget counted vendor-flagged
  security releases, but the report only listed them when the vulnerability database found
  nothing. With both present, the widget might say 3, the report 2, and the vendor release wasn't
  listed anywhere. The report now includes them in its count and lists them under the advisories.
- **Plan Summary figures.** A routine update to a package with an unfixed advisory counted as a
  security update; it now only counts when the update resolved at least one advisory. A plan start
  date after the latest scan no longer prints a date range that runs backwards. When a plan
  started before Sentinel's oldest kept record (history is kept for a year), the email now says
  where the records start instead of silently undercounting.
- **"Too Many Attempts" after a few clicks.** All of Sentinel's rate-limited actions shared one
  counter per user, each checked against its own limit, so opening a few previews and saving the
  schedule could block the next Send. Each action now has its own counter.
- **Page loads could hang on a Content Freeze email.** The freeze check ran inside every Control
  Panel request, including the login page, so on a site sending mail synchronously the request that
  reached the notification time waited for the email to send. It now runs after the page has been
  delivered, only for signed-in users, and skips the check entirely when no freeze is due.
- **Small layout glitches in the Control Panel.** Sending spinners, the schedule's day pickers and
  the "Send anyway" notice lost their spacing and alignment once shown. On Statamic 6, each visit to
  Sentinel also added another URL-change listener that was never removed. A sent-email record
  missing its id no longer breaks the whole page.
- **Accessibility and small screens.** Keyboard focus is visible again on inputs and help buttons,
  email fields have labels for screen readers, tabs and dialogs are properly announced, and the
  tab bar and send forms wrap instead of overflowing on phones.
- **Content Freeze details.** The schedule form's default notification time was usually too soon
  to pass the 5-minute minimum, so a first attempt with the defaults failed. The green "update
  complete" banner now only appears for 7 days after completion instead of indefinitely (it came
  back every 30 days). Expected duration is capped at 60 days, where an absurdly large value
  previously broke the heads-up email. The README and USAGE descriptions of the banners are
  corrected.
- **Scan edge cases.** Composer packages with a dot in their name (like `mtdowling/jmespath.php`)
  are now checked for updates. npm aliases (`"vue2": "npm:vue@^2"`) are checked against the real
  package, and local, workspace and git dependencies are no longer looked up on the registry. If
  the cache backend is unavailable, the Control Panel reads the last scan from disk instead of
  erroring. `php artisan sentinel:scan` now reports a failed vulnerability or update check and
  exits non-zero.
- **Report sending details.** A forced resend of the update report is dated by the scan it
  describes rather than the day it's sent. The "Invalid address" message now always names the
  address it rejected. Malformed form data returns a validation message instead of a server error.
  Scheduled status reports are sent once even when several servers run the scheduler, and a
  failed send-log write no longer leaves an orphaned email snapshot on disk.

## [2.2.1] - 2026-07-27

Released under the tag `v2.2.1` (this section was first published as 2.1.1).

### Added

- **Users tab (who's online).** A new super-only tab in the utility lists every CP user with a live
  status (green dot + "Active ..." when seen within the online window, else "Last seen ...") and
  their last login. Statamic has no built-in "online users" concept, so a lightweight CP middleware
  records each authenticated user's last-active time (throttled to ~1 write/min per user, persisted
  so it survives `cache:clear`). Disable with `SENTINEL_TRACK_ACTIVITY=false`; tune the window with
  `SENTINEL_ONLINE_WINDOW` (minutes, default 5). Only timestamps are stored - no IP/user-agent.

### Fixed

- Plan Summary email header now dates from the plan start rather than the earliest recorded scan,
  so the "5 May 2026 to ..." range matches the "since your plan started on ..." intro line.

## [2.1.0] - 2026-07-24

### Added

- **Statamic Licence Status** on the dashboard widget, the utility page, and the status and
  update emails - a colour-coded pill reading Licensed / Renewal due / Not licensed / Trial /
  Free edition / Unverified, read from Statamic's cached Outpost data (Statamic 3.3-6, offline in
  the normal case), with a deep link to the statamic.com account when a renewal is due. Statamic
  exposes a needs-renewal signal rather than a calendar date, so the raw licensed version range is
  not shown to clients.
- **Blocked npm updates.** Reads `min-release-age` from `.npmrc` and flags updates npm is holding
  back with a "Blocked" pill and an "available in N days" countdown on the utility page. Pure PHP
  (never shells out to npm) and fails open, so a genuine update is never hidden.
- **Plan Summary report.** A new utility tab and on-demand email summarising the maintenance
  delivered since a plan's start date: how many times Statamic, Laravel and PHP were updated, the
  total Composer and npm package updates, and how many were security updates (with a critical/high
  breakdown). Plan name, start date and expiry date are saved settings; preview and send on demand.

### Changed

- History snapshots now also record each vulnerable package's highest severity (additive,
  forward-only) to power the Plan Summary's critical/high breakdown.

## [2.0.9] - 2026-07-02

### Added

- "N behind" release counts on the Statamic, Laravel and PHP version cards, mirroring the core
  Updater. Counts stable releases newer than what's installed (across majors); hidden when up to
  date.

## [2.0.8] - 2026-07-02

### Changed

- Security Issues rework: transitive (indirect) packages are nested under the direct dependency
  that pulls them in; one row per package with inline CVE/GHSA codes linking to the OSV record
  (High/Critical highlighted red, the rest grey); icons and severity pills removed; pills reserved
  for alert states only (security/EOL); remaining blue update indicators recoloured to neutral.

### Fixed

- CVE hover underline now applies under Statamic 6 (style injected into `<head>` to survive CP
  content extraction).

## [2.0.7] - 2026-07-01

### Changed

- Content Freeze renamed to **Notify** in the CP: the tab, schedule heading/button ("Schedule
  update"), window fields ("Update starts" / "Update ends"), history list ("Past notifications"),
  and all dialog/toast copy. User-facing wording only - routes, the `ContentFreezeService`, the
  `sentinel:freeze:*` commands, the `#content-freeze` anchor, stored keys and config are unchanged.

## [2.0.6] - 2026-07-01

### Added

- Heads-up email shows a "Statamic maintenance ends" box (the end time, styled like the "starts"
  box) beneath the timeframe sentence, when an end time is set.

### Changed

- Freeze times are picked with a date field plus a `type="time"` input that steps in 15-minute
  blocks, replacing the free datetime input; defaults snap to the next 15-minute boundary (times are
  still parsed at full precision server-side).
- Freeze times show timezone letters (e.g. `BST`) only when `SENTINEL_FREEZE_TIMEZONE` is set;
  unset (the default), they render in the app timezone without the abbreviation.

## [2.0.5] - 2026-07-01

### Fixed

- The Content Freeze **Preview heads-up email** now reflects the times and expected duration
  currently entered in the schedule form, instead of a fixed "now / +3 hours / 30 minutes"
  placeholder.

## [2.0.4] - 2026-07-01

### Added

- Content Freeze: optional "Freeze ends at" time and an "Expected duration" (minutes, hours, or
  days), surfaced in the heads-up email (e.g. "The update should only take up to 30 minutes, however
  a 3 hour window has been allowed..."). An end time before the start is warned about inline and
  rejected server-side. Both are informational and do not auto-end the freeze. The email eyebrow is
  renamed to "Notification of Planned Work".

## [2.0.3] - 2026-07-01

### Fixed

- On multisite installs, the Status/Update report emails, the Content Freeze heads-up / all-clear
  emails, and their CP previews reference **every** site rather than only the primary (hosts listed
  comma-separated in headers and subjects). Single-site installs render exactly as before.

## [2.0.2] - 2026-07-01

### Fixed

- The Sent Emails log no longer reports a report as **Sent** when the send actually failed. The send
  now runs inside a queued job (`SendSentinelMail`): a record starts as **Queued** and flips to
  **Sent** only after the transport accepts the message, or **Failed** (with the error) if not.

## [2.0.1] - 2026-07-01

### Fixed

- A refresh/scan no longer 500s when an upstream API (Packagist, the npm registry, or OSV) is
  briefly unreachable. `Http::pool()` returns a `ConnectionException` (not a `Response`) in a failed
  slot, which the old `->ok()` guard called into; all pool consumers now type-check the slot via a
  shared `isOkResponse()` helper. Adds regression coverage.

## [2.0.0] - 2026-06-30

### Changed (breaking)

- Config renamed `sentinel` -> `statamic-sentinel` (and `config/sentinel.php` ->
  `config/statamic-sentinel.php`) to match Statamic's addon-slug convention. **Env var names are
  unchanged**, so no `.env` edits are required; host code reading `config('sentinel...')` must
  switch to `config('statamic-sentinel...')`.

### Changed

- Branded for D3 Creative by default - the widget, utility and report emails attribute to D3
  Creative with no config. White-label via `SENTINEL_DEV_*`, or disable entirely with
  `SENTINEL_BRANDING=false`.
- One-off report fields pre-fill with the recipients used last.
- Status and update report emails stack their rows on mobile.

### Fixed

- Non-super users with the `access sentinel utility` permission no longer hit a `403` on the report
  preview; they now see a read-only Current view plus Refresh, with the super-only tabs hidden.
- Developer attribution survives `php artisan config:cache` when the config is published.

## [1.1.4] - 2026-05-26

### Changed

- The cached audit reconciles against live platform versions and lockfiles on every read, so the
  widget/utility stop showing a red "security update available" pill for a release already installed
  via `composer update`; outdated lists are pruned the same way (no HTTP).

### Fixed

- Freeze banner: a dismissed banner no longer flashes on page load, and hiding it clears the CP
  header/main/nav offsets instead of leaving them stuck.

## [1.1.3] - 2026-05-20

### Fixed

- Freeze notification email copy and header.

## [1.1.2] - 2026-05-20

### Changed

- The vendor security badge expands into a package list.

## [1.1.1] - 2026-05-20

### Changed

- The widget "View Report" button now respects the `access sentinel utility` permission, so editors
  without utility access no longer see a link that 403s.
- Trimmed the redundant preamble from the freeze notification email and the CP "learn more" modal.

## [1.1.0] - 2026-05-20

### Added

- **Content Freeze workflow**: coordinate Statamic update windows from a new utility tab - schedule
  a heads-up email, show a CP-wide banner through the work (upcoming/active/complete), and send an
  all-clear when done. State machine driven by an every-minute scheduler plus a request-time
  fallback; banner injection works across Statamic 3.3-6; CLI parity via `sentinel:freeze:start` /
  `:complete`; configurable display timezone via `SENTINEL_FREEZE_TIMEZONE`.
- **Vendor security check**: cross-references installed Statamic addons against the Statamic
  marketplace API for known advisories, alongside the existing OSV results.

### Changed

- Update report lists per-package vulnerability names so recipients see what resolved between
  snapshots.
- Email status reports queue rather than block the request, with hardened dispatch.
- Email report headlines split into a title and detail subline.
- Row deletion across History, Sent and Freeze History routes through Statamic's Action endpoints.

### Fixed

- Audit refresh is F5-safe: a stuck or partial scan no longer serves a half-built audit to the next
  CP load.

## [1.0.7] - 2026-05-07

### Fixed

- PHP version-bump tier fix; scan-scope documentation.

## [1.0.6] - 2026-05-07

### Changed

- Replaced the support email with a contact-page URL.

## [1.0.5] - 2026-05-07

### Added

- Surface major-version drift for PHP in the status email.

## [1.0.4] - 2026-05-07

### Changed

- Persist the audit to disk so scans survive `cache:clear`.

## [1.0.3] - 2026-05-07

### Added

- Maintenance CTA in the email report.

### Changed

- Faster scans and further email polish.

## [1.0.2] - 2026-05-06

### Changed

- Email report polish.

## [1.0.1] - 2026-05-05

### Changed

- Refined the addon description and README intro.

## [1.0.0] - 2026-05-05

### Added

- First public release: status and update reports, scheduled sends, OSV vulnerability scanning, and
  configurable branding.

## [0.1.0] - 2026-05-01

### Added

- Initial release.
