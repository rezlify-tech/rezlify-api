<?php

use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function earnedSite(User $user, string $name): Site
{
    $site = new Site(['template_key' => 'lens', 'mode' => 'light', 'title' => ucfirst($name), 'name' => $name]);
    $site->user_id = $user->id;
    $site->save();

    return $site;
}

function earnedOrder(Site $site, string $code, string $payment, int $owner): void
{
    $site->orders()->forceCreate([
        'code' => $code, 'customer_name' => 'Ada', 'phone' => '08012345678', 'delivery_method' => 'pickup',
        'subtotal' => $owner, 'status' => 'new', 'payment_status' => $payment, 'owner_amount' => $owner, 'amount_paid' => $owner,
    ]);
}

it('tells each website how much its paid orders have earned, and counts nothing unpaid or refunded', function () {
    $user = User::factory()->create();
    $one = earnedSite($user, 'lensone');
    $two = earnedSite($user, 'lenstwo');
    earnedOrder($one, 'AAAAAA', SiteOrder::PAID, 1_000_000);
    earnedOrder($one, 'BBBBBB', SiteOrder::PAID, 250_000);
    earnedOrder($one, 'CCCCCC', 'unpaid', 500_000);
    earnedOrder($one, 'DDDDDD', SiteOrder::REFUND_DUE, 700_000);

    $other = earnedSite(User::factory()->create(), 'someoneelse');
    earnedOrder($other, 'EEEEEE', SiteOrder::PAID, 9_000_000);

    Sanctum::actingAs($user);
    $sites = collect($this->getJson('/api/me/sites')->assertOk()->json('data.sites'))->keyBy('name');

    expect($sites)->toHaveCount(2)
        ->and($sites['lensone']['earned'])->toBe(1_250_000)
        ->and($sites['lenstwo']['earned'])->toBe(0);
});
