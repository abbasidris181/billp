<?php

namespace App\Http\Clients;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class VerificationBilling
{
    /**
     * @return array{status: 'reserved', reference: string, user_id: int, price: int, error_fee: int}|array{status: 'unavailable'|'insufficient'}
     */
    public function reserve(int $userId, string $service, string $version, bool $includeErrorFee = false): array
    {
        return DB::transaction(function () use ($userId, $service, $version, $includeErrorFee): array {
            $account = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            $rate = DB::table('service_prices as price')
                ->leftJoin('user_service_prices as override', fn ($join) => $join
                    ->on('override.service_price_id', '=', 'price.id')->where('override.user_id', $userId))
                ->where('price.service', $service)->where('price.version', $version)->where('price.available', true)
                ->select('price.error_charge_minor')->selectRaw('COALESCE(override.price_minor, price.price_minor) AS amount')
                ->first();

            if ($account?->account_status !== 'active' || $rate?->amount === null) {
                return ['status' => 'unavailable'];
            }

            $price = (int) $rate->amount;
            $errorFee = $includeErrorFee && $version === 'v1'
                && DB::table('verification_settings')->where('version', 'v1')->value('charge_errors')
                ? (int) $rate->error_charge_minor
                : 0;
            $maximum = max($price, $errorFee);

            if (self::availableBalance($userId) < $maximum) {
                return ['status' => 'insufficient'];
            }

            $reference = (string) Str::uuid();
            DB::table('verification_wallet_reservations')->insert([
                'id' => $reference,
                'user_id' => $userId,
                'amount_minor' => $maximum,
                'expires_at' => now()->addMinutes(5),
            ]);

            return ['status' => 'reserved', 'reference' => $reference, 'user_id' => $userId, 'price' => $price, 'error_fee' => $errorFee];
        }, 3);
    }

    /**
     * @param  array{reference: string, user_id: int}  $reservation
     * @param  (Closure(): bool)|null  $record
     */
    public function settle(array $reservation, int $amount, string $description, ?Closure $record = null): bool
    {
        return DB::transaction(function () use ($reservation, $amount, $description, $record): bool {
            $userId = $reservation['user_id'];
            DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            $query = DB::table('verification_wallet_reservations')->where('id', $reservation['reference'])->where('user_id', $userId);
            $hold = (clone $query)->where('expires_at', '>', now())->lockForUpdate()->first();

            if ($hold === null) {
                return false;
            }

            if ($amount < 0 || $amount > (int) $hold->amount_minor) {
                throw new LogicException('The verification charge exceeds its reservation.');
            }

            $accepted = $record === null || $record();

            if ($accepted && $amount > 0) {
                DB::table('billing_entries')->insert([
                    'user_id' => $userId,
                    'description' => $description,
                    'amount_minor' => -$amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $query->delete();

            return $accepted;
        }, 3);
    }

    /** @param array{reference: string, user_id: int} $reservation */
    public function release(array $reservation): void
    {
        DB::table('verification_wallet_reservations')
            ->where('id', $reservation['reference'])->where('user_id', $reservation['user_id'])->delete();
    }

    public static function availableBalance(int $userId): int
    {
        $balance = DB::table('billing_entries')->where('user_id', $userId)->selectRaw('COALESCE(SUM(amount_minor), 0)');
        $reserved = DB::table('verification_wallet_reservations')->where('user_id', $userId)
            ->where('expires_at', '>', now())->selectRaw('COALESCE(SUM(amount_minor), 0)');
        $totals = DB::query()->selectSub($balance, 'balance')->selectSub($reserved, 'reserved')->first();

        return (int) $totals->balance - (int) $totals->reserved;
    }

    public static function chargeDescription(string $service, string $version, string $reference): string
    {
        if ($service === 'instant-ipe') {
            return 'Instant-ipe charge · '.$reference;
        }

        return strtoupper($version).' '.strtoupper($service).' charge · '.$reference;
    }

    /** @param Collection<int, object> $requests */
    public static function attachRequestCharges(Collection $requests): void
    {
        $descriptions = $requests->mapWithKeys(fn ($request): array => [
            $request->reference => [
                VerificationBilling::chargeDescription($request->service, $request->version, $request->reference),
                VerificationProvider::errorChargeDescription($request->service, $request->reference),
            ],
        ]);

        $history = DB::table('billing_entries')->whereIn('user_id', $requests->pluck('user_id')->unique())
            ->select('id', 'user_id', 'description', 'amount_minor', 'actor_id')
            ->selectRaw('SUM(amount_minor) OVER (PARTITION BY user_id ORDER BY id ROWS UNBOUNDED PRECEDING) AS balance_after');

        $charges = DB::query()->fromSub($history, 'ledger')
            ->whereIn('description', $descriptions->flatten()->unique())
            ->where('amount_minor', '<', 0)->whereNull('actor_id')->orderBy('id')->get()
            ->groupBy('user_id')->map(fn (Collection $entries): Collection => $entries->keyBy('description'));

        foreach ($requests as $request) {
            [$standard, $error] = $descriptions[$request->reference];
            $accountCharges = $charges->get($request->user_id);
            $entry = $accountCharges?->get($standard)
                ?? ($request->version === 'v1' ? $accountCharges?->get($error) : null);

            $request->charged_minor = $entry === null ? null : -(int) $entry->amount_minor;
            $request->balance_after = $entry === null ? null : (int) $entry->balance_after;
            $request->balance_before = $entry === null ? null : (int) $entry->balance_after - (int) $entry->amount_minor;
        }
    }
}
