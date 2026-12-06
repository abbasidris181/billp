<?php

namespace Tests\Feature;

use App\Http\Clients\VerificationBilling;
use App\Http\Clients\VerificationProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_service_totals_use_the_lagos_day_and_dashboard_account_scope(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 6)->setTime(10, 0));
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);

        foreach ([
            [$owner, 'nin', 'v1', '2026-12-05 23:00:00'],
            [$owner, 'nin', 'v1', '2026-12-05 22:59:59'],
            [$owner, 'nin', 'v1', '2026-12-06 23:00:00'],
            [$owner, 'nin', 'v2', '2026-12-06 10:00:00'],
            [$admin, 'nin', 'v1', '2026-12-06 10:00:00'],
            [$admin, 'bvn-by-phone', 'v1', '2026-12-06 10:00:00'],
        ] as [$user, $service, $version, $createdAt]) {
            DB::table('verification_requests')->insert([
                'user_id' => $user->id, 'reference' => (string) Str::uuid(),
                'service' => $service, 'version' => $version, 'status' => 'failed', 'created_at' => $createdAt,
            ]);
        }

        $submission = (string) Str::uuid();
        DB::table('instant_ipe_submissions')->insert([
            'id' => $submission, 'user_id' => $owner->id, 'request_count' => 2, 'total_minor' => 0,
        ]);
        foreach (['ABCDEFGHIJKLMNO', '0SLT9LJS17C5G5D'] as $trackingId) {
            DB::table('instant_ipe_requests')->insert([
                'submission_id' => $submission, 'user_id' => $owner->id, 'tracking_id' => $trackingId,
                'reference' => (string) Str::uuid(), 'price_minor' => 0, 'created_at' => now(),
            ]);
        }

        $this->actingAs($owner)->get(route('account'))->assertOk()->assertSee("Today's requests", false)
            ->assertViewHas('todayRequests', fn (array $counts): bool => $counts['Instant-ipe'] === 2
                && $counts['NIN V1'] === 1 && $counts['NIN V2'] === 1 && $counts['BVN by Phone V1'] === 0);
        $this->actingAs($admin)->get(route('admin.index'))->assertOk()->assertSee("Today's requests", false)
            ->assertViewHas('todayRequests', fn (array $counts): bool => $counts['Instant-ipe'] === 2
                && $counts['NIN V1'] === 2 && $counts['NIN V2'] === 1 && $counts['BVN by Phone V1'] === 1);
    }

    public function test_request_search_export_results_and_billing_are_account_scoped(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $this->actingAs($owner);

        $requestIds = [];
        foreach ([$owner, $other] as $user) {
            $requestIds[] = DB::table('verification_requests')->insertGetId([
                'user_id' => $user->id,
                'reference' => $user->is($owner) ? '=owned-reference' : 'other-reference',
                'service' => 'Identity',
                'version' => 'v2',
                'status' => 'successful',
                'result' => json_encode(['verified' => true]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('billing_entries')->insert([
            ['user_id' => $owner->id, 'description' => 'Credit received', 'amount_minor' => 140000, 'created_at' => now()],
            ['user_id' => $owner->id, 'description' => 'Verification charge', 'amount_minor' => -25000, 'created_at' => now()],
            ['user_id' => $other->id, 'description' => 'Other account credit', 'amount_minor' => 90000, 'created_at' => now()],
        ]);

        $this->get(route('account'))->assertOk()->assertSee('₦1,150.00')->assertSee('Credit received')->assertDontSee('other-reference')->assertDontSee('Admin Dashboard');
        $this->get(route('portal.billing'))->assertOk()->assertSee(['Verification charge', 'Balance before', 'Balance after'])
            ->assertViewHas('entries', fn ($entries): bool => (int) $entries->first()->balance_after === 115000
                && (int) $entries->last()->balance_after === 140000)
            ->assertDontSee('Other account credit');
        $this->get(route('portal.requests', ['status' => 'successful', 'version' => 'v2', 'to' => today()->toDateString()]))
            ->assertOk()->assertSee('=owned-reference')->assertDontSee('other-reference');
        $this->get(route('portal.requests', ['q' => 'missing']))->assertOk()->assertSee('No verification requests found.');
        $this->get(route('portal.result', $requestIds[0]))->assertOk()->assertSee('verified');
        $this->get(route('portal.result', $requestIds[1]))->assertNotFound();
        $export = $this->get(route('portal.export', ['service' => 'Identity']))->assertDownload('verification-requests.csv')->streamedContent();
        $this->assertStringContainsString("'=owned-reference", $export);
        $this->assertStringNotContainsString('other-reference', $export);
    }

    public function test_reserved_verification_funds_are_unavailable_to_other_wallet_debits(): void
    {
        [$user, $admin] = User::factory()->count(2)->create();
        $admin->forceFill(['is_admin' => true, 'role' => 'super_admin'])->save();
        DB::table('service_prices')->insert(['service' => 'nin', 'version' => 'v2', 'price_minor' => 700, 'available' => true]);
        DB::table('billing_entries')->insert(['user_id' => $user->id, 'description' => 'Credit', 'amount_minor' => 1000]);

        $billing = app(VerificationBilling::class);
        $reservation = $billing->reserve($user->id, 'nin', 'v2');
        $this->assertSame('reserved', $reservation['status']);
        $this->assertSame('insufficient', $billing->reserve($user->id, 'nin', 'v2')['status']);
        $this->actingAs($user)->get(route('account'))->assertOk()->assertSee('₦3.00');

        $this->actingAs($admin)->post(route('admin.users.balance', $user), [
            'transaction_type' => 'debit', 'amount' => '4.00', 'reason' => 'Manual adjustment',
        ])->assertSessionHasErrors('amount');

        $billing->release($reservation);
        $this->post(route('admin.users.balance', $user), [
            'transaction_type' => 'debit', 'amount' => '4.00', 'reason' => 'Manual adjustment',
        ])->assertRedirect();
        $this->assertSame(600, VerificationBilling::availableBalance($user->id));

        DB::table('service_prices')->where('service', 'nin')->update(['price_minor' => 400]);
        $expired = $billing->reserve($user->id, 'nin', 'v2');
        $this->travel(6)->minutes();
        $this->assertFalse($billing->settle($expired, 400, 'Expired charge'));
        $this->assertSame(600, VerificationBilling::availableBalance($user->id));
    }

    public function test_admin_request_history_shows_recorded_charges_and_wallet_balances(): void
    {
        [$customer, $other, $admin] = User::factory()->count(3)->create();
        $admin->forceFill(['is_admin' => true, 'role' => 'admin'])->save();
        $request = [
            'user_id' => $customer->id,
            'service' => 'nin',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('verification_requests')->insert([
            [...$request, 'reference' => 'standard-charge', 'version' => 'v2', 'status' => 'successful'],
            [...$request, 'reference' => 'legacy-error-charge', 'version' => 'v1', 'status' => 'failed'],
            [...$request, 'reference' => 'uncharged-request', 'version' => 'v2', 'status' => 'failed'],
        ]);
        DB::table('service_prices')->insert(['service' => 'nin', 'version' => 'v2', 'price_minor' => 9999, 'available' => true]);

        $entry = ['user_id' => $customer->id, 'actor_id' => null, 'created_at' => now()];
        DB::table('billing_entries')->insert([
            [...$entry, 'description' => 'Credit', 'amount_minor' => 3000],
            [...$entry, 'description' => 'Unrelated debit', 'amount_minor' => -400],
            [...$entry, 'description' => VerificationBilling::chargeDescription('nin', 'v2', 'standard-charge'), 'amount_minor' => -700],
            [...$entry, 'description' => VerificationProvider::errorChargeDescription('nin', 'legacy-error-charge'), 'amount_minor' => -200],
            [...$entry, 'description' => 'Later credit', 'amount_minor' => 1200],
            [...$entry, 'actor_id' => $admin->id, 'description' => VerificationBilling::chargeDescription('nin', 'v2', 'uncharged-request'), 'amount_minor' => -50],
            [...$entry, 'user_id' => $other->id, 'description' => VerificationBilling::chargeDescription('nin', 'v2', 'uncharged-request'), 'amount_minor' => -100],
        ]);

        $this->actingAs($admin)->get(route('admin.records', 'requests'))->assertOk()
            ->assertSee(['Amount charged', 'Balance before', 'Balance after', '₦7.00', '₦26.00', '₦19.00', '₦2.00', '₦17.00'])
            ->assertDontSee('₦99.99')
            ->assertViewHas('records', function ($records): bool {
                $byReference = $records->getCollection()->keyBy('reference');
                $standard = $byReference->get('standard-charge');
                $legacy = $byReference->get('legacy-error-charge');
                $uncharged = $byReference->get('uncharged-request');

                return (int) $standard->charged_minor === 700
                    && (int) $standard->balance_before === 2600
                    && (int) $standard->balance_after === 1900
                    && (int) $legacy->charged_minor === 200
                    && (int) $legacy->balance_before === 1900
                    && (int) $legacy->balance_after === 1700
                    && $uncharged->charged_minor === null
                    && $uncharged->balance_before === null
                    && $uncharged->balance_after === null;
            });
    }

    public function test_api_keys_can_be_replaced_and_are_encrypted_at_rest(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('portal.api'))->assertOk()->assertSee('Generate an API key');
        $this->post(route('portal.key'))->assertRedirect(route('portal.api'));
        $firstKey = $user->fresh()->api_key;
        $this->assertStringStartsWith('billp_', $firstKey);
        $this->assertNotSame($firstKey, DB::table('users')->where('id', $user->id)->value('api_key'));

        $this->post(route('portal.key'))->assertRedirect(route('portal.api'));
        $this->assertNotSame($firstKey, $user->fresh()->api_key);
        $this->get(route('portal.api'))->assertOk()->assertSee($user->fresh()->api_key)->assertDontSee($firstKey);
    }

    public function test_admins_can_review_private_documents_and_publish_pricing_and_docs(): void
    {
        Storage::fake('local');
        [$customer, $admin] = User::factory()->count(2)->create();
        $admin->is_admin = true;
        $admin->save();

        $this->actingAs($customer)->get(route('admin.index'))->assertForbidden();
        $this->get(route('portal.access'))->assertOk()->assertSee('Business verification');
        $this->post(route('portal.apply'), [
            'business_name' => 'Example Verification',
            'registration_number' => 'RC1234',
            'use_case' => 'Validate customer identity.',
            'document' => UploadedFile::fake()->create('registration.pdf', 10, 'application/pdf'),
        ])->assertRedirect(route('portal.access'));

        $application = DB::table('live_access_applications')->where('user_id', $customer->id)->sole();
        Storage::disk('local')->assertExists($application->document_path);
        $this->get(route('admin.document', $application->id))->assertForbidden();
        $this->get(route('portal.access'))->assertOk()->assertSee('Pending');

        $this->actingAs($admin)->get(route('admin.index'))->assertOk()->assertSee('Pending applications');
        $this->get(route('admin.users.index'))->assertForbidden();
        $this->get(route('admin.records', 'requests'))->assertOk();
        $this->get(route('admin.records', 'applications'))->assertOk()->assertSee('RC1234');
        $this->get(route('admin.document', $application->id))->assertDownload();
        $this->post(route('admin.review', $application->id), ['status' => 'approved'])->assertRedirect(route('admin.records', 'applications'));

        $this->get(route('admin.catalog'))->assertOk()->assertSee(['NIN', 'Phone', 'BVN', 'Personalization', 'IPE clearing', 'V1', 'V2', 'Not set']);
        $this->post(route('admin.price'), [
            'service' => 'Identity',
            'version' => 'v3',
            'price' => '200.00',
            'available' => '1',
        ])->assertRedirect(route('admin.catalog'));
        $this->assertDatabaseHas('service_prices', ['service' => 'Identity', 'price_minor' => 20000, 'error_charge_minor' => 0]);
        $this->get(route('admin.catalog'))->assertOk()->assertSee(['Identity', 'V3', '₦200.00']);
        $this->get(route('admin.content', 'docs'))->assertOk();
        $this->post(route('admin.publish', 'docs'), ['slug' => 'v3', 'title' => 'Version three', 'body' => '<script>Example</script>'])
            ->assertRedirect(route('admin.content', 'docs'));
        $this->get(route('admin.content', 'docs'))->assertOk()->assertSee('Version three');

        $this->actingAs($customer)->get(route('portal.access'))->assertOk()->assertSee('Approved');
        $this->get(route('portal.pricing'))->assertOk()->assertSee('₦200.00')->assertSee('Available');
        $this->get(route('portal.page', 'docs-v3'))->assertOk()->assertSee('<script>Example</script>')->assertDontSee('<script>Example</script>', false);
    }
}
