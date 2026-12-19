<?php

declare(strict_types=1);

namespace Laraplate\SAO\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laraplate\SAO\Enums\IngestPipeline;
use Laraplate\SAO\Enums\IngestStatus;
use Laraplate\SAO\Ingest\WebhookDeliveryRouter;
use Laraplate\SAO\Ingest\WebhookIngestOutcome;
use Laraplate\SAO\Jobs\ProcessWebhookDeliveryJob;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Models\IngestEvent;
use Throwable;

/**
 * The public entry point for a connection's push deliveries. It is
 * unauthenticated at the framework level on purpose: the delivery authenticates
 * itself with the driver's own signature/token scheme, checked by the ingest of
 * the connection's capability. The controller lifts the raw body and headers off
 * the request — the raw body is what the signature is computed over, so it must
 * not be re-encoded — and derives a stable delivery id for idempotency.
 *
 * It does no ingest work in the request: an authentic delivery is claimed as a
 * `received` {@see IngestEvent} of the `delivery` pipeline holding the raw body,
 * its {@see ProcessWebhookDeliveryJob} is queued, and the answer is a 202. The
 * claim is the unique (connection, delivery id) insert, so a re-delivery that
 * loses the race is answered 202 `already-received` and queues nothing, unless
 * the delivery it repeats is `failed`: then its job is queued again and the
 * answer is `received`. A body that is not UTF-8 cannot be stored and is a 422.
 */
final class WebhookIngestController extends Controller
{
    /**
     * Headers a sender may use to make a delivery idempotent; the first present
     * one wins. With none, each delivery is treated as unique.
     *
     * @var list<string>
     */
    private const array DELIVERY_ID_HEADERS = [
        'X-Delivery-Id',
        'X-Request-Id',
        'X-GitHub-Delivery',
        'Idempotency-Key',
    ];

    public function __invoke(Request $request, Connection $connection, WebhookDeliveryRouter $router): JsonResponse
    {
        $rawBody = $request->getContent();

        $outcome = $router->rejection($connection, $rawBody, $this->headers($request))
            ?? (mb_check_encoding($rawBody, 'UTF-8') ? null : WebhookIngestOutcome::unsupported('body-not-utf8'))
            ?? $this->receive($connection, $this->deliveryId($request), $rawBody);

        return response()->json(['result' => $outcome->result], $outcome->httpStatus);
    }

    /**
     * Claim the delivery and queue its processing. When the job cannot be queued
     * the claim is released, so the sender's retry is processed instead of being
     * answered as a duplicate of a delivery nothing will ever process.
     */
    private function receive(Connection $connection, string $deliveryId, string $rawBody): WebhookIngestOutcome
    {
        $delivery = $this->claim($connection, $deliveryId, $rawBody);

        if (! $delivery instanceof IngestEvent) {
            return $this->redeliver($connection, $deliveryId);
        }

        try {
            ProcessWebhookDeliveryJob::dispatch($delivery->id);
        } catch (Throwable $exception) {
            $this->release($delivery);

            throw $exception;
        }

        return WebhookIngestOutcome::accepted('received');
    }

    /**
     * A re-delivery of a delivery id the connection already holds. A `failed`
     * delivery is given another run (its stored body, not the re-sent one);
     * anything else was or will be processed and is not queued again.
     */
    private function redeliver(Connection $connection, string $deliveryId): WebhookIngestOutcome
    {
        $existing = IngestEvent::query()
            ->where('connection_id', $connection->getKey())
            ->where('delivery_id', $deliveryId)
            ->first();

        if ($existing instanceof IngestEvent && $existing->pipeline === IngestPipeline::Delivery && $existing->status === IngestStatus::Failed) {
            ProcessWebhookDeliveryJob::dispatch($existing->id);

            return WebhookIngestOutcome::accepted('received');
        }

        return WebhookIngestOutcome::accepted('already-received');
    }

    /**
     * Remove a claim whose job could not be queued. A failure here is reported,
     * not thrown, so the caller rethrows the dispatch failure that matters; the
     * row left behind is re-queued by the stale delivery sweep.
     */
    private function release(IngestEvent $delivery): void
    {
        try {
            $delivery->forceDelete();
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }

    /**
     * The new delivery row, or null when the connection already holds the
     * delivery id. The insert runs in its own transaction (a savepoint inside an
     * outer one), so a lost race does not abort an enclosing transaction.
     */
    private function claim(Connection $connection, string $deliveryId, string $rawBody): ?IngestEvent
    {
        try {
            return IngestEvent::query()->getConnection()->transaction(static fn (): IngestEvent => IngestEvent::query()->create([
                'connection_id' => $connection->getKey(),
                'pipeline' => IngestPipeline::Delivery,
                'delivery_id' => $deliveryId,
                'payload' => [IngestEvent::RAW_BODY_KEY => $rawBody],
                'status' => IngestStatus::Received,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function deliveryId(Request $request): string
    {
        foreach (self::DELIVERY_ID_HEADERS as $header) {
            $value = $request->header($header);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return (string) Str::uuid();
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $key => $values) {
            $headers[$key] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }

        return $headers;
    }
}
