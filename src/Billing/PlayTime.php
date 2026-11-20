<?php

namespace GamePlatform\Billing;

use GamePlatform\Billing\Events\PlayerActive;
use GamePlatform\Billing\Events\PurchaseFulfilled;
use GamePlatform\Platform;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How much a player may still play: the free allowance plus what they've bought,
 * less what they've used.
 *
 * A product either adds play-time (`seconds`) or unlocks the full game for good
 * (`unlocks`). A player who owns the full game, or still holds an old unlimited pass
 * (`unlimited_until`) that hasn't ended, plays without using play-time.
 */
final class PlayTime
{
    /** The signed-in player, which the app's user model must make one (see Player). */
    public static function player(mixed $user): Model&Player
    {
        abort_unless($user instanceof Model && $user instanceof Player, 403, 'The user model must implement '.Player::class.'.');

        return $user;
    }

    public static function isUnlimited(Player $player): bool
    {
        return self::ownsFullGame($player) || ($player->unlimitedUntil()?->isFuture() ?? false);
    }

    public static function ownsFullGame(Player $player): bool
    {
        return $player->fullGameAt() !== null;
    }

    /** Seconds of play-time left, ignoring any old unlimited pass. */
    public static function remaining(Player $player): int
    {
        return max(0, Config::integer('billing.free_seconds') + $player->playSecondsBought() - $player->playSecondsUsed());
    }

    /**
     * Offline play is for players who have bought something (play-time or the full game,
     * or held the old unlimited pass). Time played offline isn't counted.
     */
    public static function canPlayOffline(Player $player): bool
    {
        return self::ownsFullGame($player) || $player->playSecondsBought() > 0 || $player->unlimitedUntil() !== null;
    }

    public static function canPlay(Player $player): bool
    {
        return self::isUnlimited($player) || self::remaining($player) > 0;
    }

    /**
     * What the game and the billing page show. `free` is true while what's being played
     * uses no play-time (see FreePlay), so it can be played whatever is left.
     *
     * @return array{canPlay: bool, free: bool, unlimited: bool, unlimitedUntil: string|null, fullGame: bool, fullGameAt: string|null, remainingSeconds: int, usedSeconds: int, freeSeconds: int, warnSeconds: int, heartbeatSeconds: int}
     */
    public static function status(Player $player, bool $free = false): array
    {
        $unlimited = self::isUnlimited($player);

        return [
            'canPlay' => $free || self::canPlay($player),
            'free' => $free,
            'unlimited' => $unlimited,
            'unlimitedUntil' => $unlimited && ! self::ownsFullGame($player) ? $player->unlimitedUntil()?->toIso8601String() : null,
            'fullGame' => self::ownsFullGame($player),
            'fullGameAt' => $player->fullGameAt()?->toIso8601String(),
            'remainingSeconds' => self::remaining($player),
            'usedSeconds' => $player->playSecondsUsed(),
            'freeSeconds' => Config::integer('billing.free_seconds'),
            'warnSeconds' => Config::integer('billing.warn_seconds'),
            'heartbeatSeconds' => Config::integer('billing.heartbeat_seconds'),
        ];
    }

    /**
     * The game checked in while being played: count the time since it last did. The
     * first check-in after a break (`resumed`), or one after a long gap, counts nothing,
     * so time spent away or paused is free. The server's clock does the measuring.
     */
    public static function record(Model&Player $player, bool $resumed, ?FreePlaySession $free = null): void
    {
        $now = now();
        $last = $player->lastPlayedAt();
        $gap = $last === null ? null : (int) $last->diffInSeconds($now, true);

        if (! $resumed && $gap !== null && $gap <= Config::integer('billing.max_heartbeat_gap')) {
            // Free play counts toward its own limit instead.
            if ($free !== null) {
                $free->addFreeSeconds($gap);
            } elseif (! self::isUnlimited($player)) {
                $player->setAttribute('play_seconds_used', $player->playSecondsUsed() + $gap);
            }
        }

        $firstToday = $last === null || ! $last->isSameDay($now);

        $player->setAttribute('last_played_at', $now);
        $player->save();

        if ($firstToday) {
            event(new PlayerActive($player));
        }
    }

