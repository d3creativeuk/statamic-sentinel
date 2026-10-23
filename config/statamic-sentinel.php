<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Branding / developer attribution
    |--------------------------------------------------------------------------
    |
    | Out of the box Sentinel is branded for D3 Creative - the CP widget,
    | utility footer, and report emails attribute to D3 Creative, link to the
    | managed-maintenance service, and add a "Need help with your website?"
    | mailto button. No configuration is required for this default.
    |
    | Agencies installing Sentinel on a client site have two options:
    |
    |  - White-label: override the SENTINEL_DEV_* vars below to swap in your
    |    own name, link, and contact email. Once SENTINEL_DEV_NAME is set, D3
    |    Creative's link and email are no longer used: a `name` without a
    |    `url` renders as plain text, and without an `email` there's no
    |    "Need help" button.
    |
    |  - Remove branding: set SENTINEL_BRANDING=false to render Sentinel fully
    |    unbranded ("Sentinel for Statamic", no link, no CTA).
    |
    */

    'branding' => [
        'enabled' => env('SENTINEL_BRANDING', true),
    ],

    'developer' => [
        'name'  => env('SENTINEL_DEV_NAME', 'D3 Creative'),
        // D3's link and email only go with D3's name, so a white-label name
        // set on its own doesn't send the site's clients to D3.
        'url'   => env('SENTINEL_DEV_URL', env('SENTINEL_DEV_NAME') === null ? 'https://d3creative.uk/services/statamic-maintenance' : null),
        'email' => env('SENTINEL_DEV_EMAIL', env('SENTINEL_DEV_NAME') === null ? 'support@d3creative.uk' : null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Content Freeze
    |--------------------------------------------------------------------------
    |
    | Display timezone for freeze times. Admins enter notify_at / freeze_at
    | in this timezone, and CP / email times are rendered in it. When this
    | differs from the server (Laravel app) timezone, both are shown
    | side-by-side.
    |
    | Leave SENTINEL_FREEZE_TIMEZONE unset (null) to use the app timezone and
    | render times WITHOUT timezone letters (e.g. "4 Jul 2026, 08:00"). Set it
    | to an explicit zone to render the timezone abbreviation too (e.g. "BST")
    | and to enable the side-by-side dual-time display when it differs from the
    | server timezone.
    |
    */

    'freeze' => [
        'timezone' => env('SENTINEL_FREEZE_TIMEZONE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Vendor security check
    |--------------------------------------------------------------------------
    |
    | When enabled, Sentinel asks the Statamic marketplace API whether any
    | release newer than the installed version is flagged as a security
    | release by the vendor - the same signal the built-in CP updater uses.
    | This catches vendor-published security patches before they appear in
    | the public OSV / GHSA advisory feeds.
    |
    | Disable for air-gapped installs or test environments to stop Sentinel's
    | marketplace lookups. This only covers Sentinel: Statamic's own licence
    | check may still call outpost.statamic.com.
    |
    */

    'vendor_security_check' => env('SENTINEL_VENDOR_SECURITY_CHECK', true),

    /*
    |--------------------------------------------------------------------------
    | PHP security check
    |--------------------------------------------------------------------------
    |
    | When enabled, Sentinel reads PHP's published security advisories from
    | GitHub (php-src) and flags the site's PHP when a newer release on its
    | branch fixes one, with the advisory's severity. Without it, PHP is only
    | compared with the newest release, so a security fix reads as a routine
    | update.
    |
    | Each scan makes one request to api.github.com, usually answered "not
    | modified". It reads public data and sends nothing about the site.
    | Disable for air-gapped installs or test environments.
    |
    */

    'php_security_check' => env('SENTINEL_PHP_SECURITY_CHECK', true),

    /*
    |--------------------------------------------------------------------------
    | Private packages
    |--------------------------------------------------------------------------
    |
    | A scan sends installed package names and versions to OSV, Packagist,
    | npm and the Statamic marketplace. Packages installed from a path or
    | VCS repository in composer.json, or from an npm scope mapped to
    | another registry in .npmrc, are recognised as private and not
    | compared with a public package of the same name.
    |
    | Packages from Private Packagist, Satis or a private default npm
    | registry can't be told apart from the lock file, so list them here
    | (wildcards allowed, e.g. 'acme/*' or '@acme/*'). Listed packages are
    | skipped for update checks and also left out of the OSV lookup, so
    | their names never leave the site.
    |
    */

    'private_packages' => [],

    /*
    |--------------------------------------------------------------------------
    | Scheduled scans
    |--------------------------------------------------------------------------
    |
    | Off by default: the audit only refreshes when someone clicks Refresh,
    | runs `php artisan sentinel:scan`, or a scheduled status report sends
    | (which scans first). Set SENTINEL_SCAN_SCHEDULE to `daily` (04:00),
    | `weekly` (Monday 04:00) or a cron expression such as `30 2 * * *` to
    | have Sentinel register the scan with Laravel's scheduler. The host
    | still needs the usual `* * * * * php artisan schedule:run` cron entry.
    |
    */

    'scan' => [
        'schedule' => env('SENTINEL_SCAN_SCHEDULE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | User activity ("who's online")
    |--------------------------------------------------------------------------
    |
    | Sentinel records each CP user's last-active time (throttled to ~1 write
    | per minute per user) so the utility's Users tab can show who's recently
    | online, alongside their last login. Statamic has no built-in "online
    | users" concept, so this is tracked by a lightweight CP middleware.
    |
    | Set SENTINEL_TRACK_ACTIVITY=false (or 0) to disable the tracking entirely
    | (the Users tab then shows last-login only, and activity already recorded
    | is deleted the next time a super admin opens the utility). SENTINEL_ONLINE_WINDOW is how many
    | minutes of inactivity still count as "online" - since activity only
    | advances on a CP request, this is "active in the last N minutes".
    |
    */

    'users' => [
        'track_activity' => env('SENTINEL_TRACK_ACTIVITY', true),
        'online_window'  => (int) env('SENTINEL_ONLINE_WINDOW', 5),
    ],

];
