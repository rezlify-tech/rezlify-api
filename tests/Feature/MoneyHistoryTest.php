<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function mhCharge(User $user, string $reference, int $amount, string $status = 'paid', ?string $at = null): void
{
    DB::table('sermon_book_purchases')->insert([
        'user_id' => $user->id, 'amount' => $amount, 'fees' => 1500, 'reference' => $reference, 'status' => $status,
        'paid_at' => $status === 'paid' ? ($at ?? now()) : null, 'created_at' => $at ?? now(), 'updated_at' => now(),
    ]);
}

it('lists only your own money, a page at a time, with totals', function () {
    $me = User::factory()->create();
    $other = User::factory()->create();
    foreach (range(1, 17) as $i) {
        mhCharge($me, "MH-{$i}", 100000);
    }
    mhCharge($me, 'MH-OPEN', 100000, 'pending');
    mhCharge($other, 'MH-OTHER', 100000);

    $this->actingAs($me, 'sanctum')->getJson('/api/me/money')->assertOk()
        ->assertJsonPath('meta.total', 17)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.totals.paid_to_rezlify', 1700000)
        ->assertJsonCount(15, 'data');
    $this->getJson('/api/me/money?page=2')->assertOk()->assertJsonCount(2, 'data');
});

it('filters by kind and by date', function () {
    $me = User::factory()->create();
    mhCharge($me, 'MH-OLD', 100000, 'paid', '2026-01-10 12:00:00');
    mhCharge($me, 'MH-NEW', 200000, 'paid', '2026-03-10 12:00:00');

    $this->actingAs($me, 'sanctum')->getJson('/api/me/money?from=2026-03-01&to=2026-03-10')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.amount', 200000);
    $this->getJson('/api/me/money?kind=sale')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/me/money?from=nonsense')->assertOk()->assertJsonPath('meta.total', 2);
});

it('keeps the admin list away from ordinary accounts', function () {
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/admin/transactions')->assertNotFound();
});
