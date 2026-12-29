<?php

use GamePlatform\Billing\GooglePlayBilling;
use GamePlatform\Billing\PlayTime;
use GamePlatform\Billing\Purchase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function playPurchase(array $overrides = []): array
{
    return ['orderId' => 'GPA.1234', 'purchased' => true, 'acknowledged' => false, ...$overrides];
}

function rtdn(array $notification): array
{
    return ['message' => ['data' => base64_encode(json_encode(['packageName' => 'com.example.game', ...$notification])), 'messageId' => '1']];
}

test('a Google Play purchase is checked, given once and acknowledged', function () {
    $user = player();
    $play = $this->mock(GooglePlayBilling::class);
    $play->shouldReceive('purchase')->with('full_game', 'tok-1')->twice()->andReturn(playPurchase(), playPurchase(['acknowledged' => true]));
    $play->shouldReceive('acknowledge')->with('full_game', 'tok-1')->once();

    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])
        ->assertOk()
        ->assertJson(['canPlay' => true, 'fullGame' => true]);

    // Sent again when the app restores purchases: nothing more happens.
    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])
        ->assertOk();

    $purchase = Purchase::sole();
    expect($purchase->provider)->toBe(Purchase::GOOGLE_PLAY)
        ->and($purchase->status)->toBe(Purchase::PAID)
        ->and($purchase->google_order_id)->toBe('GPA.1234')
        ->and($purchase->amount)->toBe(299)
        ->and($purchase->stripe_session_id)->toBeNull()
        ->and(PlayTime::ownsFullGame($user->refresh()))->toBeTrue();
});

test("a Google Play token can't be claimed by another account", function () {
    $owner = player();
    $this->mock(GooglePlayBilling::class)->shouldReceive('purchase')->andReturn(playPurchase(['acknowledged' => true]));
    $this->actingAs($owner)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])->assertOk();

    $other = player();
    $this->actingAs($other)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])
        ->assertStatus(409);

    expect(PlayTime::ownsFullGame($other->refresh()))->toBeFalse();
});

test("purchases Google doesn't know, or that haven't gone through, give nothing", function () {
    $user = player();
    $play = $this->mock(GooglePlayBilling::class);
    $play->shouldReceive('purchase')->andReturn(null, playPurchase(['purchased' => false]));
    $play->shouldNotReceive('acknowledge');

    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'made-up'])->assertStatus(422);
    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'pending'])->assertStatus(422);
    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'day', 'purchase_token' => 'x'])->assertStatus(422);

    expect(Purchase::count())->toBe(0);
});

test('a purchase is given even if acknowledging it fails', function () {
    $user = player();
    $play = $this->mock(GooglePlayBilling::class);
    $play->shouldReceive('purchase')->andReturn(playPurchase());
    $play->shouldReceive('acknowledge')->andThrow(new RuntimeException('down'));

    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])->assertOk();

    expect(PlayTime::ownsFullGame($user->refresh()))->toBeTrue();
});

test("Google Play's refund notice takes the full game back", function () {
    $user = player();
    $this->mock(GooglePlayBilling::class)->shouldReceive('purchase')->andReturn(playPurchase(['acknowledged' => true]));
    $this->actingAs($user)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])->assertOk();

    $this->postJson(route('play-billing.notifications', 'wrong'), rtdn(['voidedPurchaseNotification' => ['purchaseToken' => 'tok-1']]))
        ->assertNotFound();
    expect(PlayTime::ownsFullGame($user->refresh()))->toBeTrue();

    $this->postJson(route('play-billing.notifications', 'rtdn-secret'), rtdn(['testNotification' => ['version' => '1.0']]))
        ->assertNoContent();
    $this->postJson(route('play-billing.notifications', 'rtdn-secret'), rtdn(['voidedPurchaseNotification' => ['purchaseToken' => 'tok-1']]))
        ->assertNoContent();

    expect(PlayTime::ownsFullGame($user->refresh()))->toBeFalse()
        ->and(Purchase::sole()->status)->toBe(Purchase::REFUNDED);
});

test('the Play Developer API is called as the service account', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config(['services.google_play.credentials' => json_encode(['client_email' => 'billing@example.iam.gserviceaccount.com', 'private_key' => $pem])]);

    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
        'androidpublisher.googleapis.com/*/tokens/tok-1:acknowledge' => Http::response(),
        'androidpublisher.googleapis.com/*/tokens/tok-1' => Http::response(['orderId' => 'GPA.9', 'purchaseState' => 0, 'acknowledgementState' => 0]),
        'androidpublisher.googleapis.com/*/tokens/nope' => Http::response(['error' => []], 400),
    ]);

    $play = new GooglePlayBilling;
    expect($play->configured())->toBeTrue()
        ->and($play->purchase('full_game', 'tok-1'))->toBe(['orderId' => 'GPA.9', 'purchased' => true, 'acknowledged' => false])
        ->and($play->purchase('full_game', 'nope'))->toBeNull();
    $play->acknowledge('full_game', 'tok-1');

    Http::assertSent(fn (Request $r) => $r->url() === 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/com.example.game/purchases/products/full_game/tokens/tok-1'
        && $r->hasHeader('Authorization', 'Bearer ya29.token'));
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':acknowledge') && $r->method() === 'POST');
    // The access token is asked for once and kept.
    Http::assertSentCount(4);
});

test('a Google Play purchase from a closed account can be claimed by a new one', function () {
    $this->mock(GooglePlayBilling::class)->shouldReceive('purchase')->andReturn(playPurchase(['acknowledged' => true]));
    $old = player();
    $this->actingAs($old)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])->assertOk();
    $old->delete();

    $new = player();
    $this->actingAs($new)->postJson(route('play-billing.purchases'), ['product' => 'full_game', 'purchase_token' => 'tok-1'])
        ->assertOk()
        ->assertJson(['fullGame' => true]);

    expect(Purchase::sole()->user_id)->toBe($new->id);
});
