import type { PlayTimeStatus } from './billing';
import { xsrfToken } from './xsrf';

/**
 * Buying in the Android app (a Trusted Web Activity) with Google Play Billing, through
 * the Digital Goods API and Payment Request. Google Play's policy is that the app sells
 * only through Play, so pages should hide other ways to pay when isAndroidApp() is true.
 */

const PLAY_BILLING = 'https://play.google.com/billing';
const APP_KEY = 'game-platform.android-app';

interface ItemDetails {
    itemId: string;
    title: string;
    price: { currency: string; value: string };
}

interface PurchaseDetails {
    itemId: string;
    purchaseToken: string;
}

interface DigitalGoodsService {
    getDetails(itemIds: string[]): Promise<ItemDetails[]>;
    listPurchases(): Promise<PurchaseDetails[]>;
}

declare global {
    interface Window {
        getDigitalGoodsService?: (
            serviceProvider: string,
        ) => Promise<DigitalGoodsService>;
    }
}

/** The endpoint purchases are sent to (the play-billing.purchases route). */
const PURCHASES_URL = '/play-billing/purchases';

/**
 * Whether the page is running in the Android app. The app opens with `?source=twa`
 * (its launch URL) or an android-app:// referrer; that's remembered for the visit, as
 * later pages don't carry either.
 */
export function isAndroidApp(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    try {
        if (window.sessionStorage.getItem(APP_KEY) === '1') {
            return true;
        }
    } catch {
        // Storage blocked: fall through to what this page can tell.
    }

    const fromApp =
        new URLSearchParams(window.location.search).get('source') === 'twa' ||
        document.referrer.startsWith('android-app://');

    if (fromApp) {
        try {
            window.sessionStorage.setItem(APP_KEY, '1');
        } catch {
            // Not remembered; this page still knows.
        }
    }

    return fromApp;
}

let service: Promise<DigitalGoodsService | null> | null = null;

/** Google Play Billing, if the page is in the Android app and Play offers it. */
export function playBilling(): Promise<DigitalGoodsService | null> {
    service ??= (async () => {
        if (!window.getDigitalGoodsService || !('PaymentRequest' in window)) {
            return null;
        }

        try {
            return await window.getDigitalGoodsService(PLAY_BILLING);
        } catch {
            return null;
        }
    })();

    return service;
}

/** The price Play shows for a product (in the player's currency), e.g. "£2.99". */
export async function playPrice(googlePlayId: string): Promise<string | null> {
    const play = await playBilling();
    if (!play) {
        return null;
    }

    try {
        const [item] = await play.getDetails([googlePlayId]);
        if (!item) {
            return null;
        }

        return new Intl.NumberFormat(undefined, {
            style: 'currency',
            currency: item.price.currency,
        }).format(Number(item.price.value));
    } catch {
        return null;
    }
}

export class PlayBillingError extends Error {}

async function send(
    googlePlayId: string,
    purchaseToken: string,
): Promise<PlayTimeStatus> {
    const response = await fetch(PURCHASES_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify({
            product: googlePlayId,
            purchase_token: purchaseToken,
        }),
    });
    const body = (await response.json().catch(() => ({}))) as {
        message?: string;
    };

    if (!response.ok) {
        throw new PlayBillingError(
            body.message ?? 'Something went wrong. Please try again.',
        );
    }

    return body as PlayTimeStatus;
}

/**
 * Buy a product on Google Play and give it to the signed-in account. Resolves with the
 * new play-time status, or null if the player closed Play's sheet. Throws
 * PlayBillingError with a message to show if it couldn't be given.
 */
export async function buyOnPlay(
    googlePlayId: string,
): Promise<PlayTimeStatus | null> {
    if (!(await playBilling())) {
        throw new PlayBillingError(
            "Google Play isn't available. Please update the app and try again.",
        );
    }

    const request = new PaymentRequest(
        [{ supportedMethods: PLAY_BILLING, data: { sku: googlePlayId } }],
        // Play shows its own price; this is required but unused.
        { total: { label: 'Total', amount: { currency: 'GBP', value: '0' } } },
    );

    let response: PaymentResponse;
    try {
        response = await request.show();
    } catch {
        // Closed, or already owned (restorePlayPurchases picks that up).
        return null;
    }

    const { purchaseToken } = response.details as { purchaseToken: string };
    try {
        const status = await send(googlePlayId, purchaseToken);
        await response.complete('success');

        return status;
    } catch (error) {
        await response.complete('fail');
        throw error;
    }
}

/**
 * Send every purchase Play holds for this player to the server, so a purchase made on
 * another install, or one whose confirmation didn't arrive, is given (and acknowledged).
 * Resolves with the latest status, or null if there was nothing to send.
 */
export async function restorePlayPurchases(): Promise<PlayTimeStatus | null> {
    const play = await playBilling();
    if (!play) {
        return null;
    }

    let status: PlayTimeStatus | null = null;
    for (const purchase of await play.listPurchases().catch(() => [])) {
        try {
            status = await send(purchase.itemId, purchase.purchaseToken);
        } catch {
            // Another account's, or not through yet: leave it.
        }
    }

    return status;
}
