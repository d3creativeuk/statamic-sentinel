{{--
    D3 Creative - Sentinel Utility (full report)
    Mirrors the widget data, expanded: full vulnerability list + full outdated list.
--}}

@php
    $_devName = $sentinelDevName ?? null;
    $_devUrl  = \D3Creative\Sentinel\Support\DevLink::tag($sentinelDevUrl ?? null, 'cp', 'utility');
    $sentinelBrandSuffix = $_devName
        ? ' by ' . ($_devUrl
            ? '<a href="' . e($_devUrl) . '" target="_blank" style="color:rgb(63 63 71); text-decoration:underline;">' . e($_devName) . '</a>'
            : e($_devName))
        : '';
@endphp

@extends('statamic::layout')

@section('title', 'Sentinel')

@section('content')

{{-- Statamic 6 extracts this view's content out of the CP layout, which drops a
     static <style> tag, so inject the CVE hover rule into <head> (same pattern as
     the spinner keyframes).

     v-pre: Statamic 5 mounts Vue on the server-rendered #statamic markup, so
     Vue would evaluate any `{{ }}` inside printed text. Blade's escaping doesn't
     touch braces, and user names, package names and recipients are printed
     here, so a CP user could name themselves `{{ ...js... }}` and run it in a
     super's session. v-pre stops Vue compiling this subtree; Alpine is
     unaffected. --}}
{{-- deleteRow() and saveNote() are shared by every row (delete buttons on
     the History, Sent and Notify tables; note editors on Security Issues)
     instead of each row carrying its own copy of the script. --}}
