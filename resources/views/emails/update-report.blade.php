<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="format-detection" content="telephone=no,address=no,email=no,date=no,url=no">
    <title>Statamic CMS Update Report</title>
    <style>
        /* Summary rows always stack the version + pills under the description.
           On narrow screens the remaining two-column rows (package lists)
           stack too. */
        @media only screen and (max-width:480px) {
            .sentinel-row-cell { display:block !important; width:100% !important; box-sizing:border-box !important; }
            .sentinel-row-meta {
                text-align:left !important;
                padding-top:2px !important;
                white-space:normal !important;
            }
            .sentinel-row-meta .sentinel-pill { margin-left:0 !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background:#f1f5f9; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; font-size:14px; color:#1e293b;">

<div style="display:none; max-height:0; overflow:hidden; mso-hide:all; font-size:1px; line-height:1px; color:#f1f5f9;">
    {{ $preheader }}
</div>
<div style="display:none; max-height:0; overflow:hidden;">
    &#847; &zwnj; &nbsp; &#847; &zwnj; &nbsp; &#847; &zwnj; &nbsp; &#847; &zwnj; &nbsp;
</div>

@php
    $platform = $report['platform'];
    $composer = $report['composer'];
    $npm      = $report['npm'];
    $vulns    = $report['vulns'];
    $license  = $report['license'] ?? ['from' => null, 'to' => null, 'changed' => false];

    $platformChanged     = array_filter($platform, fn($p) => $p['changed'] || ! empty($p['security_fixed']));
    $platformChangeCount = count($platformChanged);

    // The green tick beside "Security update applied", embedded once however
    // many rows show it (each embed is another attachment).
    $securityApplied = fn (array $p) => ! empty($p['security_update']) || ! empty($p['security_fixed']);
    $securityTick = array_filter($platform, $securityApplied)
        ? \D3Creative\Sentinel\Support\InlineImage::bundled('security-tick.png', $message ?? null)
        : null;

    $composerChanges = count($composer['updated']) + count($composer['added']) + count($composer['removed']);
    $npmChanges      = count($npm['updated'])      + count($npm['added'])      + count($npm['removed']);

    $vulnsResolved = $vulns['composer_resolved']   + $vulns['npm_resolved'];
    $vulnsIntro    = $vulns['composer_introduced'] + $vulns['npm_introduced'];
    // Carried over unchanged, so not a change, but listed so the client sees
    // what's outstanding. Missing from reports stored before it existed.
    $vulnsOpen     = ($vulns['composer_open'] ?? 0) + ($vulns['npm_open'] ?? 0);

    // A licence row is shown whenever licensing exists in either snapshot.
    // A change landing on renewal/invalid is an alert; other changes are neutral.
    $licenseChanged = ! empty($license['changed']) && (($license['from'] ?? null) !== null || ($license['to'] ?? null) !== null);
    $licenseAlert   = $licenseChanged && in_array($license['to'] ?? null, ['renewal', 'invalid']);

    $hasAnyChange = $platformChangeCount > 0 || $composerChanges > 0 || $npmChanges > 0 || $vulnsResolved > 0 || $vulnsIntro > 0 || $licenseChanged;

    $licenseLabel = fn($s) => [
        'ok' => 'Licensed', 'renewal' => 'Renewal due', 'invalid' => 'Not licensed',
        'trial' => 'Trial', 'free' => 'Free edition', 'unknown' => 'Unverified',
    ][$s] ?? '-';

    // Pill colour for the current licence status, matching the widget/utility:
    // red for states that need action, green for active, grey otherwise.
    $licenseColour = fn($s) => in_array($s, ['renewal', 'invalid']) ? '#dc2626' : ($s === 'ok' ? '#047857' : '#64748b');

    // Outstanding (new or still open) advisories, split by whether a note
    // explains them. A noted one has been looked at, so it doesn't "need
    // attention", but the opening still says it's there.
    $notedVulns   = 0;
    $unnotedVulns = 0;
    foreach (array_merge(
        $vulns['composer_introduced_packages'] ?? [], $vulns['npm_introduced_packages'] ?? [],
        $vulns['composer_open_packages'] ?? [],       $vulns['npm_open_packages'] ?? []
    ) as $p) {
        if (\D3Creative\Sentinel\Services\PackageNoteService::forEntry($notes ?? [], $p)) {
            $notedVulns += $p['count'] ?? 1;
        } else {
            $unnotedVulns += $p['count'] ?? 1;
        }
    }
    $vulnCount   = fn($n) => $n . ' ' . ($n === 1 ? 'vulnerability' : 'vulnerabilities');
    $notedPhrase = fn($n) => $n === 1 ? 'has a note' : 'have notes';

    if ($unnotedVulns > 0) {
        $intro = 'Your Statamic website has been updated, but ' . $vulnCount($unnotedVulns)
            . ($unnotedVulns === 1 ? ' needs' : ' need') . ' attention.'
            . ($notedVulns > 0 ? ' ' . $notedVulns . ' more ' . $notedPhrase($notedVulns) . ' below.' : '');
    } elseif ($licenseAlert) {
        $intro = 'Your Statamic website has been updated. Your licence is now due for renewal.';
    } elseif ($hasAnyChange && $notedVulns > 0) {
        $intro = 'Your Statamic website has been updated. ' . $vulnCount($notedVulns) . ' ' . $notedPhrase($notedVulns) . ' below.';
    } elseif ($hasAnyChange) {
        $intro = 'Your Statamic website has been updated.';
    } else {
        $intro = 'No updates have been applied to your Statamic website since the last report.';
    }

    // The detail under the opening: how many packages moved and by how much,
    // e.g. "50 npm packages (1 major, 7 minor, 42 patch) and 20 Composer
    // packages (...) updated since the last report, including Statamic
    // 6.35.0 → 6.36.0." A version that isn't X.Y (a branch install, a
    // package added for a security fix) counts in the total but no tier.
    $updatedSummary = function (array $eco, string $label) {
        $count = count($eco['updated'] ?? []);
        if ($count === 0) return null;

        $tiers = ['major' => 0, 'minor' => 0, 'patch' => 0];
        foreach ($eco['updated'] as $u) {
            if ($tier = \D3Creative\Sentinel\Services\UpdateReportBuilder::updateTier($u['from'] ?? null, $u['to'] ?? null)) $tiers[$tier]++;
        }
        $parts = [];
        foreach (array_filter($tiers) as $tier => $n) $parts[] = $n . ' ' . $tier;

        return $count . ' ' . $label . ' ' . \Illuminate\Support\Str::plural('package', $count) . ($parts ? ' (' . implode(', ', $parts) . ')' : '');
    };
    $andList = fn (array $list) => count($list) > 1 ? implode(', ', array_slice($list, 0, -1)) . ' and ' . end($list) : ($list[0] ?? '');

    $updatedParts = array_values(array_filter([$updatedSummary($npm, 'npm'), $updatedSummary($composer, 'Composer')]));
    $platformMoves = [];
    foreach (['statamic' => 'Statamic', 'laravel' => 'Laravel'] as $key => $name) {
        if (! empty($platform[$key]['changed'])) {
            $platformMoves[] = $name . ' ' . $platform[$key]['from'] . ' → ' . $platform[$key]['to'];
        }
    }
    $introDetail = $updatedParts
        ? $andList($updatedParts) . ' updated since the last report' . ($platformMoves ? ', including ' . $andList($platformMoves) : '') . '.'
        : null;

    // Date the report by the scan it describes. A forced resend replays an
    // older report, and stamping it with today made old changes look new.
    try {
        $sentDate = ! empty($report['to_recorded_at'])
            ? \Carbon\Carbon::parse($report['to_recorded_at'])->format('j M Y, H:i')
            : now()->format('j M Y, H:i');
    } catch (\Throwable $e) {
        $sentDate = now()->format('j M Y, H:i');
    }

    // Inline helpers - keep email template self-contained
    $platformRow = function (string $label, array $p) {
        $changed = $p['changed'] ?? false;
        $from    = $p['from'] ?? null;
        $to      = $p['to'] ?? null;
        // A security fix (Statamic or Laravel past a security release, or
        // PHP's advisory flag cleared) shows the tick in place of the pill:
        // it says more than "Updated", and implies it.
        $fixed   = ! empty($p['security_update']) || ! empty($p['security_fixed']);

        return [
            'label'   => $label,
            'badge'   => $changed ? 'Updated' : 'No change',
            'colour'  => $changed ? '#047857' : '#64748b',
            'security' => $fixed,
            'detail'  => $changed
                ? ($from . ' → ' . $to)
                : ($to ?? $from ?? '-'),
            'changed' => $changed,
        ];
    };

    $ecosystemSummary = function (array $eco) {
        $u = count($eco['updated']);
        $a = count($eco['added']);
        $r = count($eco['removed']);

        if ($u + $a + $r === 0) return ['badge' => 'No change', 'extra' => null, 'colour' => '#64748b'];

        $parts = [];
        if ($u) $parts[] = $u . ' updated';
        if ($a) $parts[] = $a . ' added';
        if ($r) $parts[] = $r . ' removed';

        // The first count in the pill, the rest as plain text beside it.
        return ['badge' => array_shift($parts), 'extra' => $parts ? implode(', ', $parts) : null, 'colour' => '#047857'];
    };
@endphp

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f1f5f9;">
<tr>
<td align="center" style="padding:32px 16px;">
<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="max-width:640px; width:100%; background:#ffffff; border-radius:12px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.1);">
<tr><td>

    {{-- Header --}}
    <div style="background:#0f172a; padding:24px 32px;">
        <div style="font-size:18px; font-weight:700; letter-spacing:-0.02em;">@foreach ($hosts as $i => $h)@if ($i)<span style="color:#cbd5e1;">, </span>@endif<a href="https://{{ $h }}" style="color:#ffffff; text-decoration:none;">{{ $h }}</a>@endforeach</div>
        <div style="font-size:13px; color:#cbd5e1; margin-top:4px;">Statamic CMS Update Report</div>
        <div style="font-size:13px; color:#cbd5e1; margin-top:2px;">{{ $sentDate }}</div>
    </div>

    <div style="padding:28px 32px;">

        {{-- Opening message: plain text, matching the Plan Summary intro --}}
        <div style="margin-bottom:24px;">
            <div style="font-size:15px; font-weight:600; color:#0f172a; line-height:1.4;">{{ $intro }}</div>
            @if ($introDetail)
                <div style="font-size:15px; font-weight:400; color:#0f172a; line-height:1.55; margin-top:8px;">{{ $introDetail }}</div>
            @endif
        </div>

        {{-- Platform rows: Statamic / Laravel / PHP --}}
        @foreach ([
            ['key' => 'statamic', 'label' => 'Statamic', 'description' => 'The CMS that powers your website'],
            ['key' => 'laravel',  'label' => 'Laravel',  'description' => 'The framework Statamic is built on'],
            ['key' => 'php',      'label' => 'PHP',      'description' => 'The language Laravel is built on'],
        ] as $row)
            @php $r = $platformRow($row['label'], $platform[$row['key']]); @endphp
            @if (! $loop->first)
                <div style="border-top:1px solid #e2e8f0; margin:18px 0;"></div>
            @endif
            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:10px;">
                <tr>
                    <td class="sentinel-row-cell" style="padding:12px 16px; vertical-align:middle;">
                        {{-- Version beside the title, pill underneath the description. --}}
                        <div style="font-size:15px; font-weight:600; color:#0f172a;">@if ($row['key'] === 'statamic' && ($statamicIcon = \D3Creative\Sentinel\Support\StatamicIcon::src($message ?? null)))<img src="{{ $statamicIcon }}" width="16" height="16" alt="" style="display:inline-block; width:16px; height:16px; vertical-align:-2px; margin-right:7px; border:0;">@endif{{ $r['label'] }}<span style="font-weight:500; color:#475569; margin-left:8px; font-variant-numeric:tabular-nums;">@if ($r['changed']){{ $platform[$row['key']]['from'] }} <span style="color:#94a3b8;">→</span> <strong style="color:#0f172a;">{{ $platform[$row['key']]['to'] }}</strong>@else{{ $r['detail'] }}@endif</span>@if ($n = (int) ($platform[$row['key']]['behind'] ?? 0))<span style="font-weight:400; color:#64748b; margin-left:6px; font-size:13px;">· {{ $n }} behind</span>@endif</div>
                        <div style="font-size:13px; color:#475569; margin-top:3px;">{{ $row['description'] }}</div>
                        <div class="sentinel-row-meta" style="margin-top:8px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; line-height:1.8;">
                            @if ($r['security'])
                                <span style="display:inline-block; white-space:nowrap; color:#047857; font-weight:500; margin:2px 0;">@if ($securityTick)<img src="{{ $securityTick }}" width="14" height="14" alt="" style="display:inline-block; width:14px; height:14px; vertical-align:-3px; margin-right:5px; border:0;">@endif<span>Security update applied</span></span>
                            @else
                                <span class="sentinel-pill" style="display:inline-block; text-transform:uppercase; letter-spacing:0.04em; margin:2px 6px 2px 0; font-size:10.5px; font-weight:500; padding:1px 7px; border-radius:4px; color:#fff; border:1px solid {{ $r['colour'] }}; background:{{ $r['colour'] }};">{{ $r['badge'] }}</span>
                            @endif
                        </div>
                    </td>
                </tr>
            </table>
        @endforeach

        {{-- Composer section --}}
        @php $cs = $ecosystemSummary($composer); @endphp
        <div style="border-top:1px solid #e2e8f0; margin:18px 0;"></div>
        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:10px;">
            <tr style="{{ $composerChanges > 0 ? 'border-bottom:1px solid #f1f5f9;' : '' }}">
                <td class="sentinel-row-cell" style="padding:12px 16px; vertical-align:middle;">
                    <div style="font-size:15px; font-weight:600; color:#0f172a;">Composer</div>
                    <div style="font-size:13px; color:#475569; margin-top:3px;">Third-party PHP packages your site uses</div>
                    <div class="sentinel-row-meta" style="margin-top:8px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; line-height:1.8;">
                        <span class="sentinel-pill" style="display:inline-block; text-transform:uppercase; letter-spacing:0.04em; margin:2px 6px 2px 0; font-size:10.5px; font-weight:500; padding:1px 7px; border-radius:4px; color:#fff; border:1px solid {{ $cs['colour'] }}; background:{{ $cs['colour'] }};">{{ $cs['badge'] }}</span>@if ($cs['extra'])<span style="color:#64748b;">{{ $cs['extra'] }}</span>@endif
                    </div>
                </td>
            </tr>
            @foreach ($composer['updated'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        @if ($pkg['from'] && $pkg['to'])
                            {{ $pkg['from'] }} <span style="color:#94a3b8;">→</span> <strong style="color:#0f172a;">{{ $pkg['to'] }}</strong>
                        @elseif ($pkg['to'])
                            <strong style="color:#0f172a;">{{ $pkg['to'] }}</strong>
                        @endif
                    </td>
                </tr>
            @endforeach
            @foreach ($composer['added'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#047857; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        added at {{ $pkg['to'] }}
                    </td>
                </tr>
            @endforeach
            @foreach ($composer['removed'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#64748b; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        removed{{ $pkg['from'] ? ' (was ' . $pkg['from'] . ')' : '' }}
                    </td>
                </tr>
            @endforeach
        </table>

        {{-- npm section --}}
        @php $ns = $ecosystemSummary($npm); @endphp
        <div style="border-top:1px solid #e2e8f0; margin:18px 0;"></div>
        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:10px;">
            <tr style="{{ $npmChanges > 0 ? 'border-bottom:1px solid #f1f5f9;' : '' }}">
                <td class="sentinel-row-cell" style="padding:12px 16px; vertical-align:middle;">
                    <div style="font-size:15px; font-weight:600; color:#0f172a;">npm</div>
                    <div style="font-size:13px; color:#475569; margin-top:3px;">Third-party JavaScript packages your site uses</div>
                    <div class="sentinel-row-meta" style="margin-top:8px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; line-height:1.8;">
                        <span class="sentinel-pill" style="display:inline-block; text-transform:uppercase; letter-spacing:0.04em; margin:2px 6px 2px 0; font-size:10.5px; font-weight:500; padding:1px 7px; border-radius:4px; color:#fff; border:1px solid {{ $ns['colour'] }}; background:{{ $ns['colour'] }};">{{ $ns['badge'] }}</span>@if ($ns['extra'])<span style="color:#64748b;">{{ $ns['extra'] }}</span>@endif
                    </div>
                </td>
            </tr>
            @foreach ($npm['updated'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        @if ($pkg['from'] && $pkg['to'])
                            {{ $pkg['from'] }} <span style="color:#94a3b8;">→</span> <strong style="color:#0f172a;">{{ $pkg['to'] }}</strong>
                        @elseif ($pkg['to'])
                            <strong style="color:#0f172a;">{{ $pkg['to'] }}</strong>
                        @endif
                    </td>
                </tr>
            @endforeach
            @foreach ($npm['added'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#047857; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        added at {{ $pkg['to'] }}
                    </td>
                </tr>
            @endforeach
            @foreach ($npm['removed'] as $pkg)
                <tr style="border-top:1px solid #f1f5f9;">
                    <td class="sentinel-row-cell" style="padding:8px 16px; font-size:13px; color:#0f172a;">{{ $pkg['name'] }}@if (! empty($pkg['security'])) <span style="color:#047857; font-size:12px; white-space:nowrap;">(security update)</span>@endif</td>
                    <td align="right" class="sentinel-row-cell sentinel-row-meta" style="padding:8px 16px; font-size:12px; color:#64748b; font-variant-numeric:tabular-nums; white-space:nowrap;">
                        removed{{ $pkg['from'] ? ' (was ' . $pkg['from'] . ')' : '' }}
                    </td>
                </tr>
            @endforeach
        </table>

        {{-- Vulnerabilities (only when relevant) --}}
        {{-- Fixed vulnerabilities show as "(security update)" in the package
             lists above; this lists only what's still outstanding. --}}
        @if ($vulnsIntro > 0 || $vulnsOpen > 0)
            @php
                // Split into Composer and npm. In each, every package (or group
                // under the dependency that pulls it in) is a heading with its
                // notes underneath. A status label is only needed when an
                // ecosystem lists more than one status.
                $vulnEcosystems = [];
                foreach (['composer' => 'Composer', 'npm' => 'npm'] as $vulnEco => $vulnEcoLabel) {
                    $vulnEcoSections = \D3Creative\Sentinel\Support\VulnerabilityGroups::build(
                        array_filter($vulns, fn ($key) => str_starts_with($key, $vulnEco . '_'), ARRAY_FILTER_USE_KEY),
                        $notes ?? []
                    );
                    if (! empty($vulnEcoSections)) {
                        $vulnEcosystems[] = ['label' => $vulnEcoLabel, 'sections' => $vulnEcoSections];
                    }
                }
                $vulnStatus   = [
                    'new'      => ['label' => 'New',        'colour' => '#dc2626'],
                    'open'     => ['label' => 'Still open', 'colour' => '#b45309'],
                ];
            @endphp
            <div style="border-top:1px solid #e2e8f0; margin:18px 0;"></div>
            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:10px;">
                {{-- Heading styled like the Composer and npm sections: title,
                     description, then a pill per status. --}}
                <tr>
                    <td colspan="2" class="sentinel-row-cell" style="padding:12px 16px; vertical-align:middle;">
                        <div style="font-size:15px; font-weight:600; color:#0f172a;">Vulnerabilities</div>
                        <div style="font-size:13px; color:#475569; margin-top:3px;">Packages with known security issues</div>
                        <div class="sentinel-row-meta" style="margin-top:8px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; line-height:1.8;">
                            @foreach ([[$vulnsIntro, 'new', '#dc2626'], [$vulnsOpen, 'still open', '#b45309']] as [$vulnCount, $vulnLabel, $vulnColour])
                                @if ($vulnCount > 0)
                                    <span class="sentinel-pill" style="display:inline-block; text-transform:uppercase; letter-spacing:0.04em; margin:2px 6px 2px 0; font-size:10.5px; font-weight:500; padding:1px 7px; border-radius:4px; color:#fff; border:1px solid {{ $vulnColour }}; background:{{ $vulnColour }};">{{ $vulnCount }} {{ $vulnLabel }}</span>
                                @endif
                            @endforeach
                        </div>
                    </td>
                </tr>
                @foreach ($vulnEcosystems as $vulnEcosystem)
                    @php $vulnLabels = count($vulnEcosystem['sections']) > 1; @endphp
                    <tr style="border-top:1px solid #f1f5f9;">
                        <td colspan="2" style="padding:12px 16px;">
                            <div style="font-size:14px; font-weight:600; color:#0f172a; margin-bottom:8px;">{{ $vulnEcosystem['label'] }}</div>
                            @foreach ($vulnEcosystem['sections'] as $section)
                                @if ($vulnLabels)
                                    <div style="font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; color:{{ $vulnStatus[$section['status']]['colour'] }}; {{ $loop->first ? '' : 'margin-top:14px;' }}">{{ $vulnStatus[$section['status']]['label'] }}</div>
                                @endif
                                @foreach ($section['groups'] as $group)
                                    <div style="{{ $vulnLabels ? 'margin-top:6px;' : ($loop->first ? '' : 'margin-top:12px;') }}">
                                        <div style="font-size:13px; font-weight:600; color:#0f172a;">{{ $group['title'] }}</div>
                                        @foreach ($group['notes'] as $note)
                                            <div style="font-size:12px; line-height:1.5; color:#475569; margin-top:3px;">@if ($note['label'])<strong style="color:#0f172a;">{{ $note['label'] }}:</strong> @endif{!! nl2br(e($note['text'])) !!}</div>
                                        @endforeach
                                    </div>
                                @endforeach
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </table>
        @endif

        {{-- Statamic licence: shown on its own below the packages, since it's
             not a dependency like the rows above. A rule separates the two. --}}
        @if (($license['to'] ?? null) !== null || ($license['from'] ?? null) !== null)
            <div style="border-top:1px solid #e2e8f0; margin:18px 0;"></div>
            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; margin-bottom:10px;">
                <tr>
                    <td class="sentinel-row-cell" style="padding:12px 16px; vertical-align:middle;">
                        <div style="font-size:15px; font-weight:600; color:#0f172a;">Statamic Licence Status</div>
                        <div style="font-size:13px; color:#475569; margin-top:3px;">The commercial licence for your CMS</div>
                        <div class="sentinel-row-meta" style="margin-top:8px; font-size:12px; color:#475569; font-variant-numeric:tabular-nums; line-height:1.8;">
                            @php $licenseNow = $license['to'] ?? $license['from']; @endphp
                            @if ($licenseChanged)
                                <span style="margin-right:4px;">{{ $licenseLabel($license['from']) }} <span style="color:#94a3b8;">→</span></span>
                            @endif
                            <span class="sentinel-pill" style="display:inline-block; text-transform:uppercase; letter-spacing:0.04em; margin:2px 6px 2px 0; font-size:10.5px; font-weight:500; padding:1px 7px; border-radius:4px; color:#fff; border:1px solid {{ $licenseColour($licenseNow) }}; background:{{ $licenseColour($licenseNow) }};">{{ $licenseLabel($licenseNow) }}</span>
                        </div>
                    </td>
                </tr>
            </table>
        @endif

    </div>

    {{-- Footer --}}
    @include('statamic-sentinel::emails._footer', ['lead' => 'This report was generated by', 'campaign' => 'update-report'])

</td></tr>
</table>
</td>
</tr>
</table>

</body>
</html>
