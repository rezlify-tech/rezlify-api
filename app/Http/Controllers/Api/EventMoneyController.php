<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Support\EventMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** An event's money report. The owner's alone: team members are refused before they get here. */
class EventMoneyController extends Controller
{
    /** GET /api/me/events/{id}/money */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => EventMoney::report($this->mine($request, $id))]);
    }

    /** GET /api/me/events/{id}/money.csv?list=summary|payments */
    public function download(Request $request, string $id): StreamedResponse
    {
        $event = $this->mine($request, $id);
        $payments = $request->query('list') === 'payments';

        return response()->streamDownload(function () use ($event, $payments) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($payments ? EventMoney::paymentRows($event) : EventMoney::summaryRows($event) as $row) {
                fputcsv($out, array_map([$this, 'cell'], $row));
            }
            fclose($out);
        }, $event->slug.($payments ? '-payments.csv' : '-money-summary.csv'), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Keeps spreadsheet programs from running a name as a formula. */
    private function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    private function mine(Request $request, string $id): EventPage
    {
        return EventPage::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }
}