<div v-pre x-data="{
        deleteRow(el, dispatch) {
            dispatch('sentinel-confirm-open', {
                message: el.dataset.confirm,
                confirmLabel: 'Delete',
                onConfirm: () => {
                    el.disabled = true;
                    var fd = new FormData();
                    fd.append('action', el.dataset.handle);
                    fd.append('selections[]', el.dataset.id);
                    // Statamic's ActionController calls $request->replace($request->values)
                    // and rejects null; force `values` to parse as an empty array.
                    fd.append('values[_]', '');
                    try {
                        var ctx = JSON.parse(el.dataset.context || '{}');
                        Object.entries(ctx).forEach(([k, v]) => fd.append('context[' + k + ']', v));
                    } catch (e) {}
                    fd.append('_token', @js(csrf_token()));
                    fetch(el.dataset.url, {
                        method: 'POST',
                        body: fd,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                    })
                    .then(res => res.json().then(body => ({ ok: res.ok, body })).catch(() => ({ ok: res.ok, body: {} })))
                    .then(({ ok, body }) => {
                        el.disabled = false;
                        if (ok && body.success !== false) {
                            var row = el.closest('tr');
                            if (row) row.remove();
                        } else {
                            alert((body && body.message) || 'Failed to delete.');
                        }
                    })
                    .catch(() => {
                        el.disabled = false;
                        alert('Something went wrong. Please try again.');
                    });
                }
            });
        },
        saveNote(ecosystem, pkg, text) {
            var fd = new FormData();
            fd.append('_token', @js(csrf_token()));
            fd.append('ecosystem', ecosystem);
            fd.append('package', pkg);
            fd.append('note', text);
            return fetch(@js(route('statamic.cp.d3-sentinel.save-package-note')), {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(res => res.json().then(body => ({ ok: res.ok, body })));
        }
     }" x-init="if (! document.getElementById('d3-sentinel-cve-style')) { var s = document.createElement('style'); s.id = 'd3-sentinel-cve-style'; s.textContent = '.d3-sentinel-cve{text-decoration:none} .d3-sentinel-cve:hover{text-decoration:underline}'; document.head.appendChild(s); } $nextTick(() => window.scrollTo({ top: 0, behavior: 'instant' }))" style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; font-size: 14px; color: #1e293b;">

@if (! $audit)

    {{-- Empty state: no scan has run yet --}}
    <header style="display:flex; align-items:center; gap:10px; padding:32px 0;">
        <h1 style="display:flex; align-items:center; gap:10px; font-size:25px; line-height:1.25; font-weight:500; color:#0f172a; margin:0; -webkit-font-smoothing:antialiased;">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" width="22" height="22" style="color:#0f172a; flex-shrink:0;">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
            </svg>
            Sentinel
        </h1>
    </header>
    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:48px 24px; text-align:center;">
        <p style="font-size:18px; font-weight:600; color:#0f172a; margin:0 0 6px 0;">No scan yet</p>
        <p style="font-size:13px; color:#64748b; margin:0 0 20px 0; line-height:1.55; max-width:420px; margin-left:auto; margin-right:auto;">Run your first scan to see Statamic, Laravel, PHP and dependency status. Re-run any time using the Refresh button.</p>
        @include('statamic-sentinel::utilities._scan_link', ['label' => 'Scan Now', 'style' => 'display:inline-flex; align-items:center; justify-content:center; gap:8px; white-space:nowrap; font-weight:600; cursor:pointer; text-decoration:none; color:#fff; background:#0f172a; padding:0 18px; height:38px; font-size:13px; line-height:1.25; border-radius:8px;', 'keepHash' => true])
        <p style="font-size:11px; color:#64748b; margin:14px 0 0 0;">Takes 10-20 seconds.</p>
    </div>
    <div style="display:flex; align-items:center; justify-content:flex-start; margin-top:16px; padding-top:14px;">
        <p style="font-size:12px; color:rgb(63 63 71); margin:0; letter-spacing:-0.01em;">
            Sentinel{!! $sentinelBrandSuffix !!}. Platform and dependency audits for Statamic sites.
        </p>
    </div>

@else

@php
    extract($audit, EXTR_SKIP);

    // Older cached snapshots (pre-license) lack this key, so extract() won't
    // define $license - fall back explicitly so the row below never errors.
    $license = $audit['license'] ?? ['supported' => false];

    $userEmail = \D3Creative\Sentinel\Support\CurrentUser::email();

    // Reports, history, scheduling and content-freeze controls all drive
    // super-only POST endpoints (SentinelController / FreezeController abort
    // 403 for non-supers). A non-super granted `access sentinel utility` can
    // open this page, so hide every tab but Current for them - the Current
    // tab carries the same audit data the Status Report would email, and the
    // Refresh link (see ManualScan) stays available to all.
    $isSuper = \D3Creative\Sentinel\Support\CurrentUser::isSuper();

    // Pre-fill each one-off send field with the recipients last entered for
    // that report (extra addresses included), falling back to the current
    // user's own email until they've sent one. $last_*_recipients come from
    // the most recent manual send recorded by SentMailService.
    $statusEmail = ! empty($last_status_recipients ?? []) ? implode(', ', $last_status_recipients) : $userEmail;
    $updateEmail = ! empty($last_update_recipients ?? []) ? implode(', ', $last_update_recipients) : $userEmail;
    $maintenanceEmail = ! empty($last_maintenance_recipients ?? []) ? implode(', ', $last_maintenance_recipients) : $userEmail;

    $plan = $maintenance_plan ?? [];
    $packageNotes = $package_notes ?? [];

    // Users tab: how many CP users are "online" (active within the window).
    $onlineWindow  = (int) ($online_window ?? 5);
    $trackActivity = (bool) ($track_activity ?? true);
    $onlineCount   = 0;
    foreach ($trackActivity ? ($users ?? []) : [] as $u) {
        if (\D3Creative\Sentinel\Services\LastActiveService::isOnline($u['last_active'] ?? null, $onlineWindow)) {
            $onlineCount++;
        }
    }
@endphp

    {{-- Header --}}
    <header style="position:relative; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:16px; padding:32px 0;">
        <h1 style="display:flex; align-items:center; gap:10px; font-size:25px; line-height:1.25; font-weight:500; color:#0f172a; margin:0; -webkit-font-smoothing:antialiased;">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" width="22" height="22" style="color:#0f172a; flex-shrink:0;">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
            </svg>
            Sentinel
        </h1>
        <div style="display:flex; align-items:center; gap:14px;">
            <span style="font-size:12px; color:rgb(63 63 71);">Last scanned: {{ $audited_at }}</span>
            @include('statamic-sentinel::utilities._scan_link', ['label' => 'Refresh', 'style' => 'display:inline-flex; align-items:center; gap:4px; font-size:12px; color:rgb(63 63 71); text-decoration:none;', 'title' => 'Refresh audit results', 'iconFirst' => true, 'keepHash' => true])
        </div>
    </header>

    {{-- Tabs --}}
    @php
        $freezeStatus = $freeze_current['status'] ?? null;
        $tabs = $isSuper ? [
            ['key' => 'current',            'label' => 'Current'],
            ['key' => 'history',            'label' => 'History',
                'badge' => ! empty($history) ? ['text' => count($history), 'bg' => '#e2e8f0', 'fg' => '#475569'] : null],
            ['key' => 'status-report',      'label' => 'Status Report'],
            ['key' => 'update-report',      'label' => 'Update Report'],
            ['key' => 'plan-summary',       'label' => 'Plan Summary'],
            ['key' => 'users',              'label' => 'Users',
                'badge' => $onlineCount > 0 ? ['text' => $onlineCount, 'bg' => '#dcfce7', 'fg' => '#166534', 'dot' => '#16a34a'] : null],
            // Pushed to the far right of the strip.
            ['key' => 'notify',             'label' => 'Notify', 'push' => true,
                'badge' => $freezeStatus === \D3Creative\Sentinel\Services\ContentFreezeService::STATUS_ACTIVE
                    ? ['text' => 'Active', 'bg' => '#fef3c7', 'fg' => '#92400e']
                    : (! empty($freeze_current) ? ['text' => 'Scheduled', 'bg' => '#dbeafe', 'fg' => '#1d4ed8'] : null)],
        ] : [
            ['key' => 'current', 'label' => 'Current'],
        ];
        // Printed with @js, not @json: this x-data attribute is double-quoted,
        // and json_encode only hex-escapes quotes inside strings, never the
        // ones delimiting them, so @json's ["current",...] ended the attribute
        // and Vue couldn't compile the page.
        $tabKeys = array_column($tabs, 'key');
        $tabStyle = fn (bool $active, bool $push) => 'cursor:pointer; background:transparent; border:0; border-bottom:2px solid '
            . ($active ? '#0f172a' : 'transparent') . '; padding:10px 14px; margin-bottom:-1px;' . ($push ? ' margin-left:auto;' : '')
            . ' font-size:13px; font-weight:600; font-family:inherit; color:' . ($active ? '#0f172a' : '#64748b') . ';';
    @endphp
    {{-- Tab state is mirrored to location.hash (e.g. #history) so refresh and
         back/forward land on the active tab instead of jumping to Current. --}}
    {{-- The hashchange listener is an x-on:...window attribute rather than
         window.addEventListener in init(), so Alpine removes it when Statamic 6's
         Inertia navigation unmounts the page instead of piling up one per visit. --}}
    <div x-data="{
        tab: 'current',
        valid: @js($tabKeys),
        init() {
            this.syncFromHash();
            this.$watch('tab', function (v) {
                // Keep the existing state: Statamic 6's Inertia stores the page
                // in it, and a null state makes Back leave the next page on screen.
                window.history.replaceState(window.history.state, '', '#' + v);
            });
        },
        syncFromHash() {
            var h = (window.location.hash || '').replace('#', '');
            if (this.valid.indexOf(h) !== -1 && this.tab !== h) this.tab = h;
        }
    }" x-on:hashchange.window="syncFromHash()">

        @if ($isSuper)
        <div role="tablist" aria-label="Sentinel sections" style="display:flex; flex-wrap:wrap; gap:4px; border-bottom:1px solid #e2e8f0; margin-bottom:18px;">
            @foreach ($tabs as $t)
                <button type="button"
                        role="tab"
                        id="sentinel-tab-{{ $t['key'] }}"
                        aria-controls="sentinel-panel-{{ $t['key'] }}"
                        x-on:click="tab = '{{ $t['key'] }}'"
                        x-bind:aria-selected="tab === '{{ $t['key'] }}'"
                        x-bind:style="tab === '{{ $t['key'] }}'
                            ? '{{ $tabStyle(true, ! empty($t['push'])) }}'
                            : '{{ $tabStyle(false, ! empty($t['push'])) }}'">
                    {{ $t['label'] }}
                    @if (! empty($t['badge']))
                        <span style="{{ empty($t['badge']['dot']) ? 'display:inline-block;' : 'display:inline-flex; align-items:center; gap:4px;' }} margin-left:6px; padding:1px 7px; border-radius:9px; background:{{ $t['badge']['bg'] }}; color:{{ $t['badge']['fg'] }}; font-size:11px; font-weight:600;">@if (! empty($t['badge']['dot']))<span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:{{ $t['badge']['dot'] }};"></span>@endif{{ $t['badge']['text'] }}</span>
                    @endif
                </button>
            @endforeach
        </div>
        @endif

        {{-- Current tab --}}
        <div x-show="tab === 'current'" role="tabpanel" id="sentinel-panel-current" @if ($isSuper) aria-labelledby="sentinel-tab-current" @endif>

    {{-- Version list: Statamic / Laravel / PHP --}}
    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:12px;">
        @foreach ([
            ['label' => 'Statamic', 'version' => $statamic['current'], 'latest' => $statamic['latest'] ?? null, 'status' => $statamic['status'], 'security' => $statamic['security_update_available'] ?? false, 'security_ends' => $statamic['security_ends'] ?? null, 'behind' => $statamic['releases_behind'] ?? null],
            ['label' => 'Laravel',  'version' => $laravel['version'],  'latest' => $laravel['latest']  ?? null, 'status' => $laravel['status'],  'security' => $laravel['security_update_available']  ?? false, 'security_ends' => $laravel['security_ends'] ?? null, 'behind' => $laravel['releases_behind'] ?? null],
            // PHP points at the security fix or its own branch's next patch
            // before the newest branch, as the status report does.
            ['label' => 'PHP',      'version' => $php['version'],      'latest' => \D3Creative\Sentinel\Support\PhpBranch::target($php), 'status' => $php['status'],      'security' => $php['security_update_available']      ?? false, 'security_ends' => $php['security_ends'] ?? null, 'behind' => $php['releases_behind'] ?? null, 'severity' => $php['security_severity'] ?? null, 'patched' => \D3Creative\Sentinel\Support\PhpBranch::patched($php)],
        ] as $card)
            @php
                $outdated = ! empty($card['latest']) && version_compare($card['version'], $card['latest'], '<');
                $isEol    = $card['status'] === 'eol';
                // Only alert states (security / EOL) keep the red pill; a plain
                // outdated or up-to-date version renders as bare coloured text.
                // PHP on its branch's last patch is up to date, so green; amber
                // while only security fixes remain.
                $isAlert    = $card['security'] || $isEol;
                $pillColour = $isAlert ? '#dc2626' : ($card['status'] === 'security' ? '#b45309' : ($outdated && empty($card['patched']) ? '#0f172a' : '#047857'));
                $pillChrome = $isAlert ? 'padding:1px 7px; border-radius:4px; background:#fff; border:1px solid ' . $pillColour . ';' : '';
                $behind     = (int) ($card['behind'] ?? 0);
            @endphp
            <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:8px 14px; {{ ! $loop->last ? 'border-bottom:1px solid #e2e8f0;' : '' }}">
                <span style="display:inline-flex; align-items:baseline; gap:8px; min-width:0;">
                    <span style="font-size:13px; font-weight:600; color:#0f172a;">{{ $card['label'] }}</span>
                    @if($behind > 0)
                        <span style="font-size:11px; font-weight:500; color:#64748b;">{{ $behind }} behind</span>
                    @endif
                </span>
                <span style="display:inline-flex; align-items:center; font-size:11px; font-weight:500; color:{{ $pillColour }}; flex-shrink:0; font-variant-numeric:tabular-nums; {{ $pillChrome }}">
                    {{ \D3Creative\Sentinel\Support\VersionLabel::text((string) $card['version'], $card['latest'], $card['status'] ?? null, (bool) $card['security'], $card['security_ends'], $card['severity'] ?? null, ! empty($card['patched'])) }}
                </span>
            </div>
        @endforeach
        @if(! empty($license['supported']))
            @php
                // Statamic reports "needs renewal" (licence doesn't cover the
                // running version) rather than a renewal date; the real date
                // lives in the statamic.com account the link points to. The
                // covered version range is deliberately not shown - it's raw
                // constraint syntax that confuses non-technical users.
                $licenseText   = ['ok' => 'Licensed', 'renewal' => 'Renewal due', 'invalid' => 'Not licensed', 'trial' => 'Trial', 'free' => 'Free edition', 'unknown' => 'Unverified'][$license['status'] ?? 'unknown'] ?? 'Unverified';
                $licenseAlert  = in_array($license['status'] ?? '', ['renewal', 'invalid']);
                // The account link carries the site's licence key in its path.
                // Statamic only shows that key to people who can open its
                // Licensing utility, so follow the same rule here.
                $canSeeLicenseKey = \D3Creative\Sentinel\Support\CurrentUser::hasPermission('access licensing utility');
                $licenseColour = $licenseAlert ? '#dc2626' : (($license['status'] ?? '') === 'ok' ? '#047857' : '#64748b');
                // Always render as a bordered pill (matching the widget), whatever the state.
                $licenseChrome = 'padding:1px 7px; border-radius:4px; background:#fff; border:1px solid ' . $licenseColour . ';';
            @endphp
            <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:8px 14px; border-top:1px solid #e2e8f0;">
                <span style="display:inline-flex; align-items:baseline; gap:8px; min-width:0; flex-wrap:wrap;">
                    <span style="font-size:13px; font-weight:600; color:#0f172a;">Statamic Licence Status</span>
                    @if(! empty($license['account_url']) && $licenseAlert && $canSeeLicenseKey)
                        <a href="{{ $license['account_url'] }}" target="_blank" rel="noopener" style="font-size:11px; font-weight:500; color:#1d4ed8; text-decoration:none;">View renewal date &#8599;</a>
                    @endif
                </span>
                <span style="display:inline-flex; align-items:center; font-size:11px; font-weight:500; color:{{ $licenseColour }}; flex-shrink:0; {{ $licenseChrome }}">{{ $licenseText }}</span>
            </div>
        @endif
    </div>

    {{-- PHP security advisories: the php-src advisories fixed in a later
         release on the installed branch, worst first. A distro build may
         have the fixes backported, so it gets an amber note instead. --}}
    @if(! empty($php['security_advisories']) && is_array($php['security_advisories']))
        @php
            $phpBackport   = ! empty($php['security_backport_possible']) && empty($php['security_update_available']);
            $phpAccent     = $phpBackport ? '#b45309' : '#dc2626';
            $phpAdvColour  = fn($sev) => in_array(strtoupper((string) $sev), ['CRITICAL', 'HIGH']) ? '#dc2626' : '#475569';
        @endphp
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:12px;">
            <div style="display:flex; align-items:baseline; justify-content:space-between; flex-wrap:wrap; gap:4px 12px; padding:8px 14px; border-bottom:1px solid #e2e8f0;">
                <span style="font-size:13px; font-weight:600; color:#0f172a;">PHP security advisories</span>
                @if(! empty($php['security_fixed_in']))
                    <span style="font-size:11px; font-weight:500; color:{{ $phpAccent }}; font-variant-numeric:tabular-nums;">Fixed in PHP {{ $php['security_fixed_in'] }}</span>
                @endif
            </div>
            @if($phpBackport)
                <div style="padding:8px 14px; font-size:12px; color:#b45309; border-bottom:1px solid #e2e8f0;">Your host may have backported these fixes; check with them. Ubuntu's and Debian's PHP packages patch security issues without changing the version number.</div>
            @endif
            @foreach($php['security_advisories'] as $adv)
                <div style="display:flex; align-items:baseline; gap:4px 10px; flex-wrap:wrap; padding:6px 14px; {{ ! $loop->last ? 'border-bottom:1px solid #e2e8f0;' : '' }}">
                    <span style="display:inline-flex; align-items:center; font-size:11px; font-weight:500; padding:1px 7px; border-radius:4px; color:{{ $phpAdvColour($adv['severity'] ?? null) }}; background:#fff; border:1px solid {{ $phpAdvColour($adv['severity'] ?? null) }}; flex-shrink:0;">{{ ucfirst(strtolower((string) ($adv['severity'] ?? 'Unknown'))) }}</span>
                    @if(! empty($adv['url']))
                        <a href="{{ $adv['url'] }}" target="_blank" rel="noopener" class="d3-sentinel-cve" style="font-size:11px; font-weight:500; color:{{ $phpAdvColour($adv['severity'] ?? null) }}; text-transform:uppercase; font-variant-numeric:tabular-nums; flex-shrink:0;">{{ $adv['id'] ?? 'Advisory' }}</a>
                    @else
                        <span style="font-size:11px; font-weight:500; color:#64748b; text-transform:uppercase; font-variant-numeric:tabular-nums; flex-shrink:0;">{{ $adv['id'] ?? 'Advisory' }}</span>
                    @endif
                    <span style="font-size:12px; color:#334155; flex:1 1 200px; min-width:0;">{{ $adv['summary'] ?? '' }}</span>
                    @if(! empty($adv['fixed_in']))
                        <span style="font-size:11px; font-weight:500; color:#64748b; white-space:nowrap; font-variant-numeric:tabular-nums;">fixed in {{ $adv['fixed_in'] }}</span>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- Package audit sections --}}
    @foreach ([
        ['eco' => 'composer', 'label' => 'Composer packages', 'data' => $composer, 'tooltip' => "PHP packages that power your site's backend - including Statamic itself, Laravel (the framework it runs on), and any installed add-ons. Keeping these up to date is important for security and stability."],
        ['eco' => 'npm',      'label' => 'npm packages',      'data' => $npm,      'tooltip' => "JavaScript packages used to build your site's frontend - things like scripts and styles that run in your visitors' browsers. Updates often include security fixes and improvements."],
    ] as $row)
    @php $d = $row['data']; $ecoKey = $row['eco']; @endphp
    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px; margin-bottom:12px;">

        <div style="display:flex; align-items:center; gap:6px; margin-bottom:12px;">
            <span style="font-weight:600; font-size:14px;">
                @if($d['status'] === 'unavailable')
                    {{ $row['label'] }} - lock file not found
                @elseif($d['status'] === 'error')
                    {{ $row['label'] }} - <span style="color:#ef4444;">⚠ check failed{{ ! empty($d['lock_unreadable']) ? ': lock file could not be read' : '' }}</span>
                @else
                    {{ $d['total_packages'] }} {{ $row['label'] }} scanned
                @endif
            </span>
            <span x-data="{ show: false }" x-on:keydown.escape.window="show = false" x-on:sentinel-tooltip-open.window="if ($event.detail !== $root) show = false" style="position:relative; display:inline-flex; align-items:center;">
                <button type="button" x-on:click.stop="show = !show; if (show) $dispatch('sentinel-tooltip-open', $root)" aria-label="About {{ $row['label'] }}" style="display:inline-flex; align-items:center; justify-content:center; background:transparent; border:0; padding:0; color:#64748b; cursor:pointer;">
                    <span style="display:inline-flex; align-items:center; justify-content:center; width:16px; height:16px; border:1.3px solid currentColor; border-radius:50%; font-size:11px; font-weight:600; line-height:1; box-sizing:border-box; font-family:inherit;">?</span>
                </button>
                <span x-show="show" x-cloak x-on:click.outside="show = false" style="position:absolute; bottom:calc(100% + 10px); left:50%; transform:translateX(-50%); width:300px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px; font-size:13px; font-weight:400; color:#1e293b; line-height:1.55; box-shadow:0 8px 24px rgba(15,23,42,0.1); z-index:30; letter-spacing:-0.01em;">
                    {{ $row['tooltip'] }}
                    <span style="position:absolute; top:100%; left:50%; transform:translateX(-50%) rotate(45deg); width:10px; height:10px; background:#fff; border-right:1px solid #e2e8f0; border-bottom:1px solid #e2e8f0; margin-top:-5px;"></span>
                </span>
            </span>
        </div>

        {{-- Security Issues --}}
        @php
            // Vendor-flagged security updates (Composer only - npm doesn't surface
            // a vendor `security` flag through any feed we read). When the OSV
            // status is "ok" but the marketplace has flagged a release, treat
            // that as a security advisory the user should see.
            $vendorOnly     = \D3Creative\Sentinel\Support\SecuritySummary::vendorOnlyCount($d);
            $vendorPackages = \D3Creative\Sentinel\Support\SecuritySummary::vendorOnlyPackages($d);
            $issueCount     = \D3Creative\Sentinel\Support\SecuritySummary::total($d);
        @endphp
        @if($d['status'] === 'ok' || $d['status'] === 'vulnerable')
            <div style="margin-bottom:14px;">
                @if($d['status'] === 'ok' && $vendorOnly === 0)
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                        <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Security Issues</div>
                        <span style="display:inline-flex; align-items:center; font-size:12px; font-weight:500; color:#047857; background:#fff; border:1px solid #047857; padding:3px 10px; border-radius:5px;">No known vulnerabilities</span>
                    </div>
                @elseif($d['status'] === 'ok' && $vendorOnly > 0)
                    {{-- No OSV advisories, but the vendor has flagged at least one release as security.
                         Surface this so the Sentinel card matches the built-in updater's red badge. --}}
                    <div x-data="{ open: false }">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                            <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Security Issues</div>
                            <button type="button" x-on:click="open = !open" aria-label="Toggle vendor security updates list" title="Statamic has marked at least one available update as a security release." style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:500; padding:3px 10px; border-radius:5px; color:#dc2626; background:#fff; border:1px solid #dc2626; cursor:pointer; font-family:inherit;">
                                <span>{{ $vendorOnly }} vendor security {{ $vendorOnly === 1 ? 'update' : 'updates' }}</span>
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" x-bind:style="{ transform: open ? 'rotate(180deg)' : null }" style="display:block; flex-shrink:0; transition:transform 0.15s ease;"><path d="m4 6 4 4 4-4"></path></svg>
                            </button>
                        </div>
                        <div x-show="open" x-cloak style="margin-top:8px; background:#fff; border:1px solid #e2e8f0; border-radius:6px; overflow:hidden;">
                            @foreach($vendorPackages as $i => $pkg)
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:6px 12px; {{ $i < count($vendorPackages) - 1 ? 'border-bottom:1px solid #e2e8f0;' : '' }}">
                                    <div style="display:flex; align-items:center; gap:6px; min-width:0;">
                                        <div style="font-size:13px; font-weight:600; color:#0f172a; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $pkg['name'] }}</div>
                                    </div>
                                    <span style="font-size:11px; font-weight:500; color:#0f172a; flex-shrink:0; font-variant-numeric:tabular-nums;">{{ $pkg['current'] }} → {{ $pkg['latest'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    @php
                        // by_package is computed in AuditService::queryOsv() at scan time;
                        // fall back to live grouping for snapshots cached before that field existed.
                        $byPackage = $d['by_package']
                            ?? \D3Creative\Sentinel\Services\AuditService::groupBySeverity($d['severities'] ?? []);

                        // dependency_parents maps a vulnerable transitive package to the
                        // direct dependency that pulls it in (empty on pre-nesting snapshots).
                        $parents = $d['dependency_parents'] ?? [];

                        // Group children under their parent; everything else is top-level,
                        // preserving the severity-sorted order of by_package.
                        $childrenOf = [];
                        foreach ($byPackage as $pkg) {
                            $parent = $parents[$pkg['name']] ?? null;
                            if ($parent !== null && $parent !== $pkg['name']) {
                                $childrenOf[$parent][] = $pkg;
                            }
                        }

                        $childNames = [];
                        foreach ($childrenOf as $kids) {
                            foreach ($kids as $k) { $childNames[$k['name']] = true; }
                        }

                        $vulnByName = [];
                        foreach ($byPackage as $pkg) { $vulnByName[$pkg['name']] = true; }

                        $topLevel = [];
                        foreach ($byPackage as $pkg) {
                            if (! isset($childNames[$pkg['name']])) {
                                $topLevel[] = $pkg;
                            }
                        }

                        // A resolved parent that isn't itself vulnerable needs a header-only
                        // row so its vulnerable children have something to nest under.
                        foreach (array_keys($childrenOf) as $parentName) {
                            if (! isset($vulnByName[$parentName]) && ! isset($childNames[$parentName])) {
                                $topLevel[] = ['name' => $parentName, 'highest' => null, 'count' => 0, '_header_only' => true];
                            }
                        }

                        // Flatten to an ordered row list (parent then its children) so the
                        // last-row border is trivial to compute across the nested groups.
                        $rows = [];
                        foreach ($topLevel as $pkg) {
                            $rows[] = ['kind' => ! empty($pkg['_header_only']) ? 'header' : 'parent', 'pkg' => $pkg];
                            foreach ($childrenOf[$pkg['name']] ?? [] as $child) {
                                $rows[] = ['kind' => 'child', 'pkg' => $child];
                            }
                        }
                    @endphp
                    <div x-data="{ open: false }">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                            <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Security Issues</div>
                            <button type="button" x-on:click="open = !open" aria-label="Toggle security issues list" style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:500; padding:3px 10px; border-radius:5px; color:#dc2626; background:#fff; border:1px solid #dc2626; cursor:pointer; font-family:inherit;">
                                {{-- Includes vendor-flagged releases, listed after the advisories, so this matches the widget. --}}
                                <span>{{ $issueCount }} security {{ $issueCount === 1 ? 'issue' : 'issues' }}</span>
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" x-bind:style="{ transform: open ? 'rotate(180deg)' : null }" style="display:block; flex-shrink:0; transition:transform 0.15s ease;"><path d="m4 6 4 4 4-4"></path></svg>
                            </button>
                        </div>
                        <div x-show="open" x-cloak style="margin-top:8px; background:#fff; border:1px solid #e2e8f0; border-radius:6px; overflow:hidden;">
                            @foreach($rows as $i => $row)
                                @php
                                    $pkg      = $row['pkg'];
                                    $isChild  = $row['kind'] === 'child';
                                    $isHeader = $row['kind'] === 'header';
                                    $vulns    = $pkg['vulns'] ?? [];
                                    $count    = $pkg['count'] ?? 0;
                                    // Every advisory lists inline on the package row; pre-CVE snapshots
                                    // lack `vulns` and fall through to the plain count+pill row.
                                    $hasVulns = ! $isHeader && ! empty($vulns);
                                    $border   = $i < count($rows) + count($vendorPackages) - 1 ? 'border-bottom:1px solid #e2e8f0;' : '';
                                    $pad      = $isChild ? 'padding:6px 12px 6px 32px;' : 'padding:6px 12px;';
                                    $cveLabel = fn($v) => $v['cve'] ?? $v['id'] ?? 'Advisory';
                                    // High/Critical advisories are highlighted red; the rest stay grey.
                                    $codeColour = fn($sev) => in_array(strtoupper((string) $sev), ['CRITICAL', 'HIGH']) ? '#dc2626' : '#64748b';
                                    // Fallback pill (pre-CVE snapshots) follows the same red-or-grey rule.
                                    $pillColour = fn($sev) => in_array(strtoupper((string) $sev), ['CRITICAL', 'HIGH']) ? '#dc2626' : '#475569';
                                    $noteText = $packageNotes[$ecoKey][$pkg['name']]['note'] ?? '';
                                @endphp
                                <div x-data="{ note: @js($noteText), draft: '', editing: false, saving: false, error: '' }" style="{{ $border }}">
                                    @if($hasVulns)
                                        <div style="display:flex; align-items:center; flex-wrap:wrap; gap:5px 8px; {{ $pad }}">
                                            <span style="display:inline-flex; align-items:center; gap:6px; margin-right:2px; min-width:0;">
                                                @if($isChild)<span style="color:#94a3b8; font-size:13px; line-height:1; flex-shrink:0;">&#8627;</span>@endif
                                                <span style="font-size:13px; font-weight:{{ $isChild ? 500 : 600 }}; color:{{ $isChild ? '#334155' : '#0f172a' }};">{{ $pkg['name'] }}</span>
                                            </span>
                                            @foreach($vulns as $vi => $v)
                                                <span style="white-space:nowrap;"><a href="{{ $v['url'] }}" target="_blank" rel="noopener" class="d3-sentinel-cve" style="font-size:11px; font-weight:500; color:{{ $codeColour($v['severity']) }}; text-transform:uppercase; font-variant-numeric:tabular-nums;">{{ $cveLabel($v) }}</a>{{ $vi < count($vulns) - 1 ? ',' : '' }}</span>
                                            @endforeach
                                            @if($isSuper)
                                                <span style="margin-left:auto;">@include('statamic-sentinel::utilities._package_note_button')</span>
                                            @endif
                                        </div>
                                    @else
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; {{ $pad }}">
                                            @include('statamic-sentinel::utilities._security_row_label')
                                            <span style="display:inline-flex; align-items:center; gap:8px; flex-shrink:0;">
                                                @unless($isHeader)
                                                    @if ($count > 1)
                                                        <span style="font-size:11px; font-weight:500; color:#64748b;">{{ $count }} issues</span>
                                                    @endif
                                                    <span style="display:inline-flex; align-items:center; font-size:11px; font-weight:500; padding:1px 7px; border-radius:4px; color:{{ $pillColour($pkg['highest']) }}; background:#fff; border:1px solid {{ $pillColour($pkg['highest']) }};">{{ ucfirst(strtolower($pkg['highest'])) }}</span>
                                                @endunless
                                                @if($isSuper)
                                                    @include('statamic-sentinel::utilities._package_note_button')
                                                @endif
                                            </span>
                                        </div>
                                    @endif
                                    @include('statamic-sentinel::utilities._package_note', ['eco' => $ecoKey, 'package' => $pkg['name']])
                                </div>
                            @endforeach
                            @foreach($vendorPackages as $vi => $pkg)
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:6px 12px; {{ $vi < count($vendorPackages) - 1 ? 'border-bottom:1px solid #e2e8f0;' : '' }}">
                                    <span style="display:inline-flex; align-items:baseline; gap:8px; min-width:0;">
                                        <span style="font-size:13px; font-weight:600; color:#0f172a; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $pkg['name'] }}</span>
                                        <span style="font-size:11px; font-weight:500; color:#dc2626; white-space:nowrap;">Vendor security release</span>
                                    </span>
                                    <span style="font-size:11px; font-weight:500; color:#0f172a; flex-shrink:0; font-variant-numeric:tabular-nums;">{{ $pkg['current'] ?? '' }} → {{ $pkg['latest'] ?? '' }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- Updates Available --}}
        @if(!empty($d['outdated']) && !empty($d['outdated']['packages']))
            @php $packages = $d['outdated']['packages']; @endphp
            <div x-data="{ open: false }" style="border-top:1px solid #e2e8f0; padding-top:12px;">
                <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Updates Available</div>
                    <button type="button" x-on:click="open = !open" aria-label="Toggle updates list" style="display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:500; padding:3px 10px; border-radius:5px; color:#0f172a; background:#fff; border:1px solid #0f172a; cursor:pointer; font-family:inherit;">
                        @php $blockedCount = collect($packages)->where('blocked', true)->count(); @endphp
                        <span>{{ count($packages) }} {{ count($packages) === 1 ? 'update' : 'updates' }} available{{ $blockedCount ? ' (' . $blockedCount . ' blocked)' : '' }}</span>
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" x-bind:style="{ transform: open ? 'rotate(180deg)' : null }" style="display:block; flex-shrink:0; transition:transform 0.15s ease;">
                            <path d="m4 6 4 4 4-4" />
                        </svg>
                    </button>
                </div>
                @if(! empty($d['outdated']['error']))
                    <div style="margin-top:6px; font-size:12px; color:#ef4444;">⚠ A package registry didn't respond, so this list may be incomplete.</div>
                @endif
                <div x-show="open" x-cloak style="margin-top:8px; background:#fff; border:1px solid #e2e8f0; border-radius:6px; overflow:hidden;">
                    @foreach($packages as $i => $pkg)
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:6px 12px; {{ $i < count($packages) - 1 ? 'border-bottom:1px solid #e2e8f0;' : '' }}">
                            <div style="display:flex; align-items:center; gap:6px; min-width:0;">
                                <div style="font-size:13px; font-weight:600; color:#0f172a; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $pkg['name'] }}</div>
                                @if(!empty($pkg['blocked']))
                                    <span title="Held by npm's min-release-age guard until {{ $pkg['blocked_until'] }}"
                                          style="display:inline-flex; align-items:center; flex-shrink:0; font-size:10px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:1px 7px; border-radius:4px; color:#64748b; background:#fff; border:1px solid #cbd5e1; cursor:default;">Blocked</span>
                                @endif
                            </div>
                            <span style="display:inline-flex; align-items:center; gap:8px; flex-shrink:0;">
                                @if(!empty($pkg['blocked']))
                                    <span style="font-size:11px; color:#64748b; font-variant-numeric:tabular-nums;">available in {{ $pkg['available_in_days'] }} {{ $pkg['available_in_days'] === 1 ? 'day' : 'days' }}</span>
                                @elseif(!empty($pkg['release_age_unknown']))
                                    <span title="Release age unchecked: registry lookup failed, so npm's min-release-age guard may still be holding this update back"
                                          style="display:inline-flex; align-items:center; flex-shrink:0; font-size:10px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:1px 7px; border-radius:4px; color:#64748b; background:#fff; border:1px dashed #cbd5e1; cursor:help;">Unchecked</span>
                                @endif
                                <span style="font-size:11px; font-weight:500; color:#0f172a; font-variant-numeric:tabular-nums;">{{ $pkg['current'] }} → {{ $pkg['latest'] }}</span>
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @elseif(!empty($d['outdated']) && in_array($d['status'], ['ok', 'vulnerable']))
            <div style="border-top:1px solid #e2e8f0; padding-top:12px;">
                <div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Updates Available</div>
                    @if(! empty($d['outdated']['error']))
                        <span style="display:inline-flex; align-items:center; font-size:12px; font-weight:500; padding:3px 10px; border-radius:5px; color:#ef4444; background:#fff; border:1px solid #ef4444;">⚠ Update check failed</span>
                    @else
                        <span style="display:inline-flex; align-items:center; font-size:12px; font-weight:500; padding:3px 10px; border-radius:5px; color:#047857; background:#fff; border:1px solid #047857;">All packages up to date</span>
                    @endif
                </div>
            </div>
        @endif

        @if(! empty($d['outdated']['private']) && is_array($d['outdated']['private']))
            @php $privateNames = $d['outdated']['private']; @endphp
            <div title="Installed from a private source, so not compared with the public registry: {{ implode(', ', $privateNames) }}" style="margin-top:8px; font-size:12px; color:#64748b; cursor:help;">
                {{ count($privateNames) }} private {{ \Illuminate\Support\Str::plural('package', count($privateNames)) }} not checked for updates: {{ \Illuminate\Support\Str::limit(implode(', ', $privateNames), 120) }}
            </div>
        @endif

    </div>
    @endforeach

        </div>

        @if ($isSuper)
        {{-- History tab --}}
        <div x-show="tab === 'history'" role="tabpanel" id="sentinel-panel-history" aria-labelledby="sentinel-tab-history" x-cloak>

            @if (empty($history))

                <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:48px 24px; text-align:center;">
                    <p style="font-size:15px; font-weight:600; color:#0f172a; margin:0 0 6px 0;">No update history yet</p>
                    <p style="font-size:13px; color:#64748b; margin:0; line-height:1.55; max-width:420px; margin-left:auto; margin-right:auto;">Entries will appear here as your Statamic, Laravel, PHP or package versions change. The next change will be the first row.</p>
                </div>

            @else

                @php
                    $versionCols = [
                        'statamic' => 'Statamic',
                        'laravel'  => 'Laravel',
                        'php'      => 'PHP',
                    ];

                    // The newest rows only: each one is a table row plus a delete
                    // button, and a year of daily scans made the page megabytes.
                    $historyRows = 50;

                    $ecosystemLines = function (int $vulns, int $outdated) {
                        $lines = [];
                        if ($vulns > 0) {
                            $lines[] = $vulns . ' security ' . \Illuminate\Support\Str::plural('issue', $vulns);
                        }
                        if ($outdated > 0) {
                            $lines[] = $outdated . ' ' . \Illuminate\Support\Str::plural('update', $outdated) . ' available';
                        }
                        if (empty($lines)) {
                            $lines[] = 'Up to date';
                        }
                        return $lines;
                    };
                @endphp

                <div style="border:1px solid #e2e8f0; border-radius:8px; overflow:hidden;">
                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:13px;">
                            <thead>
                                <tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0;">
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">Date</th>
                                    @foreach ($versionCols as $key => $label)
                                        <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">{{ $label }}</th>
                                    @endforeach
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">Composer</th>
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">npm</th>
                                    <th style="text-align:right; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">&nbsp;</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (array_slice($history, 0, $historyRows) as $i => $entry)
                                    @php
                                        try {
                                            $recordedAt = \Carbon\Carbon::parse($entry['recorded_at'])->format('j M Y, H:i');
                                        } catch (\Throwable $e) {
                                            $recordedAt = $entry['recorded_at'] ?? '-';
                                        }

                                        $composerLines = $ecosystemLines(
                                            (int) ($entry['composer_vulns']    ?? 0),
                                            (int) ($entry['composer_outdated'] ?? 0)
                                        );
                                        $npmLines = $ecosystemLines(
                                            (int) ($entry['npm_vulns']    ?? 0),
                                            (int) ($entry['npm_outdated'] ?? 0)
                                        );

                                        $deleteKey = $entry['id'] ?? ($entry['recorded_at'] ?? '');
                                        $confirmText = $loop->index < 2
                                            ? "Delete this snapshot? The next Update Report will compare against an earlier snapshot."
                                            : "Delete this snapshot? This won't affect the audit cache, only the history row.";
                                    @endphp
                                    <tr @if (! $loop->last) style="border-bottom:1px solid #f1f5f9;" @endif>
                                        <td style="padding:10px 14px; color:#475569; white-space:nowrap;">{{ $recordedAt }}</td>
                                        @foreach ($versionCols as $key => $label)
                                            <td style="padding:10px 14px; white-space:nowrap; color:#0f172a;">{{ $entry[$key] ?? '-' }}</td>
                                        @endforeach
                                        @foreach ([$composerLines, $npmLines] as $lines)
                                            <td style="padding:10px 14px; white-space:nowrap; color:#0f172a; line-height:1.45;">
                                                @foreach ($lines as $line)
                                                    <div>{{ $line }}</div>
                                                @endforeach
                                            </td>
                                        @endforeach
                                        <td style="padding:10px 14px; text-align:right; white-space:nowrap;">
                                            @if ($deleteKey !== '')
                                                @include('statamic-sentinel::utilities._delete_row_button', [
                                                    'url'     => cp_route('d3-sentinel.history.actions.run'),
                                                    'handle'  => 'delete_history_entry',
                                                    'id'      => $deleteKey,
                                                    'confirm' => $confirmText,
                                                ])
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <p style="font-size:12px; color:#64748b; margin:10px 2px 0 2px;">Newest first.@if (count($history) > $historyRows) Showing the {{ $historyRows }} most recent of {{ count($history) }} changes; the reports still use them all.@endif Retained for {{ \D3Creative\Sentinel\Services\HistoryService::RETENTION_DAYS }} days.</p>

            @endif

        </div>

        {{-- Status Report tab --}}
        <div x-show="tab === 'status-report'" role="tabpanel" id="sentinel-panel-status-report" aria-labelledby="sentinel-tab-status-report" x-cloak>
            <div x-data="{
                    sending: false,
                    state: 'idle',
                    message: '',
                    send(form) {
                        this.sending = true;
                        this.state = 'idle';
                        this.message = '';
                        fetch(form.action, {
                            method: 'POST',
                            body: new FormData(form),
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                        })
                        .then(res => res.json().then(body => ({ ok: res.ok, body })))
                        .then(res => {
                            this.sending = false;
                            this.state = res.ok ? 'success' : 'error';
                            this.message = res.body.message;
                            if (res.ok) setTimeout(() => { this.state = 'idle'; this.message = ''; }, 4000);
                        })
                        .catch(() => {
                            this.sending = false;
                            this.state = 'error';
                            this.message = 'Something went wrong. Please try again.';
                        });
                    }
                 }"
                 style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px;">
                <div style="display:flex; align-items:baseline; justify-content:space-between; gap:12px; margin-bottom:10px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Email status report</div>
                    <div style="font-size:11px; color:#64748b;">Snapshot of current versions, vulnerabilities, and updates</div>
                </div>
                <form action="{{ route('statamic.cp.d3-sentinel.send-report') }}"
                      method="POST"
                      x-on:submit.prevent="send($event.target)"
                      style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    @csrf
                    <input type="text"
                           name="email"
                           aria-label="Recipient email addresses"
                           value="{{ $statusEmail }}"
                           required
                           placeholder="email@example.com, another@example.com"
                           style="flex:1 1 220px; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b; min-width:0;">
                    <button type="button"
                            x-on:click="$dispatch('sentinel-preview-open', { url: @js(route('statamic.cp.d3-sentinel.preview-report')), title: 'Status report preview' })"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:7px 12px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        Preview
                    </button>
                    <button type="submit"
                            x-bind:disabled="sending"
                            x-bind:style="{ background: state === 'success' ? '#047857' : (state === 'error' ? '#ef4444' : '#0f172a') }"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#fff; background:#0f172a; border:none; padding:7px 14px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        <span x-show="sending" x-cloak><span style="display:inline-flex; align-items:center; gap:6px;">
                            <span aria-hidden="true" style="display:inline-block; font-size:14px; line-height:1; transform-origin:center; animation:sentinel-spin 1s linear infinite;">↻</span>
                            Sending…
                        </span></span>
                        <span x-show="!sending && state === 'success'" x-cloak>✓ Sent</span>
                        <span x-show="!sending && state === 'error'" x-cloak>✕ Failed</span>
                        <span x-show="!sending && state === 'idle'">Send Status Report</span>
                    </button>
                </form>
                <div x-show="message" x-cloak
                     x-bind:style="{ color: state === 'success' ? '#047857' : '#ef4444' }"
                     style="font-size:13px; margin-top:8px;"
                     x-text="message"></div>
            </div>

            @include('statamic-sentinel::utilities._schedule_card', [
                'key'    => 'status_report',
                'config' => $schedule['status_report'],
            ])

            @include('statamic-sentinel::utilities._sent_list', [
                'kind'    => 'status',
                'entries' => $sent_status,
            ])
        </div>

        {{-- Update Report tab --}}
        <div x-show="tab === 'update-report'" role="tabpanel" id="sentinel-panel-update-report" aria-labelledby="sentinel-tab-update-report" x-cloak>
            <div x-data="{
                    sending: false,
                    state: 'idle',
                    message: '',
                    canForce: false,
                    send(form, force = false) {
                        this.sending = true;
                        this.state = 'idle';
                        this.message = '';
                        this.canForce = false;
                        const data = new FormData(form);
                        if (force) data.set('force', '1');
                        fetch(form.action, {
                            method: 'POST',
                            body: data,
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                        })
                        .then(res => res.json().then(body => ({ ok: res.ok, body })))
                        .then(res => {
                            this.sending = false;
                            this.canForce = res.body.can_force === true;
                            if (res.ok) {
                                this.state = 'success';
                            } else if (this.canForce) {
                                this.state = 'notice';
                            } else {
                                this.state = 'error';
                            }
                            this.message = res.body.message;
                            if (res.ok) setTimeout(() => { this.state = 'idle'; this.message = ''; this.canForce = false; }, 4000);
                        })
                        .catch(() => {
                            this.sending = false;
                            this.state = 'error';
                            this.message = 'Something went wrong. Please try again.';
                        });
                    }
                 }"
                 style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px;">
                <div style="display:flex; align-items:baseline; justify-content:space-between; gap:12px; margin-bottom:10px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Email update report</div>
                    <div style="font-size:11px; color:#64748b;">Diff vs. previous snapshot</div>
                </div>
                <form x-ref="form"
                      action="{{ route('statamic.cp.d3-sentinel.send-update-report') }}"
                      method="POST"
                      x-on:submit.prevent="send($refs.form)"
                      style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    @csrf
                    <input type="text"
                           name="email"
                           aria-label="Recipient email addresses"
                           value="{{ $updateEmail }}"
                           required
                           placeholder="email@example.com, another@example.com"
                           style="flex:1 1 220px; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b; min-width:0;">
                    <button type="button"
                            x-on:click="$dispatch('sentinel-preview-open', { url: @js(route('statamic.cp.d3-sentinel.preview-update-report')), title: 'Update report preview' })"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:7px 12px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        Preview
                    </button>
                    <button type="submit"
                            x-bind:disabled="sending"
                            x-bind:style="{ background: state === 'success' ? '#047857' : (state === 'notice' ? '#f59e0b' : (state === 'error' ? '#ef4444' : '#0f172a')) }"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#fff; background:#0f172a; border:none; padding:7px 14px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        <span x-show="sending" x-cloak><span style="display:inline-flex; align-items:center; gap:6px;">
                            <span aria-hidden="true" style="display:inline-block; font-size:14px; line-height:1; transform-origin:center; animation:sentinel-spin 1s linear infinite;">↻</span>
                            Sending…
                        </span></span>
                        <span x-show="!sending && state === 'success'" x-cloak>✓ Sent</span>
                        <span x-show="!sending && state === 'notice'" x-cloak>Hang on</span>
                        <span x-show="!sending && state === 'error'" x-cloak>✕ Failed</span>
                        <span x-show="!sending && state === 'idle'">Send Update Report</span>
                    </button>
                </form>
                <div x-show="message" x-cloak>
                <div style="display:flex; align-items:center; gap:10px; font-size:13px; margin-top:8px;">
                    <span x-text="message" x-bind:style="{ color: state === 'success' ? '#047857' : (state === 'notice' ? '#f59e0b' : '#ef4444') }"></span>
                    <button type="button"
                            x-show="canForce && !sending"
                            x-on:click="send($refs.form, true)"
                            style="font-size:12px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:3px 10px; border-radius:5px; cursor:pointer; font-family:inherit;">
                        Send anyway
                    </button>
                </div>
                </div>
            </div>

            @include('statamic-sentinel::utilities._sent_list', [
                'kind'    => 'update',
                'entries' => $sent_update,
            ])
        </div>

        {{-- Plan Summary tab --}}
        <div x-show="tab === 'plan-summary'" role="tabpanel" id="sentinel-panel-plan-summary" aria-labelledby="sentinel-tab-plan-summary" x-cloak>

            {{-- Plan details --}}
            <div x-data="{
                    saving: false,
                    state: 'idle',
                    message: '',
                    save(form) {
                        this.saving = true;
                        this.state = 'idle';
                        this.message = '';
                        fetch(form.action, {
                            method: 'POST',
                            body: new FormData(form),
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                        })
                        .then(res => res.json().then(body => ({ ok: res.ok, body })))
                        .then(res => {
                            this.saving = false;
                            this.state = res.ok ? 'success' : 'error';
                            this.message = res.body.message;
                            if (res.ok) setTimeout(() => { this.state = 'idle'; this.message = ''; }, 4000);
                        })
                        .catch(() => {
                            this.saving = false;
                            this.state = 'error';
                            this.message = 'Something went wrong. Please try again.';
                        });
                    }
                 }"
                 style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px; margin-bottom:12px;">
                <div style="display:flex; align-items:baseline; justify-content:space-between; gap:12px; margin-bottom:12px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Plan details</div>
                    <div style="font-size:11px; color:#64748b;">Shown in the summary intro</div>
                </div>
                <form action="{{ route('statamic.cp.d3-sentinel.save-maintenance-plan') }}"
                      method="POST"
                      x-on:submit.prevent="save($event.target)">
                    @csrf
                    <div style="display:flex; flex-wrap:wrap; gap:12px;">
                        <label style="flex:1 1 100%; min-width:0; font-size:12px; color:#475569;">
                            <span style="display:block; margin-bottom:4px; font-weight:600; color:#0f172a;">Plan name</span>
                            <input type="text" name="plan_name" value="{{ $plan['plan_name'] ?? '' }}" placeholder="e.g. Gold Care Plan"
                                   style="width:100%; box-sizing:border-box; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b;">
                        </label>
                        <label style="flex:1 1 160px; min-width:0; font-size:12px; color:#475569;">
                            <span style="display:block; margin-bottom:4px; font-weight:600; color:#0f172a;">Start date</span>
                            <input type="date" name="start_date" value="{{ $plan['start_date'] ?? '' }}"
                                   style="width:100%; box-sizing:border-box; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b;">
                        </label>
                        <label style="flex:1 1 160px; min-width:0; font-size:12px; color:#475569;">
                            <span style="display:block; margin-bottom:4px; font-weight:600; color:#0f172a;">Expiry date</span>
                            <input type="date" name="expiry_date" value="{{ $plan['expiry_date'] ?? '' }}"
                                   style="width:100%; box-sizing:border-box; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b;">
                        </label>
                    </div>
                    <div style="display:flex; align-items:center; margin-top:12px;">
                        <button type="submit"
                                x-bind:disabled="saving"
                                x-bind:style="{ background: state === 'success' ? '#047857' : (state === 'error' ? '#ef4444' : '#0f172a') }"
                                style="margin-left:auto; flex-shrink:0; font-size:13px; font-weight:600; color:#fff; background:#0f172a; border:none; padding:7px 16px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                            <span x-show="saving" x-cloak>Saving…</span>
                            <span x-show="!saving && state === 'success'" x-cloak>✓ Saved</span>
                            <span x-show="!saving && state === 'error'" x-cloak>✕ Failed</span>
                            <span x-show="!saving && state === 'idle'">Save Plan Details</span>
                        </button>
                    </div>
                    <div x-show="message" x-cloak
                         x-bind:style="{ color: state === 'success' ? '#047857' : '#ef4444' }"
                         style="font-size:13px; margin-top:8px;"
                         x-text="message"></div>
                </form>
            </div>

            {{-- Send --}}
            <div x-data="{
                    sending: false,
                    state: 'idle',
                    message: '',
                    send(form) {
                        this.sending = true;
                        this.state = 'idle';
                        this.message = '';
                        fetch(form.action, {
                            method: 'POST',
                            body: new FormData(form),
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                        })
                        .then(res => res.json().then(body => ({ ok: res.ok, body })))
                        .then(res => {
                            this.sending = false;
                            this.state = res.ok ? 'success' : 'error';
                            this.message = res.body.message;
                            if (res.ok) setTimeout(() => { this.state = 'idle'; this.message = ''; }, 4000);
                        })
                        .catch(() => {
                            this.sending = false;
                            this.state = 'error';
                            this.message = 'Something went wrong. Please try again.';
                        });
                    }
                 }"
                 style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px;">
                <div style="display:flex; align-items:baseline; justify-content:space-between; gap:12px; margin-bottom:10px;">
                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Email plan summary</div>
                    <div style="font-size:11px; color:#64748b;">Update counts since the plan started</div>
                </div>
                <form action="{{ route('statamic.cp.d3-sentinel.send-maintenance-report') }}"
                      method="POST"
                      x-on:submit.prevent="send($event.target)"
                      style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    @csrf
                    <input type="text"
                           name="email"
                           aria-label="Recipient email addresses"
                           value="{{ $maintenanceEmail }}"
                           required
                           placeholder="email@example.com, another@example.com"
                           style="flex:1 1 220px; font-size:13px; padding:7px 12px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#1e293b; min-width:0;">
                    <button type="button"
                            x-on:click="$dispatch('sentinel-preview-open', { url: @js(route('statamic.cp.d3-sentinel.preview-maintenance-report')), title: 'Plan summary preview' })"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:7px 12px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        Preview
                    </button>
                    <button type="submit"
                            x-bind:disabled="sending"
                            x-bind:style="{ background: state === 'success' ? '#047857' : (state === 'error' ? '#ef4444' : '#0f172a') }"
                            style="flex-shrink:0; font-size:13px; font-weight:600; color:#fff; background:#0f172a; border:none; padding:7px 14px; border-radius:6px; cursor:pointer; white-space:nowrap;">
                        <span x-show="sending" x-cloak><span style="display:inline-flex; align-items:center; gap:6px;">
                            <span aria-hidden="true" style="display:inline-block; font-size:14px; line-height:1; transform-origin:center; animation:sentinel-spin 1s linear infinite;">↻</span>
                            Sending…
                        </span></span>
                        <span x-show="!sending && state === 'success'" x-cloak>✓ Sent</span>
                        <span x-show="!sending && state === 'error'" x-cloak>✕ Failed</span>
                        <span x-show="!sending && state === 'idle'">Send Plan Summary</span>
                    </button>
                </form>
                <div x-show="message" x-cloak
                     x-bind:style="{ color: state === 'success' ? '#047857' : '#ef4444' }"
                     style="font-size:13px; margin-top:8px;"
                     x-text="message"></div>
            </div>

            <div style="font-size:11px; color:#64748b; margin-top:10px; line-height:1.5;">Counts reflect changes recorded by Sentinel scans - run a scan (or hit Refresh) after each maintenance session for complete figures.</div>

            @include('statamic-sentinel::utilities._sent_list', [
                'kind'    => 'maintenance',
                'entries' => $sent_maintenance,
            ])
        </div>

        {{-- Users tab --}}
        <div x-show="tab === 'users'" role="tabpanel" id="sentinel-panel-users" aria-labelledby="sentinel-tab-users" x-cloak>

            @if (empty($users))

                <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:48px 24px; text-align:center;">
                    <p style="font-size:15px; font-weight:600; color:#0f172a; margin:0 0 6px 0;">No CP users found</p>
                    <p style="font-size:13px; color:#64748b; margin:0; line-height:1.55; max-width:420px; margin-left:auto; margin-right:auto;">Once other control-panel users sign in and browse, their activity and last login will appear here.</p>
                </div>

            @else

                <div style="border:1px solid #e2e8f0; border-radius:8px; overflow:hidden;">
                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:13px;">
                            <thead>
                                <tr style="background:#f8fafc; border-bottom:1px solid #e2e8f0;">
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">User</th>
                                    @if ($trackActivity)
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">Status</th>
                                    @endif
                                    <th style="text-align:left; padding:10px 14px; font-weight:600; color:#475569; white-space:nowrap;">Last login</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($users as $i => $u)
                                    @php
                                        $online = \D3Creative\Sentinel\Services\LastActiveService::isOnline($u['last_active'] ?? null, $onlineWindow);

                                        try {
                                            $activeHuman = ! empty($u['last_active']) ? \Carbon\Carbon::parse($u['last_active'])->diffForHumans() : null;
                                        } catch (\Throwable $e) {
                                            $activeHuman = null;
                                        }
                                        try {
                                            $loginHuman = ! empty($u['last_login']) ? \Carbon\Carbon::parse($u['last_login'])->diffForHumans() : null;
                                        } catch (\Throwable $e) {
                                            $loginHuman = null;
                                        }

                                        if ($online) {
                                            $dotColour = '#16a34a'; $statusColour = '#166534'; $statusText = 'Active ' . $activeHuman;
                                        } elseif ($activeHuman) {
                                            $dotColour = '#cbd5e1'; $statusColour = '#64748b'; $statusText = 'Last seen ' . $activeHuman;
                                        } else {
                                            $dotColour = '#cbd5e1'; $statusColour = '#94a3b8'; $statusText = 'No recent activity';
                                        }
                                    @endphp
                                    <tr @if (! $loop->last) style="border-bottom:1px solid #f1f5f9;" @endif>
                                        <td style="padding:10px 14px; vertical-align:top;">
                                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                                <span style="font-weight:600; color:#0f172a;">{{ $u['name'] ?? $u['email'] ?? 'Unknown' }}</span>
                                                @if (! empty($u['is_super']))
                                                    <span style="display:inline-flex; align-items:center; font-size:10px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding:1px 6px; border-radius:4px; color:#64748b; background:#fff; border:1px solid #cbd5e1;">Super</span>
                                                @endif
                                            </div>
                                            @if (! empty($u['email']) && ($u['name'] ?? null) !== $u['email'])
                                                <div style="font-size:12px; color:#64748b; margin-top:2px;">{{ $u['email'] }}</div>
                                            @endif
                                        </td>
                                        @if ($trackActivity)
                                        <td style="padding:10px 14px; white-space:nowrap; vertical-align:top;">
                                            <span style="display:inline-flex; align-items:center; gap:7px; color:{{ $statusColour }}; font-weight:500;">
                                                <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:{{ $dotColour }}; flex-shrink:0;"></span>
                                                {{ $statusText }}
                                            </span>
                                        </td>
                                        @endif
                                        <td style="padding:10px 14px; color:#475569; white-space:nowrap; vertical-align:top;">{{ $loginHuman ?? 'Never' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

            @endif

        </div>

        {{-- Content Freeze tab --}}
        <div x-show="tab === 'notify'" role="tabpanel" id="sentinel-panel-notify" aria-labelledby="sentinel-tab-notify" x-cloak>
            @include('statamic-sentinel::utilities._content_freeze', [
                'freeze_service' => $freeze,
                'freeze_current' => $freeze_current,
                'freeze_history' => $freeze_history,
            ])
        </div>
        @endif

    </div>
    {{-- /Tabs --}}

    {{-- Footer --}}
    <div style="display:flex; align-items:center; justify-content:flex-start; margin-top:16px; padding-top:14px;">
        <p style="font-size:12px; color:rgb(63 63 71); margin:0; letter-spacing:-0.01em;">
            Sentinel{!! $sentinelBrandSuffix !!}. Platform and dependency audits for Statamic sites.
        </p>
    </div>

    @if ($isSuper)
    {{-- Email preview modal, shared by every preview (reports, sent emails, Notify
         emails). Phone narrows the frame to 375px, so the emails' own narrow-screen
         rules apply exactly as they would on a phone. The choice sticks between
         previews until the page reloads. --}}
    <div x-data="{ src: '', title: '', device: 'desktop' }"
         x-on:sentinel-preview-open.window="
            title = $event.detail.title;
            src = $event.detail.url;
            $refs.dlg.showModal();
         "
         x-cloak>
        <dialog x-ref="dlg"
                aria-labelledby="sentinel-preview-title"
                x-on:click.self="$refs.dlg.close()"
                x-on:close="src = ''"
                style="position:fixed; top:50%; left:50%; transform:translate(-50%,-50%); width:min(960px,95vw); height:min(820px,90vh); margin:0; padding:0; border:none; border-radius:10px; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.25);">
            {{-- Flex column on an inner wrapper, not the dialog: an inline display on
                 <dialog> would override the browser hiding it while closed. --}}
            <div style="display:flex; flex-direction:column; height:100%;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 14px; border-bottom:1px solid #e2e8f0; background:#f8fafc; flex-shrink:0;">
                <strong id="sentinel-preview-title" style="font-size:13px; color:#0f172a; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" x-text="title"></strong>
                <div style="display:flex; align-items:center; gap:8px; flex-shrink:0;">
                    <div role="group" aria-label="Preview width" style="display:inline-flex; padding:2px; border:1px solid #e2e8f0; border-radius:6px; background:#fff;">
                        <button type="button"
                                x-on:click="device = 'desktop'"
                                x-bind:aria-pressed="device === 'desktop'"
                                x-bind:style="{ background: device === 'desktop' ? '#0f172a' : 'transparent', color: device === 'desktop' ? '#fff' : '#475569' }"
                                style="font-size:12px; font-weight:600; padding:3px 10px; border:0; border-radius:4px; cursor:pointer; font-family:inherit;">
                            Desktop
                        </button>
                        <button type="button"
                                x-on:click="device = 'phone'"
                                x-bind:aria-pressed="device === 'phone'"
                                x-bind:style="{ background: device === 'phone' ? '#0f172a' : 'transparent', color: device === 'phone' ? '#fff' : '#475569' }"
                                style="font-size:12px; font-weight:600; padding:3px 10px; border:0; border-radius:4px; cursor:pointer; font-family:inherit;">
                            Phone
                        </button>
                    </div>
                    <button type="button"
                            x-on:click="$refs.dlg.close()"
                            style="font-size:12px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:4px 10px; border-radius:5px; cursor:pointer; font-family:inherit;">
                        Close
                    </button>
                </div>
            </div>
            <div x-bind:style="{ background: device === 'phone' ? '#e2e8f0' : '#fff' }"
                 style="flex:1; min-height:0; overflow:auto; background:#fff;">
                {{-- sandbox: the previews are same-origin CP pages, and stored
                     sent-email snapshots are re-served as-is, so a slip in an
                     email template must not run script with the CP's origin. --}}
                <iframe x-bind:src="src"
                        sandbox
                        title="Email preview"
                        x-bind:style="{ width: device === 'phone' ? '375px' : '100%', borderLeft: device === 'phone' ? '1px solid #cbd5e1' : 'none', borderRight: device === 'phone' ? '1px solid #cbd5e1' : 'none' }"
                        style="display:block; width:100%; height:100%; margin:0 auto; border:none; background:#fff;"></iframe>
            </div>
            </div>
        </dialog>
    </div>

    {{-- Confirm modal (shared by row-delete buttons in History and Sent Emails tables) --}}
    <div x-data="{
            message: '',
            confirmLabel: 'Delete',
            onConfirm: null
         }"
         x-on:sentinel-confirm-open.window="
            message      = $event.detail.message      || 'Are you sure?';
            confirmLabel = $event.detail.confirmLabel || 'Delete';
            onConfirm    = $event.detail.onConfirm    || null;
            $refs.cdlg.showModal();
         "
         x-cloak>
        <dialog x-ref="cdlg"
                aria-labelledby="sentinel-confirm-title"
                aria-describedby="sentinel-confirm-message"
                x-on:click.self="$refs.cdlg.close()"
                x-on:close="onConfirm = null"
                style="position:fixed; top:50%; left:50%; transform:translate(-50%,-50%); width:min(440px,90vw); margin:0; padding:0; border:none; border-radius:10px; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.25);">
            <div style="padding:20px 24px;">
                <h2 id="sentinel-confirm-title" style="font-size:15px; font-weight:600; color:#0f172a; margin:0 0 8px 0;">Confirm delete</h2>
                <p id="sentinel-confirm-message" style="font-size:13px; color:#475569; margin:0; line-height:1.55;" x-text="message"></p>
            </div>
            <div style="display:flex; align-items:center; justify-content:flex-end; gap:8px; padding:12px 24px; background:#f8fafc; border-top:1px solid #e2e8f0;">
                <button type="button"
                        x-on:click="$refs.cdlg.close()"
                        style="font-size:13px; font-weight:600; color:#0f172a; background:#fff; border:1px solid #e2e8f0; padding:7px 14px; border-radius:6px; cursor:pointer; font-family:inherit;">
                    Cancel
                </button>
                <button type="button"
                        x-on:click="(() => {
                            const cb = onConfirm;
                            $refs.cdlg.close();
                            if (cb) cb();
                        })()"
                        x-text="confirmLabel"
                        style="font-size:13px; font-weight:600; color:#fff; background:#dc2626; border:none; padding:7px 14px; border-radius:6px; cursor:pointer; font-family:inherit;"></button>
            </div>
        </dialog>
    </div>
    @endif

@endif

</div>

@endsection
