<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostedSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** "Report a website": anyone can, signed in or not. */
class HostedReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'address' => ['required', 'string', 'max:300'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'email' => ['nullable', 'email', 'max:190'],
        ]);

        // Accepts the whole link, the host, or just the name.
        $address = strtolower(trim($data['address']));
        $host = parse_url(str_contains($address, '://') ? $address : 'https://'.$address, PHP_URL_HOST) ?: $address;
        $site = HostedSite::query()->where('name', explode('.', $host)[0])->first();
        if (! $site) {
            throw ValidationException::withMessages(['address' => 'We could not find that website. Copy the address from your browser.']);
        }

        $site->reports()->create(['reason' => $data['reason'], 'email' => $data['email'] ?? null]);

        return response()->json(['data' => ['received' => true]], 201);
    }
}
