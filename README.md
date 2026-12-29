# game-platform

Shared platform for sdsmith1981's browser games (Ace Vectura, Landfall): a Laravel package plus an npm package of Vue components and TypeScript helpers.

## What's in it

| Area | PHP | JS |
|---|---|---|
| Social login (Google, Facebook, GitHub) | `GamePlatform\Social\*`, `GamePlatform\Http\Middleware\RequirePasswordIfSet` | `components/SocialLogins.vue` |
| Saves (numbered revisions in R2, conflict check, gzip uploads) | `GamePlatform\Saves\*`, `GamePlatform\Http\Middleware\DecompressGzipRequest` | `saving` (send, load) |
| Offline play (service worker, games kept in IndexedDB, sync with conflicts) | `GamePlatform\Offline\ServiceWorker` | `offline/store`, `offline/sync`, `offline/register` |
| Ops: browser errors, feedback to GitHub issues, daily stats, what's new, queued mail, meta tags | `GamePlatform\Ops\*`, `GamePlatform\Mail\QueuedMail`, `stats:report`, `feedback:resend`, `game-platform::meta` | `errorLog` |
| Billing: play-time or a full-game unlock (Stripe Checkout on the web, Google Play Billing in an Android app) | `GamePlatform\Billing\*` | `billing` (types, formatting), `playTime` (check-ins), `playBilling` (Google Play), `xsrf` |

More areas (billing, saves, offline, ops, engine utilities) move in one at a time.

## Using it in a game

```bash
composer require sdsmith1981/game-platform
npm install github:sdsmith1981/game-platform
```

- Add `GamePlatform\Social\HasSocialAccounts` to the user model; set `game-platform.user_model` if it isn't `App\Models\User`.
- Publish the `social_accounts` migration if the app doesn't have it: `php artisan vendor:publish --tag=game-platform-migrations`.
- Alias the confirm-password middleware: `$middleware->alias(['password.confirm' => RequirePasswordIfSet::class])`.
- Listen for `GamePlatform\Social\SocialUserCreated` to set up new players.
- Pass `SocialLogin::available()` to the log in and sign up pages and render `@sdsmith1981/game-platform/components/SocialLogins.vue`; add the package to Tailwind's `@source`.
- Billing: the user model implements `GamePlatform\Billing\Player` and uses `HasPlayTime`. Publish the play-time migrations if needed (v0.6 adds `full_game_at` and the Google Play columns). Set products, prices and the free allowance in the app's `config/billing.php`, and make an Inertia page `billing/PlayTime` (props: `playTime`, `products`, `purchases`). Stripe keys go in `services.stripe` (`secret`, `webhook_secret`); the webhook is `POST /stripe/webhook`.
- Saves: name the storage disk in `filesystems.games` (an R2/S3 bucket in production). The save model uses `StoresRevisions` (columns `revision`, `path`, `state`); the save action extends `RevisionedSave`, which refuses (null, so the app replies 409) a save based on an old revision. Put `DecompressGzipRequest` on the save route. Extend `SaveFiles` to name a game's other files.
- Offline: serve `ServiceWorker::response('my-game-', ['/offline', ...icons], $versionSalt)` at `/sw.js` and call `registerOfflineWorker()` on the game's pages. Make a store with `createOfflineStore<MyGame>({ dbName })` (never rename the database) and its uploads with `createOfflineSync(store, { saveUrl, refreshUrl, importUrl, newGameBody })`. The offline page itself is the game's.
- Ops: call `installErrorLog()` at startup. Feedback goes to `services.github_issues` (`token`, `repo`); bind `FeedbackContext` to add a game's details and save. Schedule `feedback:resend` hourly. Release notes go in `config/whats-new.php` (`releases`, newest first); share `WhatsNew::unseenBy($user)` with pages. Count sign-ups and games started with `Stats::record()`; billing counts itself. Use `QueuedMail` on queued notifications, and `@include('game-platform::meta', ['meta' => [...]])` on public pages.
- Full game: a product with `'unlocks' => true` (instead of `seconds`) sets `users.full_game_at`, and the player plays without limit from then on (`PlayTime::ownsFullGame()`, `fullGame` in the status). Set `free_seconds` to 0 to sell only the full game. `PlayTime::revoke()` takes a purchase back after a refund. Purchases outlive a closed account (`user_id` becomes null), as tax law asks; schedule `model:prune --model="GamePlatform\\Billing\\Purchase"` daily to drop them after `billing.keep_records_years` (6). A Google Play purchase from a closed account can be claimed by the player's next account.
- Taking a product off sale: mark it `'retired' => true` rather than deleting it. It leaves `PlayTime::products()` and can't be bought, but a payment already under way is still given, and refunds and past purchases still know it.
- Google Play (an Android app wrapping the game as a Trusted Web Activity): give products a `google_play_id` (the managed product's id in Play Console) and set `services.google_play` (`package_name`, `credentials`: a service-account JSON key or the path to one, with access to orders in Play Console, and `notifications_secret`). In the page, `isAndroidApp()` tells the app (it should open `?source=twa`) so other ways to pay can be hidden, as Play's policy requires; `buyOnPlay(googlePlayId)` buys, and `restorePlayPurchases()` sends what Play holds (call it when the app starts). Purchases go to `POST /play-billing/purchases`, which checks each with Google, gives it once and acknowledges it. Point Play's Real-Time Developer Notifications (a Pub/Sub push subscription) at `POST /play-billing/notifications/{notifications_secret}`, and refunds are taken back.
- Free play (a tutorial, say): bind `GamePlatform\Billing\FreePlay`. The game sends what's being played as `game` in its check-ins (`trackPlayTime(..., gameId)`).
- Listen for `Billing\Events\PurchaseFulfilled` (receipts, stats), `CheckoutStarted` and `PlayerActive`.
- Provider credentials live in `config/services.php` (`client_id`, `client_secret`, `redirect` = `/auth/{provider}/callback`).

## Developing

```bash
composer install
composer test
```
