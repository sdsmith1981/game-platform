<?php

namespace GamePlatform\Billing;

use GamePlatform\Platform;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * A one-off payment for play-time or the full game (see config/billing.php), taken by
 * Stripe on the web or Google Play in the Android app.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $product
 * @property int $amount
 * @property string $currency
 * @property string $provider
 * @property string|null $stripe_session_id
 * @property string|null $google_purchase_token
 * @property string|null $google_order_id
 * @property string $status
 * @property string $terms_version
 * @property Carbon|null $paid_at
 * @property Carbon|null $refunded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'product', 'amount', 'currency', 'provider', 'stripe_session_id', 'google_purchase_token', 'google_order_id', 'status', 'terms_version', 'paid_at', 'refunded_at'])]
class Purchase extends Model
{
    use MassPrunable;

    public const string PENDING = 'pending';

    public const string PAID = 'paid';

    /** Paid, then refunded or charged back: what it gave has been taken back. */
    public const string REFUNDED = 'refunded';

    public const string STRIPE = 'stripe';

    public const string GOOGLE_PLAY = 'google_play';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Authenticatable, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Platform::userModel(), 'user_id');
    }

    /**
     * Records of closed accounts' purchases, once they're older than the law asks us to
     * keep them (billing.keep_records_years). Schedule `model:prune` with this model.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNull('user_id')
            ->where('created_at', '<', now()->subYears(Config::integer('billing.keep_records_years', 6)));
    }

    /** Whether it bought the full game rather than play-time. */
    public function unlocks(): bool
    {
        return (bool) config("billing.products.{$this->product}.unlocks", false);
    }

    /** The product's name, as it was on sale. */
    public function productName(): string
    {
        return (string) config("billing.products.{$this->product}.name", $this->product);
    }
}
