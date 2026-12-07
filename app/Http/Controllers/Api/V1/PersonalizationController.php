<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Clients\TrackingProvider;
use App\Http\Clients\VerificationBilling;
use App\Http\Controllers\Controller;
use App\Http\Requests\CheckPersonalizationRequest;
use App\Http\Requests\SubmitPersonalizationRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class PersonalizationController extends Controller
{
    public function __construct(private TrackingProvider $provider) {}

    public function submit(SubmitPersonalizationRequest $request, VerificationBilling $billing): JsonResponse
    {
        $data = $request->validated();
        $trackingReference = $this->trackingReference($data['tracking_id']);
        $userId = $request->user()->id;
        $owner = $this->owner($trackingReference);

        if ($owner !== null && $owner !== $userId) {
            return $this->notFound();
        }

        $reservation = $billing->reserve($userId, 'personalization', 'v1');

        if ($reservation['status'] === 'unavailable') {
            return $this->failure('Personalization is currently unavailable.', 503);
        }

        if ($reservation['status'] === 'insufficient') {
            return $this->failure('Insufficient balance.', 402);
        }

        try {
            $response = $this->send('/api/personalization', $data, $reservation['reference']);
            if ($response instanceof JsonResponse) {
                return $response;
            }

            $payload = $this->payload($response);
            if ($payload instanceof JsonResponse) {
                return $payload;
            }

            if ($payload->success === false) {
                return response()->json($payload, $response->status());
            }

            if (! $this->matchesTracking($payload, $trackingReference)) {
                return $this->invalidResponse();
            }

            $conflict = false;
            $settled = $billing->settle(
                $reservation,
                $reservation['price'],
                VerificationBilling::chargeDescription('personalization', 'v1', $reservation['reference']),
                function () use ($trackingReference, $userId, $payload, $reservation, &$conflict): bool {
                    $created = DB::table('personalization_tracking')->insertOrIgnore(['tracking_digest' => $trackingReference, 'user_id' => $userId]);

                    if ($this->owner($trackingReference) !== $userId) {
                        $conflict = true;

                        return false;
                    }

                    $saved = DB::table('personalization_submissions')->insertOrIgnore([
                        'provider_id' => $payload->id,
                        'tracking_digest' => $trackingReference,
                    ]) > 0;
                    $conflict = ! $saved && ! $this->hasSubmission($payload->id, $trackingReference);

                    if ($conflict && $created) {
                        DB::table('personalization_tracking')->where('tracking_digest', $trackingReference)->delete();
                    }

                    if ($saved) {
                        DB::table('verification_requests')->insert([
                            'user_id' => $userId,
                            'reference' => $reservation['reference'],
                            'service' => 'personalization',
                            'version' => 'v1',
                            'status' => $this->historyStatus($payload->status) ?? 'pending',
                            'result' => json_encode(['provider_id' => (string) $payload->id], JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    return $saved;
                },
            );

            if ($conflict) {
                return $this->notFound();
            }

            if (! $settled && ! ($this->owner($trackingReference) === $userId && $this->hasSubmission($payload->id, $trackingReference))) {
                return $this->failure('Personalization submission could not be confirmed.', 503);
            }

            return response()->json($payload, $response->status());
        } finally {
            $billing->release($reservation);
        }
    }

    public function check(CheckPersonalizationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $submissionId = $data['id'] ?? null;
        $trackingReference = isset($data['tracking_id'])
            ? $this->trackingReference($data['tracking_id'])
            : DB::table('personalization_submissions')->where('provider_id', $submissionId)->value('tracking_digest');

        if ($trackingReference === null || $this->owner($trackingReference) !== $request->user()->id) {
            return $this->notFound();
        }

        $response = $this->send('/api/personalization/check', $data);
        if ($response instanceof JsonResponse) {
            return $response;
        }

        $payload = $this->payload($response);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        if ($payload->success && (! $this->matchesTracking($payload, $trackingReference)
            || ($submissionId !== null && $payload->id !== $submissionId)
            || ! $this->hasSubmission($payload->id, $trackingReference))) {
            return $this->invalidResponse();
        }

        $status = $payload->success ? $this->historyStatus($payload->status) : null;

        if ($status !== null) {
            DB::table('verification_requests')->where('user_id', $request->user()->id)
                ->where('service', 'personalization')->where('version', 'v1')
                ->where('result->provider_id', (string) $payload->id)
                ->update(['status' => $status, 'updated_at' => now()]);
        }

        return response()->json($payload, $response->status());
    }

    private function historyStatus(string $status): ?string
    {
        return match (Str::lower($status)) {
            'in-progress' => 'pending',
            'successful' => 'successful',
            'failed' => 'failed',
            default => null,
        };
    }

    /** @param array<string, int|string> $data */
    private function send(string $path, array $data, ?string $reference = null): Response|JsonResponse
    {
        try {
            return $this->provider->post('personalization', $path, $data, $reference)
                ?? $this->failure('Personalization is currently unavailable.', 503);
        } catch (ConnectionException) {
            return $this->failure('The personalization provider could not be reached.', 503);
        }
    }

    private function payload(Response $response): stdClass|JsonResponse
    {
        $payload = json_decode($response->body());

        if (! $response->redirect() && $payload instanceof stdClass) {
            if (($payload->success ?? null) === false && is_string($payload->message ?? null)) {
                return $payload;
            }

            if ($response->successful() && ($payload->success ?? null) === true && is_string($payload->status ?? null)) {
                return $payload;
            }
        }

        return $this->invalidResponse();
    }

    private function matchesTracking(stdClass $payload, string $trackingReference): bool
    {
        if (! is_int($payload->id ?? null) || $payload->id <= 0 || ! is_string($payload->tracking_id ?? null)) {
            return false;
        }

        $normalized = strtoupper($payload->tracking_id);

        return $normalized === $trackingReference
            || (strlen($trackingReference) === 64 && hash('sha256', $normalized) === $trackingReference);
    }

    private function trackingReference(string $trackingId): string
    {
        $normalized = strtoupper($trackingId);
        $legacyHash = hash('sha256', $normalized);

        return DB::table('personalization_tracking')->where('tracking_digest', $legacyHash)->value('tracking_digest')
            ?? $normalized;
    }

    private function owner(string $trackingReference): ?int
    {
        $owner = DB::table('personalization_tracking')->where('tracking_digest', $trackingReference)->value('user_id');

        return $owner === null ? null : (int) $owner;
    }

    private function hasSubmission(int $providerId, string $trackingReference): bool
    {
        return DB::table('personalization_submissions')->where('provider_id', $providerId)->where('tracking_digest', $trackingReference)->exists();
    }

    private function notFound(): JsonResponse
    {
        return $this->failure('Personalization not found.', 404);
    }

    private function invalidResponse(): JsonResponse
    {
        return $this->failure('The personalization provider returned an invalid response.', 502);
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
