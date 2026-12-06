<?php

namespace App\Http\Clients;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProviderResponseLog
{
    private const array KNOWN_TEXT = [
        'In-Progress',
        'New',
        'Pending',
        'Successful',
        'Failed',
        'Ready for Abis',
        'No Record Found',
        'Invalid',
        'Blocked',
        'Clearance request submitted successfully.',
        'Clearance record not found.',
        'Previous clearance failed. Attempt saved but not charged.',
        'Duplicate Entry detected. Attempt saved as Failed.',
        'Insufficient Balance.',
        'Insufficient balance.',
        'Personalization not found.',
        'Personalization saved. Use the id or tracking_id to check the result.',
        'Verification was unsuccessful.',
        'Connection failed or timed out. Your balance has been restored.',
    ];

    public static function record(
        string $service,
        string $operation,
        ?Response $response,
        string $version = 'v1',
        ?string $reference = null,
    ): void {
        try {
            $context = ['version' => $version, 'operation' => $operation];
            if ($reference !== null) {
                $context['reference'] = $reference;
            }

            $logger = Log::channel('provider-'.$service);

            if ($response === null) {
                $logger->warning('Provider connection failed or timed out.', $context);

                return;
            }

            $payload = $response->json();
            $summary = [];

            foreach (['status', 'success', 'cached', 'express', 'message', 'error', 'reply'] as $field) {
                $value = data_get($payload, $field);

                if (is_bool($value) || in_array($value, self::KNOWN_TEXT, true)) {
                    $summary[$field] = $value;
                } elseif (is_string($value)) {
                    $summary[$field] = '[redacted]';
                }
            }

            $logger->info('Provider response received.', [
                ...$context,
                'http_status' => $response->status(),
                'json_object' => is_array($payload) && ! array_is_list($payload),
                'response' => $summary,
            ]);
        } catch (Throwable) {
            error_log('Unable to write a provider response log.');
        }
    }
}
