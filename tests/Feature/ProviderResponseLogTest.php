<?php

namespace Tests\Feature;

use App\Http\Clients\TrackingProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProviderResponseLogTest extends TestCase
{
    public function test_shared_provider_calls_are_logged_by_service_with_sensitive_values_excluded(): void
    {
        $directory = sys_get_temp_dir().'/provider-logs-'.Str::uuid();
        $providerUrl = 'https://tracking.example.test';

        config([
            'services.clearance.url' => $providerUrl,
            'services.clearance.token' => 'test-provider-secret',
            'logging.channels.provider-ipe-clearing.path' => $directory.'/ipe-clearing.log',
            'logging.channels.provider-instant-ipe.path' => $directory.'/instant-ipe.log',
            'logging.channels.provider-personalization.path' => $directory.'/personalization.log',
        ]);

        $duplicate = 'Duplicate Entry detected. Attempt saved as Failed.';
        Http::fake([
            $providerUrl.'/api/clearance' => Http::sequence()
                ->push(['error' => $duplicate], 400)
                ->push(['status' => 'Successful', 'reply' => 'PRIVATE_REPLY', 'nin' => 'PRIVATE_NIN']),
            $providerUrl.'/api/personalization' => Http::sequence()
                ->push(['success' => false, 'message' => 'Personalization not found.', 'tracking_id' => 'ABC123DEF456GHI'], 404)
                ->pushFailedConnection(),
        ]);

        $provider = app(TrackingProvider::class);
        $body = ['tracking_id' => 'ABC123DEF456GHI'];

        try {
            $this->assertSame(400, $provider->post('ipe-clearing', '/api/clearance', $body)->status());
            $this->assertSame(200, $provider->post('instant-ipe', '/api/clearance', $body)->status());
            $this->assertSame(404, $provider->post('personalization', '/api/personalization', $body)->status());

            try {
                $provider->post('personalization', '/api/personalization', $body);
                $this->fail('A connection failure must still reach the caller.');
            } catch (ConnectionException) {
                $this->assertStringContainsString('Provider connection failed or timed out.', File::get($directory.'/personalization.log'));
            }

            $clearance = File::get($directory.'/ipe-clearing.log');
            $instantIpe = File::get($directory.'/instant-ipe.log');
            $personalization = File::get($directory.'/personalization.log');

            $this->assertStringContainsString($duplicate, $clearance);
            $this->assertStringContainsString('"http_status":400', $clearance);
            $this->assertStringContainsString('"status":"Successful"', $instantIpe);
            $this->assertStringContainsString('"reply":"[redacted]"', $instantIpe);
            $this->assertStringNotContainsString($duplicate, $instantIpe);
            $this->assertStringContainsString('Personalization not found.', $personalization);

            foreach (['PRIVATE_REPLY', 'PRIVATE_NIN', 'ABC123DEF456GHI', 'test-provider-secret'] as $value) {
                $this->assertStringNotContainsString($value, $clearance.$instantIpe.$personalization);
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
