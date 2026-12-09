<?php

namespace D3Creative\Sentinel\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use D3Creative\Sentinel\Services\AuditService;
use D3Creative\Sentinel\Services\ContentFreezeService;
use D3Creative\Sentinel\Services\HistoryService;
use D3Creative\Sentinel\Services\MaintenancePlanService;
use D3Creative\Sentinel\Services\MaintenanceReportBuilder;
use D3Creative\Sentinel\Services\PackageNoteService;
use D3Creative\Sentinel\Services\ReportSender;
use D3Creative\Sentinel\Services\ScheduleService;
use D3Creative\Sentinel\Services\SentMailService;
use D3Creative\Sentinel\Services\UpdateReportBuilder;
use D3Creative\Sentinel\Http\Controllers\Concerns\IdentifiesActor;
use D3Creative\Sentinel\Support\ReportHosts;

class SentinelController extends Controller
{
    use IdentifiesActor;

    private const MAX_RECIPIENTS = 10;

    public function sendReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $recipientResult = $this->validateRecipientsInput($request->input('email', ''));
        if ($recipientResult instanceof \Illuminate\Http\JsonResponse) {
            return $recipientResult;
        }

        $result = (new ReportSender())->sendStatus($recipientResult);

        $status = $this->statusFor($result);

        return response()->json(['message' => $result['message']], $status);
    }

    public function sendUpdateReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $recipientResult = $this->validateRecipientsInput($request->input('email', ''));
        if ($recipientResult instanceof \Illuminate\Http\JsonResponse) {
            return $recipientResult;
        }

        $result = (new ReportSender())->sendUpdate($recipientResult, $request->boolean('force'));

        $status = $this->statusFor($result);

        $payload = ['message' => $result['message']];
        if (! empty($result['can_force'])) {
            $payload['can_force'] = true;
        }

        return response()->json($payload, $status);
    }

    public function sendMaintenanceReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $recipientResult = $this->validateRecipientsInput($request->input('email', ''));
        if ($recipientResult instanceof \Illuminate\Http\JsonResponse) {
            return $recipientResult;
        }

        $result = (new ReportSender())->sendMaintenance($recipientResult);

        $status = $this->statusFor($result);

        return response()->json(['message' => $result['message']], $status);
    }

    public function saveMaintenancePlan(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $validator = Validator::make($request->all(), [
            'plan_name'   => ['nullable', 'string', 'max:100'],
            'start_date'  => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $input = $validator->validated();

        $start  = $this->normaliseDate($input['start_date']  ?? null);
        $expiry = $this->normaliseDate($input['expiry_date'] ?? null);

        if ($start && $expiry && $expiry < $start) {
            return response()->json(['message' => 'The expiry date must be on or after the start date.'], 422);
        }

        $saved = app(MaintenancePlanService::class)->save([
            'plan_name'   => ($input['plan_name'] ?? '') !== '' ? $input['plan_name'] : null,
            'start_date'  => $start,
            'expiry_date' => $expiry,
        ]);

        if (! $saved) {
            return response()->json(['message' => 'Failed to save plan details. Check storage permissions.'], 500);
        }

        return response()->json(['message' => 'Plan details saved.'], 200);
    }

    /**
     * Save, replace or (with an empty note) remove the note on one package.
     * The update report shows it next to that package's vulnerabilities and
     * any it pulls in.
     */
    public function savePackageNote(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $validator = Validator::make($request->all(), [
            'ecosystem' => ['required', 'string', 'in:' . implode(',', PackageNoteService::ECOSYSTEMS)],
            // Composer `vendor/name`, npm `name` or `@scope/name`.
            'package'   => ['required', 'string', 'max:214', 'regex:/^@?[A-Za-z0-9][A-Za-z0-9._~-]*(\/[A-Za-z0-9][A-Za-z0-9._~-]*)?$/'],
            'note'      => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $input = $validator->validated();
        $note  = trim((string) ($input['note'] ?? ''));

        $saved = app(PackageNoteService::class)->set($input['ecosystem'], $input['package'], $note, $this->actorId());

        if (! $saved) {
            return response()->json(['message' => 'Failed to save the note. Check storage permissions.'], 500);
        }

        return response()->json([
            'message' => $note === '' ? 'Note removed.' : 'Note saved.',
            'note'    => $note,
        ], 200);
    }

    /**
     * Normalise a validated date input to a plain Y-m-d string, or null.
     */
    protected function normaliseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function saveSchedule(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $store    = app(ScheduleService::class);
        $config   = $store->all();
        $defaults = $store->defaults();
        $touched  = false;

        // Each tab posts only its own report key; the other report's saved
        // config stays untouched. Skip keys not present in the request so
        // saving the Status Report schedule doesn't wipe the Update Report
        // schedule (and vice versa).
        foreach (ScheduleService::REPORT_KEYS as $key) {
            if (! $request->has($key)) {
                continue;
            }

            $touched    = true;
            $input      = $request->input($key, []);

            if (! is_array($input)) {
                return response()->json(['message' => 'Invalid schedule data.'], 422);
            }

            $recipients = $this->parseRecipients($input['recipients'] ?? '');

            $validator = Validator::make([
                'enabled'      => isset($input['enabled']) ? filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN) : false,
                'frequency'    => $input['frequency']    ?? null,
                'time'         => $input['time']         ?? null,
                'day_of_week'  => $input['day_of_week']  ?? null,
                'day_of_month' => $input['day_of_month'] ?? null,
                'recipients'   => $recipients,
            ], [
                'enabled'      => ['required', 'boolean'],
                'frequency'    => ['required', 'in:' . implode(',', ScheduleService::FREQUENCIES)],
                'time'         => ['required', 'date_format:H:i'],
                'day_of_week'  => ['required', 'integer', 'between:0,6'],
                'day_of_month' => ['required', 'integer', 'between:1,28'],
                'recipients'   => ['array', 'max:' . self::MAX_RECIPIENTS],
                'recipients.*' => ['email'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => $validator->errors()->first(),
                ], 422);
            }

            $validated = $validator->validated();

            if ($validated['enabled'] && empty($recipients)) {
                return response()->json([
                    'message' => 'Add at least one recipient before enabling scheduled sends.',
                ], 422);
            }

            $config[$key] = array_merge($defaults[$key], $validated, [
                'recipients' => $recipients,
            ]);
        }

        if (! $touched) {
            return response()->json(['message' => 'No schedule data submitted.'], 422);
        }

        if (! $store->save($config)) {
            return response()->json(['message' => 'Failed to save schedule. Check storage permissions.'], 500);
        }

        return response()->json(['message' => 'Schedule saved.'], 200);
    }

    /**
     * Returns either the parsed recipient array or a JsonResponse to short-
     * circuit the caller with a 422.
     */
    protected function validateRecipientsInput($raw)
    {
        $recipients = $this->parseRecipients($raw);

        if (empty($recipients)) {
            return response()->json(['message' => 'Please enter at least one email address.'], 422);
        }

        if (count($recipients) > self::MAX_RECIPIENTS) {
            return response()->json([
                'message' => 'Too many recipients (max ' . self::MAX_RECIPIENTS . ').',
            ], 422);
        }

        $validator = Validator::make(['recipients' => $recipients], [
            'recipients.*' => ['email'],
        ]);

        if ($validator->fails()) {
            // Same rule as the check above. filter_var() disagrees with it both
            // ways, which printed "Invalid address: " with nothing after it.
            $invalid = array_values(array_filter(
                $recipients,
                fn ($e) => Validator::make(['email' => $e], ['email' => ['email']])->fails()
            ));

            return response()->json([
                'message' => 'Invalid address: ' . implode(', ', $invalid),
            ], 422);
        }

        return $recipients;
    }

    public function previewReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        // cached(), not run(): a GET (which a link on another site can trigger)
        // must never start a scan. Scans stay behind Scan now's token and
        // cooldown, the console command and the scheduler.
        $audit = (new AuditService())->cached();

        if ($audit === null) {
            return $this->previewResponse(
                "<!DOCTYPE html><html><head></head><body style='margin:0;padding:24px;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",sans-serif;color:#64748b;font-size:14px;'>No scan yet. Run a scan first, then preview the report.</body></html>"
            );
        }

        return $this->previewResponse(view('statamic-sentinel::emails.report', [
            'audit'     => $audit,
            'host'      => ReportHosts::label(),
            'hosts'     => ReportHosts::all(),
            'preheader' => 'Statamic Package Status Report',
        ])->render());
    }

    public function previewUpdateReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $history = app(HistoryService::class)->all();

        if (count($history) < 2) {
            return $this->previewResponse(
                "<!DOCTYPE html><html><head></head><body style='margin:0;padding:24px;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",sans-serif;color:#64748b;font-size:14px;'>No earlier snapshot to compare against yet. Apply your updates, then come back to preview.</body></html>"
            );
        }

        $report = UpdateReportBuilder::build($history[0], $history[1]);

        // Mirror the "Send anyway" replay: when nothing has changed and the
        // user previews with ?force=1, show the last meaningful report so the
        // preview matches what the forced send would actually deliver.
        if (! $report['has_changes'] && $request->boolean('force')) {
            $report = app(HistoryService::class)->lastReport() ?? $report;
        }

        return $this->previewResponse(view('statamic-sentinel::emails.update-report', [
            'report'    => UpdateReportBuilder::withBehind($report, (new AuditService())->cached()),
            'notes'     => app(PackageNoteService::class)->all(),
            'host'      => ReportHosts::label(),
            'hosts'     => ReportHosts::all(),
            'preheader' => 'Statamic CMS Update Report',
        ])->render());
    }

    public function previewMaintenanceReport(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $history = app(HistoryService::class)->all();
        $plan    = app(MaintenancePlanService::class)->all();
        $report  = MaintenanceReportBuilder::build($history, $plan);

        return $this->previewResponse(view('statamic-sentinel::emails.maintenance-report', [
            'report'    => $report,
            'host'      => ReportHosts::label(),
            'hosts'     => ReportHosts::all(),
            'preheader' => 'Statamic Plan Summary',
        ])->render());
    }

    public function previewFreezeNotification(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $service = app(ContentFreezeService::class);

        // Prefer the values the user has entered in the schedule form (passed as
        // query params) so the preview matches what will actually be sent; fall
        // back to the placeholder/current record when opened without form context
        // (e.g. the preview button shown once a freeze is already scheduled).
        $freeze = $request->hasAny(['notify_at', 'freeze_at', 'freeze_ends_at', 'expected_duration'])
            ? $service->draftRecord($request->only(['notify_at', 'freeze_at', 'freeze_ends_at', 'expected_duration', 'expected_duration_unit']))
            : $this->previewFreezeRecord();

        $host   = ReportHosts::label();
        $extras = $service->notificationExtras($freeze);

        return $this->previewResponse(view('statamic-sentinel::emails.freeze-notification', [
            'freeze'              => $freeze,
            'host'                => $host,
            'hostSentence'        => ReportHosts::sentence(),
            'preheader'           => 'Statamic update scheduled. Banner will appear at ' . $service->formatTime($freeze['freeze_at']) . '.',
            'freezeAtDisplay'     => $service->formatTime($freeze['freeze_at']),
            'freezeEndsAtDisplay' => $extras['ends_display'],
            'windowText'          => $extras['window_text'],
            'expectedText'        => $extras['expected_text'],
        ])->render());
    }

    public function previewFreezeCompletion(Request $request)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $freeze  = $this->previewFreezeRecord();
        $service = app(ContentFreezeService::class);
        $host    = ReportHosts::label();

        $completedAt = $freeze['completed_at'] ?? Carbon::now()->toIso8601String();

        return $this->previewResponse(view('statamic-sentinel::emails.freeze-completion', [
            'freeze'             => $freeze + ['completed_at' => $completedAt],
            'host'               => $host,
            'hostSentence'       => ReportHosts::sentence(),
            'preheader'          => 'Statamic update complete. The control panel is safe to use again.',
            'completedAtDisplay' => $service->formatTime($completedAt),
        ])->render());
    }

    /**
     * Return the current freeze record if one exists, otherwise synthesise
     * placeholder times so the preview templates have something to render
     * before the user has filled in the schedule form.
     */
    protected function previewFreezeRecord(): array
    {
        $current = app(ContentFreezeService::class)->current();

        if ($current) {
            return $current;
        }

        $now = Carbon::now();

        return [
            'notify_at'                 => $now->toIso8601String(),
            'freeze_at'                 => $now->toIso8601String(),
            'freeze_ends_at'            => $now->copy()->addHours(3)->toIso8601String(),
            'expected_duration_minutes' => 30,
            'completed_at'              => $now->toIso8601String(),
            'recipients'                => [],
        ];
    }

    public function previewSentReport(Request $request, string $id)
    {
        abort_unless(\D3Creative\Sentinel\Support\CurrentUser::isSuper(), 403);

        $store = app(SentMailService::class);
        $entry = $store->find($id);

        if (! $entry) {
            abort(404);
        }

        $html = $store->html($id);

        if ($html === null || $html === '') {
            return $this->previewResponse(
                "<!DOCTYPE html><html><head></head><body style='margin:0;padding:24px;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",sans-serif;color:#64748b;font-size:14px;'>The HTML snapshot for this send is no longer available.</body></html>"
            );
        }

        return $this->previewResponse($html);
    }

    /**
     * Wrap rendered email HTML for in-iframe preview: disable link
     * interaction so clicks inside the iframe do nothing (the preview is
     * read-only - the iframe shouldn't navigate, and we shouldn't open
     * stray tabs to the CP or external sites).
     */
    protected function previewResponse(string $html)
    {
        $html = str_replace(
            '<head>',
            '<head><style>a{pointer-events:none !important;cursor:default !important;}</style>',
            $html
        );

        return response($html, 200, [
            'Content-Type'    => 'text/html; charset=utf-8',
            'X-Frame-Options' => 'SAMEORIGIN',
            // Scriptless even when a preview URL is opened directly (a GET a
            // link elsewhere can reach): emails need only inline styles and
            // https images. No frame-ancestors, so the CP can still frame it.
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src https: data:",
        ]);
    }

    /**
     * Comma-separated string (or, from a crafted request, an array of them)
     * into a unique list. Anything else is treated as empty rather than
     * raising a TypeError and a 500.
     */
    protected function parseRecipients($input): array
    {
        if (is_array($input)) {
            $input = implode(',', array_filter($input, 'is_string'));
        }

        if (! is_string($input)) {
            $input = '';
        }

        return collect(explode(',', $input))
            ->map(fn ($e) => trim($e))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function statusFor(array $result): int
    {
        return match ($result['kind']) {
            ReportSender::KIND_SENT        => 200,
            ReportSender::KIND_QUEUED      => 200,
            ReportSender::KIND_MAIL_FAILED => 500,
            default                        => 422,
        };
    }
}
