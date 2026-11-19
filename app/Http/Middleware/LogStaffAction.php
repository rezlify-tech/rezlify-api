<?php

namespace App\Http\Middleware;

use App\Models\StaffActivity;
use App\Support\ClientIp;
use App\Support\StaffActions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes every successful admin change (not reads) to the activity log: who, what, on which
 * record, the note they gave, and from where. Runs after the change, so failed attempts aren't
 * logged as done. Never stores passwords or other secrets: only these fields from the request.
 */
class LogStaffAction
{
    /** Request fields worth keeping as the summary, in order. */
    private const NOTE_FIELDS = ['outcome', 'status', 'into', 'name', 'email', 'refund_naira', 'verified', 'cac_verified', 'note', 'reason'];

    private const LABELS = ['outcome' => 'Outcome', 'status' => 'Status', 'into' => 'Into', 'name' => 'Name', 'email' => 'Email'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->method(), ['POST', 'PATCH', 'PUT', 'DELETE'], true) && $response->getStatusCode() < 400 && $request->user()) {
            try {
                $this->record($request);
            } catch (\Throwable $e) {
                report($e); // never break the action because the log failed
            }
        }

        return $response;
    }

    private function record(Request $request): void
    {
        $route = $request->route();
        [$area, $label, $subjectType] = StaffActions::describe($request->method(), (string) $route?->uri());

        $bits = [];
        foreach (self::NOTE_FIELDS as $field) {
            $value = $request->input($field);
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }
            $bits[] = match ($field) {
                'note', 'reason' => (string) $value,
                'refund_naira' => 'Refund: ₦'.number_format((int) $value),
                'verified', 'cac_verified' => 'CAC badge: '.(filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'given' : 'removed'),
                default => self::LABELS[$field].': '.$value,
            };
        }
        if ($area === 'settings') {
            $bits[] = 'Changed: '.implode(', ', array_keys($request->except(['_token'])));
        }
        if ($request->has('role_id')) {
            $bits[] = 'Role: '.(\App\Models\StaffRole::find((int) $request->input('role_id'))?->name ?? $request->input('role_id'));
        }

        StaffActivity::create([
            'user_id' => $request->user()->id,
            'action' => $label,
            'area' => $area,
            'subject_type' => $subjectType,
            'subject_id' => $route?->parameter('id') !== null ? (string) $route->parameter('id') : ($request->input('id') !== null ? (string) $request->input('id') : null),
            'summary' => $bits ? Str::limit(implode(' · ', $bits), 490) : null,
            'ip' => ClientIp::from($request) ?: $request->ip(),
        ]);
    }
}
