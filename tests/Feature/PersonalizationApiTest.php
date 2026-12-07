<?php

namespace Tests\Feature;

use App\Http\Clients\VerificationBilling;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonalizationApiTest extends TestCase
{
    use RefreshDatabase;

    private const string PROVIDER = 'https://tracking.example.test';

    private const string TRACKING_ID = 'S7Y0OG319000HEM';

    private const int PROVIDER_ID = 12345;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.clearance.url' => self::PROVIDER, 'services.clearance.token' => 'mock-provider-token']);
        Http::preventStrayRequests();
        DB::table('service_prices')->insert([
            'version' => 'v1', 'service' => 'personalization', 'price_minor' => 600, 'available' => true,
        ]);
    }

    public function test_submission_charges_once_and_both_check_methods_preserve_provider_payloads(): void
    {
        $base = $this->acknowledgement();
        $pending = [...$base, 'data' => ['idNumber' => self::TRACKING_ID, 'photo' => null]];
        $successful = [...$base, 'status' => 'Successful', 'data' => ['idNumber' => '12345678901', 'photo' => 'data:image/jpeg;base64,EXAMPLE']];
        $failed = [...$base, 'status' => 'Failed', 'data' => ['idNumber' => 'XYZ987UVW654RST', 'photo' => null]];

        Http::fake([
            self::PROVIDER.'/api/personalization' => Http::response($base, 201),
            self::PROVIDER.'/api/personalization/check' => Http::sequence()->push($pending)->push($successful)->push($failed),
        ]);

        $key = $this->issueKey();
        $this->postJson('/api/personalization', ['token' => $key, 'tracking_id' => self::TRACKING_ID, 'type' => 'info'])
            ->assertCreated()->assertExactJson($base);
        $this->postJson('/api/personalization', ['token' => $key, 'tracking_id' => self::TRACKING_ID, 'type' => 'info'])
            ->assertCreated()->assertExactJson($base);
        $this->postJson('/api/personalization/check', ['token' => $key, 'id' => self::PROVIDER_ID])->assertOk()->assertExactJson($pending);
        $this->postJson('/api/personalization/check', ['token' => $key, 'tracking_id' => self::TRACKING_ID])->assertOk()->assertExactJson($successful);
        $this->postJson('/api/personalization/check', ['token' => $key, 'id' => self::PROVIDER_ID])->assertOk()->assertExactJson($failed);
        $debit = DB::table('billing_entries')->where('amount_minor', '<', 0)->sole();
        $this->assertSame(-600, (int) $debit->amount_minor);
        $this->assertDatabaseCount('personalization_submissions', 1);
        $this->assertDatabaseHas('personalization_tracking', ['tracking_digest' => self::TRACKING_ID]);
        $this->assertDatabaseHas('personalization_submissions', [
            'provider_id' => self::PROVIDER_ID,
            'tracking_digest' => self::TRACKING_ID,
        ]);

        $history = DB::table('verification_requests')->sole();
        $this->assertSame('failed', $history->status);
        $legacyReference = (string) Str::uuid();
        DB::table('billing_entries')->insert([
            'user_id' => $debit->user_id,
            'description' => VerificationBilling::chargeDescription('personalization', 'v1', $legacyReference),
            'amount_minor' => -800,
            'created_at' => now(),
        ]);

        $this->get(route('portal.requests', ['service' => 'personalization']))->assertOk()
            ->assertSee([$history->reference, $legacyReference, '2 requests', '₦6.00', '₦8.00', '₦50.00', '₦44.00', '₦36.00']);
        $this->get(route('portal.result', $history->id))->assertOk()
            ->assertSee('provider_id')->assertDontSee('EXAMPLE');
        $export = $this->get(route('portal.export', ['service' => 'personalization']))->assertOk()->streamedContent();
        $this->assertStringContainsString($history->reference.',personalization,v1,failed', $export);
        $this->assertStringContainsString($legacyReference.',personalization,v1,submitted', $export);

        foreach ([
            ['/api/personalization', ['tracking_id' => self::TRACKING_ID, 'type' => 'info']],
            ['/api/personalization/check', ['id' => self::PROVIDER_ID]],
            ['/api/personalization/check', ['tracking_id' => self::TRACKING_ID]],
        ] as [$path, $data]) {
            Http::assertSent(fn (Request $request): bool => $request->url() === self::PROVIDER.$path
                && $request->data() === ['token' => 'mock-provider-token', ...$data]);
        }

        $this->get(route('portal.docs.service', ['v1', 'personalization']))->assertOk()->assertSee([
            'POST '.rtrim(config('app.url'), '/').'/api/personalization', 'POST '.rtrim(config('app.url'), '/').'/api/personalization/check', 'In-Progress', 'Failed',
        ]);
    }

    public function test_legacy_personalization_can_be_checked_by_tracking_id_or_submission_id(): void
    {
        $key = $this->issueKey();
        $legacyHash = hash('sha256', self::TRACKING_ID);
        DB::table('personalization_tracking')->insert([
            'tracking_digest' => $legacyHash,
            'user_id' => User::query()->sole()->id,
        ]);
        DB::table('personalization_submissions')->insert([
            'provider_id' => self::PROVIDER_ID,
            'tracking_digest' => $legacyHash,
        ]);
        Http::fake([self::PROVIDER.'/api/personalization/check' => Http::response($this->acknowledgement())]);

        $this->postJson('/api/personalization/check', ['token' => $key, 'tracking_id' => strtolower(self::TRACKING_ID)])
            ->assertOk()->assertExactJson($this->acknowledgement());
        $this->postJson('/api/personalization/check', ['token' => $key, 'id' => self::PROVIDER_ID])
            ->assertOk()->assertExactJson($this->acknowledgement());
    }

    public function test_provider_errors_validation_and_scope_boundaries(): void
    {
        $insufficient = ['success' => false, 'message' => 'Insufficient balance.'];
        $notFound = ['success' => false, 'message' => 'Personalization not found.'];
        Http::fake([
            self::PROVIDER.'/api/personalization' => Http::sequence()->push($insufficient, 400)->push($this->acknowledgement()),
            self::PROVIDER.'/api/personalization/check' => Http::sequence()->push($notFound, 404)
                ->push([...$this->acknowledgement(), 'id' => 999]),
        ]);

        $owner = $this->issueKey();
        $anotherUser = $this->issueKey();
        $body = ['tracking_id' => self::TRACKING_ID, 'type' => 'info'];
        $this->postJson('/api/personalization', $body)->assertUnauthorized();
        $this->postJson('/api/personalization', ['token' => $owner, ...$body, 'tracking_id' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('tracking_id');
        $this->postJson('/api/personalization/check', ['token' => $owner, 'id' => 12345, 'tracking_id' => self::TRACKING_ID])
            ->assertUnprocessable()->assertJsonValidationErrors(['tracking_id', 'id']);
        $this->postJson('/api/personalization/check', ['token' => $owner])
            ->assertUnprocessable()->assertJsonValidationErrors(['tracking_id', 'id']);
        $this->postJson('/api/personalization', ['token' => $owner, ...$body])->assertStatus(400)->assertExactJson($insufficient);
        $this->assertDatabaseCount('personalization_submissions', 0);
        $this->assertDatabaseCount('billing_entries', 2);
        $this->postJson('/api/personalization', ['token' => $owner, ...$body])->assertOk();

        $this->postJson('/api/personalization/check', ['token' => $anotherUser, 'id' => self::PROVIDER_ID])->assertNotFound()->assertExactJson($notFound);
        $this->postJson('/api/personalization/check', ['token' => $anotherUser, 'tracking_id' => self::TRACKING_ID])->assertNotFound()->assertExactJson($notFound);
        $this->postJson('/api/personalization/check', ['token' => $owner, 'id' => self::PROVIDER_ID])->assertNotFound()->assertExactJson($notFound);
        $this->postJson('/api/personalization/check', ['token' => $owner, 'id' => self::PROVIDER_ID])->assertStatus(502);
        Http::assertSentCount(4);
    }

    public function test_personalization_rejects_unavailable_services_and_insufficient_wallets_before_calling_provider(): void
    {
        Http::fake();
        $payload = ['token' => $this->issueKey(0), 'tracking_id' => self::TRACKING_ID, 'type' => 'info'];

        $this->postJson('/api/personalization', $payload)->assertStatus(402)->assertExactJson(['success' => false, 'message' => 'Insufficient balance.']);
        DB::table('service_prices')->update(['price_minor' => null]);
        $this->postJson('/api/personalization', $payload)->assertStatus(503);

        Http::assertNothingSent();
        $this->assertDatabaseCount('billing_entries', 0);
    }

    /** @return array{success: bool, id: int, tracking_id: string, status: string, express: bool, message: string} */
    private function acknowledgement(): array
    {
        return [
            'success' => true, 'id' => self::PROVIDER_ID, 'tracking_id' => self::TRACKING_ID,
            'status' => 'In-Progress', 'express' => false,
            'message' => 'Personalization saved. Use the id or tracking_id to check the result.',
        ];
    }

    private function issueKey(int $balance = 5000): string
    {
        $user = User::factory()->create();

        if ($balance > 0) {
            DB::table('billing_entries')->insert(['user_id' => $user->id, 'description' => 'Wallet funding', 'amount_minor' => $balance]);
        }

        $this->actingAs($user)->post(route('portal.key'))->assertRedirect(route('portal.api'));

        return $user->fresh()->api_key;
    }
}
