<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\State;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/towns { state, name }: "My town isn't listed".
 *
 * If we already have the town (same spelling, any status) it's simply returned. Otherwise it's
 * added as pending: the person can use it straight away on their ad, profile or business, and
 * staff approve, rename or merge it later. Pending towns don't show in the public list.
 */
class TownController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'string', 'exists:states,slug'],
            'name' => ['required', 'string', 'min:2', 'max:50', "regex:/^\\p{L}[\\p{L}\\s.'\\-]*$/u"],
        ], [
            'name.regex' => 'Use letters only, e.g. Akungba-Akoko.',
            'name.min' => 'Type the full name of your town.',
        ]);

        $state = State::where('slug', $data['state'])->firstOrFail();
        $name = City::tidyName($data['name']);
        $slug = City::slugFor($name);
        abort_if($slug === '', 422, 'Type the name of your town.');

        $existing = City::where('state_id', $state->id)->where('slug', $slug)->first();
        if ($existing) {
            return response()->json(['data' => $this->present($existing), 'message' => "{$existing->name} is already on our list."]);
        }

        $me = $request->user();
        $waiting = City::where('added_by', $me->id)->where('status', City::PENDING)->count();
        abort_if(
            $waiting >= City::MAX_PENDING_PER_PERSON,
            422,
            'You have added '.City::MAX_PENDING_PER_PERSON.' towns that are still waiting for our team to check. Please pick the nearest town on the list for now.',
        );

        $town = City::create([
            'state_id' => $state->id,
            'name' => $name,
            'slug' => $slug,
            'status' => City::PENDING,
            'added_by' => $me->id,
            'created_at' => now(),
        ]);

        return response()->json([
            'data' => $this->present($town),
            'message' => "{$name} is added. You can use it now; our team will check it before it shows for everyone.",
        ], 201);
    }

    private function present(City $town): array
    {
        return ['name' => $town->name, 'slug' => $town->slug, 'status' => $town->status];
    }
}
