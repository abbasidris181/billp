<?php

namespace App\Http\Clients;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProviderResponseLog
{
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

            $body = $response->body();
            $isUtf8 = mb_check_encoding($body, 'UTF-8');

            $logger->info('Provider response received.', [
                ...$context,
                'http_status' => $response->status(),
                'response_body_encoding' => $isUtf8 ? 'utf-8' : 'base64',
                'response_body' => $isUtf8 ? $body : base64_encode($body),
            ]);
        } catch (Throwable) {
            error_log('Unable to write a provider response log.');
        }
    }
}
