<?php

namespace App\Http\Clients;

use App\Http\Requests\VerifyIdentityRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class VerificationProvider
{
    private const string INSUFFICIENT_BALANCE = 'Insufficient balance.';

    private const string TIMEOUT_RESTORED = 'Connection failed or timed out. Your balance has been restored.';

    private const array IDENTITY_FIELDS = [
        'firstName', 'middleName', 'lastName', 'mobile', 'dateOfBirth', 'gender', 'address',
        'birthCountry', 'birthState', 'birthLGA', 'title', 'centralID', 'educationallevel',
        'employmentstatus', 'height', 'maritalstatus', 'nok_address1', 'nok_firstname',
        'photo', 'signature', 'idNumber', 'trackingId',
    ];

    public function __construct(private VerificationBilling $billing) {}

    public function verify(VerifyIdentityRequest $request, string $path): JsonResponse
    {
        $baseUrl = config('services.verification.url');
        $token = config('services.verification.token');

        if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL)
            || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https' || ! is_string($token) || blank($token)) {
            return response()->json(['status' => false, 'message' => 'Verification is currently unavailable.'], 503);
        }

        $reservation = $this->billing->reserve(
            $request->user()->id,
            $request->service(),
            $request->apiVersion(),
            includeErrorFee: $request->apiVersion() === 'v1',
        );

        if ($reservation['status'] !== 'reserved') {
            return $reservation['status'] === 'insufficient'
                ? $this->failure(' ', self::INSUFFICIENT_BALANCE, 402)
                : response()->json(['status' => false, 'message' => 'Verification is currently unavailable.'], 503);
        }

        try {
            return $this->runVerification($request, rtrim($baseUrl, '/').$path, $token, $reservation);
        } finally {
            $this->billing->release($reservation);
        }
    }

    /** @param array{status: 'reserved', reference: string, user_id: int, price: int, error_fee: int} $reservation */
    private function runVerification(VerifyIdentityRequest $request, string $url, string $token, array $reservation): JsonResponse
    {
        $data = $request->validated();
        $reference = $reservation['reference'];

        try {
            $response = Http::acceptJson()->asJson()->withToken($token)
                ->withoutRedirecting()->connectTimeout(5)->timeout(30)
                ->post($url, $data);
        } catch (ConnectionException) {
            ProviderResponseLog::record($request->service(), 'verify', null, $request->apiVersion(), $reference);

            return $this->connectionFailure($request, $reservation);
        }

        ProviderResponseLog::record($request->service(), 'verify', $response, $request->apiVersion(), $reference);

        $payload = $response->json();
        $message = data_get($payload, 'message');

        if (in_array($response->status(), [408, 504], true) || $message === self::TIMEOUT_RESTORED) {
            return $this->connectionFailure($request, $reservation);
        }

        if (data_get($payload, 'status') === false) {
            if ($message === self::INSUFFICIENT_BALANCE) {
                return $this->providerFailure($request, $reservation, self::INSUFFICIENT_BALANCE, 402);
            }

            $noMatch = $response->successful() || in_array($response->status(), [404, 422], true);
            $fallback = $noMatch ? 'Verification was unsuccessful.' : 'The verification provider returned an invalid response.';

            return $this->providerFailure($request, $reservation, is_string($message) ? $message : $fallback, $noMatch ? 422 : 502, chargeError: true);
        }

        $identity = data_get($payload, 'message');

        if (! $response->successful() || data_get($payload, 'status') !== true || ! is_array($identity)
            || ! array_intersect_key($identity, array_flip(['firstName', 'lastName', 'idNumber']))) {
            return $this->providerFailure($request, $reservation, 'The verification provider returned an invalid response.', 502);
        }

        if (! $this->billing->settle(
            $reservation,
            $reservation['price'],
            VerificationBilling::chargeDescription($request->service(), $request->apiVersion(), $reference),
            fn (): bool => $this->record($request, $reference, 'successful'),
        )) {
            return $this->failure($reference, 'Verification could not be completed.', 503);
        }

        $fields = match (true) {
            $data['type'] === 'nin' => [...self::IDENTITY_FIELDS, 'nokState', 'religion', 'status', 'isConsent', 'type', 'country'],
            $data['type'] === 'bvn_with_phone', $data['type'] === 'bvn' && $request->apiVersion() === 'v2' => [...self::IDENTITY_FIELDS, 'bvn', 'phoneNumber1', 'email', 'enrollmentBank', 'stateOfResidence', 'watchListed', 'base64Image'],
            default => self::IDENTITY_FIELDS,
        };
        $identity = Arr::only($identity, $fields);

        if (is_array($identity['address'] ?? null)) {
            $identity['address'] = (object) Arr::only($identity['address'], ['state', 'town', 'addressLine', 'lga', 'city']);
        }

        return response()->json([
            'status' => true,
            'cached' => data_get($payload, 'cached') === true,
            'message' => (object) $identity,
            'transID' => $reference,
        ]);
    }

    /** @param array{status: 'reserved', reference: string, user_id: int, price: int, error_fee: int} $reservation */
    private function connectionFailure(VerifyIdentityRequest $request, array $reservation): JsonResponse
    {
        $message = $reservation['error_fee'] > 0
            ? 'Connection failed or timed out. An error charge was applied.'
            : self::TIMEOUT_RESTORED;

        return $this->providerFailure($request, $reservation, $message, 503, chargeError: true);
    }

    /** @param array{status: 'reserved', reference: string, user_id: int, price: int, error_fee: int} $reservation */
    private function providerFailure(VerifyIdentityRequest $request, array $reservation, string $message, int $status, bool $chargeError = false): JsonResponse
    {
        $reference = $reservation['reference'];

        if (! $this->billing->settle(
            $reservation,
            $chargeError ? $reservation['error_fee'] : 0,
            self::errorChargeDescription($request->service(), $reference),
            fn (): bool => $this->record($request, $reference, 'failed'),
        )) {
            return $this->failure($reference, 'Verification could not be completed.', 503);
        }

        return $this->failure($status === 402 ? ' ' : $reference, $message, $status);
    }

    public static function errorChargeDescription(string $service, string $reference): string
    {
        return 'V1 '.strtoupper($service).' error charge · '.$reference;
    }

    private function record(VerifyIdentityRequest $request, string $reference, string $status): bool
    {
        return DB::table('verification_requests')->insert([
            'user_id' => $request->user()->id,
            'reference' => $reference,
            'service' => $request->service(),
            'version' => $request->apiVersion(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function failure(string $reference, string $message, int $status): JsonResponse
    {
        return response()->json([
            'status' => false,
            'cached' => false,
            'message' => $message,
            'transID' => $reference,
        ], $status);
    }
}
