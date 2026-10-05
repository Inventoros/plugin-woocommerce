<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\WooCommerce\Jobs\ProcessWebhook;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Webhooks\HmacSignature;
use Inventoros\Plugins\WooCommerce\Kit\Webhooks\WebhookInbox;
use Inventoros\Plugins\WooCommerce\Sync\WebhookProcessor;
use Inventoros\Plugins\WooCommerce\WooCommerce\Normalizer;
use Inventoros\Plugins\WooCommerce\WooCommerce\StoreUrl;
use Throwable;

/**
 * POST /webhooks/plugins/woocommerce/{connection}
 *
 * Outside the web group (no session, no CSRF). In order:
 *  1. the connection exists, is not disconnected and has a webhook
 *     secret, else 404;
 *  2. WooCommerce's ping when a webhook is saved (form body
 *     "webhook_id=N", no topic) is answered 200 and nothing is stored;
 *  3. X-WC-Webhook-Signature (base64 HMAC-SHA256 of the raw body with the
 *     webhook secret) matches, else 401 and nothing is stored;
 *  4. X-WC-Webhook-Source names this connection's store, else 401;
 *  5. the delivery goes into the inbox (a duplicate is acknowledged and
 *     dropped);
 *  6. a job is queued to process it, and WooCommerce gets 200 at once.
 * The request never waits on processing: WooCommerce disables a webhook
 * after repeated slow or failed deliveries.
 *
 * The event id: WooCommerce's X-WC-Webhook-Delivery-ID is a hash of the
 * webhook id and the current second, so two different deliveries of one
 * webhook in the same second share it. The inbox key is therefore the
 * delivery id together with a hash of the body: a redelivery of the same
 * body is a duplicate, a different body is not.
 */
final class WebhookController extends Controller
{
    public function __invoke(Request $request, int $connection): JsonResponse
    {
        $record = Connection::query()->find($connection);

        if ($record === null || $record->status === Connection::DISCONNECTED || ! $record->hasCredential('webhook_secret')) {
            return response()->json(['message' => 'Unknown connection.'], 404);
        }

        $body = $request->getContent();
        $topic = strtolower(trim((string) $request->header('X-WC-Webhook-Topic')));

        if ($topic === '' && $this->isPing($body)) {
            return response()->json(['message' => 'Ready.'], 200);
        }

        if (! HmacSignature::matches($body, $record->credential('webhook_secret'), $request->header('X-WC-Webhook-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $source = trim((string) $request->header('X-WC-Webhook-Source'));
        if ($source !== '' && ! StoreUrl::sameSite($source, (string) $record->shop_domain)) {
            return response()->json(['message' => 'Wrong store.'], 401);
        }

        $data = json_decode($body, true);
        if ($topic === '' || ! is_array($data)) {
            return response()->json(['message' => 'Missing topic or body.'], 400);
        }

        if (! in_array($topic, WebhookProcessor::TOPICS, true)) {
            return response()->json(['message' => 'Topic not handled.'], 200);
        }

        $delivery = trim((string) $request->header('X-WC-Webhook-Delivery-ID'));
        $eventId = ($delivery === '' ? $topic : $delivery).':'.substr(hash('sha256', $body), 0, 32);
        $resourceId = isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;
        $triggeredAt = $this->time(Normalizer::time($data['date_modified_gmt'] ?? null));

        [$entry, $duplicate] = app(WebhookInbox::class)->accept($record, $topic, $eventId, $body, $resourceId, $triggeredAt);

        if ($duplicate) {
            return response()->json(['message' => 'Already received.'], 200);
        }

        ProcessWebhook::dispatch($record->id, $entry->id);

        return response()->json(['message' => 'Received.'], 200);
    }

    /**
     * WooCommerce pings a delivery URL with the form body "webhook_id=N".
     */
    private function isPing(string $body): bool
    {
        parse_str($body, $fields);

        return array_keys($fields) === ['webhook_id'] && is_numeric($fields['webhook_id']);
    }

    private function time(?string $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
