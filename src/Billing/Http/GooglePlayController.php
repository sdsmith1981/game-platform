<?php

namespace GamePlatform\Billing\Http;

use GamePlatform\Billing\GooglePlayBilling;
use GamePlatform\Billing\PlayTime;
use GamePlatform\Billing\Purchase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Buying in the Android app, with Google Play Billing. The app's page pays through
 * Play (the Digital Goods API), then sends the purchase token here: it's checked with
 * Google, given, then acknowledged. Sending the same token again is harmless, so the
 * app can send every purchase it holds when it starts (restoring them).
 */
class GooglePlayController extends Controller
{
    public function __construct(private readonly GooglePlayBilling $play) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product' => ['required', 'string', 'max:150'],
            'purchase_token' => ['required', 'string', 'max:1000'],
        ]);

        $user = PlayTime::player($request->user());
        $googlePlayId = $validated['product'];
        $token = $validated['purchase_token'];
        $product = PlayTime::productForGooglePlay($googlePlayId);

        if ($product === null) {
            return response()->json(['message' => 'That isn\'t on sale.'], 422);
        }

        $existing = Purchase::query()->where('google_purchase_token', $token)->first();
        if ($existing && $existing->user_id !== null && $existing->user_id !== $user->getKey()) {
            // Another account's purchase: the Play account is shared, or the token was copied.
            return response()->json(['message' => 'That purchase belongs to another account.'], 409);
        }

        try {
            $found = $this->play->purchase($googlePlayId, $token);
        } catch (Throwable $e) {
            Log::error('Google Play purchase check failed', ['error' => $e->getMessage()]);

            return response()->json(['message' => "We couldn't reach Google Play. Please try again."], 503);
        }

        if ($found === null || ! $found['purchased']) {
            return response()->json(['message' => $found === null
                ? "Google Play doesn't know that purchase."
                : "That purchase hasn't gone through yet. It'll appear once it has."], 422);
        }

        $purchase = $existing ?? $user->purchases()->create([
            'product' => $product,
            'amount' => (int) Config::get("billing.products.{$product}.price"),
            'currency' => Config::string('billing.currency'),
            'provider' => Purchase::GOOGLE_PLAY,
            'google_purchase_token' => $token,
            'google_order_id' => $found['orderId'],
            'status' => Purchase::PENDING,
            'terms_version' => (string) Config::get('legal.terms_version', ''),
        ]);

        if ($purchase->user_id === null) {
            // Bought on an account since closed: it's this player's now.
            PlayTime::claim($purchase, $user);
        }
        if ($purchase->status === Purchase::PENDING) {
            PlayTime::fulfil($purchase);
        }

        if (! $found['acknowledged']) {
            try {
                $this->play->acknowledge($googlePlayId, $token);
            } catch (Throwable $e) {
                // It's given; the next restore will try to acknowledge it again.
                Log::warning('Google Play acknowledge failed', ['purchase' => $purchase->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(PlayTime::status($user->refresh()));
    }

    /**
     * Google Play's Real-Time Developer Notifications, pushed by Pub/Sub to a URL with
     * the secret in it (services.google_play.notifications_secret). A voided purchase
     * (refunded or charged back) is taken back.
     */
    public function notifications(Request $request, string $secret): Response
    {
        $expected = (string) Config::get('services.google_play.notifications_secret');
        abort_if($expected === '' || ! hash_equals($expected, $secret), 404);

        $data = json_decode((string) base64_decode((string) $request->input('message.data'), true), true);
        $voided = is_array($data) ? ($data['voidedPurchaseNotification'] ?? null) : null;
        $token = is_array($voided) ? ($voided['purchaseToken'] ?? null) : null;

        if (is_string($token)) {
            $purchase = Purchase::query()->where('google_purchase_token', $token)->first();
            if ($purchase) {
                PlayTime::revoke($purchase);
            }
        }

        // Anything else (test notifications, one-time purchase notices) needs nothing: the app sends its purchases itself.
        return response()->noContent();
    }
}
