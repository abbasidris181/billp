<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Clients\TrackingProvider;
use App\Http\Clients\VerificationBilling;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClearanceRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class IpeClearingController extends Controller
{
    public function __construct(private TrackingProvider $provider) {}

    public function submit(ClearanceRequest $request, VerificationBilling $billing): JsonResponse
    {
        $trackingId = $request->validated('tracking_id');
        $trackingReference = $this->trackingReference($trackingId);
        $userId = $request->user()->id;
        $owner = $this->owner($trackingReference);

        if ($owner !== null && $owner !== $userId) {
            return $this->duplicate();
        }

        $reservation = $billing->reserve($userId, 'ipeclearing', 'v1');

        if ($reservation['status'] === 'unavailable') {
            return response()->json(['error' => 'Clearance is currently unavailable.'], 503);
        }

        if ($reservation['status'] === 'insufficient') {
            return response()->json(['error' => 'Insufficient balance.'], 402);
        }

        try {
            $response = $this->send('/api/clearance', $trackingId, $reservation['reference']);

            if ($response instanceof JsonResponse) {
                return $response;
            }

            $message = $response->json('success');

            if (! $response->successful() || ! is_string($message)) {
                return $this->providerError($response);
            }

            $settled = $billing->settle(
                $reservation,
                $reservation['price'],
                VerificationBilling::chargeDescription('ipeclearing', 'v1', $reservation['reference']),
                function () use ($trackingReference, $userId, $reservation): bool {
                    $saved = DB::table('clearance_submissions')
                        ->insertOrIgnore(['tracking_digest' => $trackingReference, 'user_id' => $userId]) > 0;

                    return $saved && DB::table('verification_requests')->insert([
                        'user_id' => $userId,
                        'reference' => $reservation['reference'],
                        'service' => 'ipeclearing',
                        'version' => 'v1',
                        'status' => 'submitted',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                },
            );

            if (! $settled) {
                $owner = $this->owner($trackingReference);

                if ($owner === null) {
                    return response()->json(['error' => 'Clearance submission could not be confirmed.'], 503);
                }

                if ($owner !== $userId) {
                    return $this->duplicate();
                }
            }

            return response()->json(['success' => $message], $response->status());
        } finally {
            $billing->release($reservation);
        }
    }

    public function status(ClearanceRequest $request): JsonResponse
    {
        $trackingId = $request->validated('tracking_id');

        if ($this->owner($this->trackingReference($trackingId)) !== $request->user()->id) {
            return response()->json(['error' => 'Clearance record not found.'], 404);
        }

        $response = $this->send('/api/clearance/status', $trackingId);

        if ($response instanceof JsonResponse) {
            return $response;
        }

        $result = $response->json();

        if ($response->redirect() || ! is_array($result) || ! is_string($result['status'] ?? null)) {
            return $this->providerError($response);
        }

        return response()->json([
            'status' => $result['status'],
            'reply' => $result['reply'] ?? null,
            'nin' => $result['nin'] ?? null,
            'name' => $result['name'] ?? null,
            'dob' => $result['dob'] ?? null,
        ], $response->status());
    }

    private function send(string $path, string $trackingId, ?string $reference = null): Response|JsonResponse
    {
        try {
            return $this->provider->post('ipe-clearing', $path, ['tracking_id' => $trackingId], $reference)
                ?? response()->json(['error' => 'Clearance is currently unavailable.'], 503);
        } catch (ConnectionException) {
            return response()->json(['error' => 'The clearance provider could not be reached.'], 503);
        }
    }

    private function providerError(Response $response): JsonResponse
    {
        $message = $response->json('error');

        if (is_string($message) && ($response->successful() || $response->clientError() || $response->serverError())) {
            return response()->json(['error' => $message], $response->successful() ? 400 : $response->status());
        }

        return response()->json(['error' => 'The clearance provider returned an invalid response.'], 502);
    }

    private function trackingReference(string $trackingId): string
    {
        $normalized = strtoupper($trackingId);
        $legacyHash = hash('sha256', $normalized);

        return DB::table('clearance_submissions')->where('tracking_digest', $legacyHash)->value('tracking_digest')
            ?? $normalized;
    }

    private function owner(string $trackingReference): ?int
    {
        $owner = DB::table('clearance_submissions')->where('tracking_digest', $trackingReference)->value('user_id');

        return $owner === null ? null : (int) $owner;
    }

    private function duplicate(): JsonResponse
    {
        return response()->json(['error' => 'Duplicate Entry detected. Attempt saved as Failed.'], 400);
    }
}