    /**
     * Give the player what they paid for, once: safe to call again for the same purchase.
     * The first time, PurchaseFulfilled is fired (for a receipt, say).
     */
    public static function fulfil(Purchase $purchase): bool
    {
        $first = false;
        $usedSeconds = 0;
        $fulfilled = DB::transaction(function () use ($purchase, &$first, &$usedSeconds): bool {
            /** @var Purchase $locked */
            $locked = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($locked->status === Purchase::PAID) {
                return false;
            }

            $player = Platform::userModel()::query()->lockForUpdate()->findOrFail($locked->user_id);
            if (! $player instanceof Player) {
                throw new \LogicException('The user model must implement '.Player::class.'.');
            }
            $product = Config::array("billing.products.{$locked->product}");

            $first = ! $player->purchases()->where('status', Purchase::PAID)->exists();
            $usedSeconds = $player->playSecondsUsed();
            if ((bool) ($product['unlocks'] ?? false)) {
                if ($player->fullGameAt() === null) {
                    $player->setAttribute('full_game_at', now());
                }
            } else {
                $player->setAttribute('play_seconds_bought', $player->playSecondsBought() + (int) ($product['seconds'] ?? 0));
            }
            $player->save();

            $locked->update(['status' => Purchase::PAID, 'paid_at' => now()]);
            $purchase->refresh();

            return true;
        });

        if ($fulfilled) {
            // A failing listener (a receipt that can't be queued) mustn't undo the
            // payment, or fail Stripe's webhook.
            try {
                event(new PurchaseFulfilled($purchase, $first, $usedSeconds));
            } catch (Throwable $e) {
                Log::error('A listener failed after a payment', ['purchase' => $purchase->id, 'error' => $e->getMessage()]);
            }
        }

        return $fulfilled;
    }

    /**
     * Take back what a paid purchase gave, once (a refund or a chargeback): the full game,
     * unless another paid purchase also unlocks it, or the play-time it added.
     */
    public static function revoke(Purchase $purchase): bool
    {
        return DB::transaction(function () use ($purchase): bool {
            /** @var Purchase $locked */
            $locked = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($locked->status !== Purchase::PAID) {
                return false;
            }

            $player = Platform::userModel()::query()->lockForUpdate()->findOrFail($locked->user_id);
            if (! $player instanceof Player) {
                throw new \LogicException('The user model must implement '.Player::class.'.');
            }

            $locked->update(['status' => Purchase::REFUNDED, 'refunded_at' => now()]);

            if ($locked->unlocks()) {
                $stillOwned = $player->purchases()->where('status', Purchase::PAID)->get()
                    ->contains(fn (Purchase $p): bool => $p->unlocks());
                if (! $stillOwned) {
                    $player->setAttribute('full_game_at', null);
                }
            } else {
                $seconds = (int) Config::get("billing.products.{$locked->product}.seconds", 0);
                $player->setAttribute('play_seconds_bought', max(0, $player->playSecondsBought() - $seconds));
            }
            $player->save();
            $purchase->refresh();

            return true;
        });
    }

    /**
     * What's on sale, for buying forms. `googlePlayId` is the product's id in Play Console,
     * for buying it in the Android app.
     *
     * @return list<array{id: string, name: string, description: string, price: int, unlocks: bool, googlePlayId: string|null}>
     */
    public static function products(): array
    {
        $products = [];

        foreach (Config::array('billing.products') as $id => $product) {
            $products[] = [
                'id' => (string) $id,
                'name' => (string) $product['name'],
                'description' => (string) $product['description'],
                'price' => (int) $product['price'],
                'unlocks' => (bool) ($product['unlocks'] ?? false),
                'googlePlayId' => isset($product['google_play_id']) ? (string) $product['google_play_id'] : null,
            ];
        }

        return $products;
    }

    /** The product sold in Play Console as this id, if any. */
    public static function productForGooglePlay(string $googlePlayId): ?string
    {
        foreach (Config::array('billing.products') as $id => $product) {
            if (($product['google_play_id'] ?? null) === $googlePlayId) {
                return (string) $id;
            }
        }

        return null;
    }
}
