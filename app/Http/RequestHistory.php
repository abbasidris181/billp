<?php

namespace App\Http;

use App\Http\Clients\VerificationBilling;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RequestHistory
{
    /** @param array{CarbonInterface, CarbonInterface}|null $window */
    public static function query(?int $userId, ?array $window = null): Builder
    {
        $verification = self::source('verification_requests', $userId, $window)
            ->select('id', 'user_id', 'reference', 'service', 'version', 'status', 'created_at')
            ->selectRaw("'verification' as source, NULL as tracking_id");

        $instantIpe = self::source('instant_ipe_requests', $userId, $window)
            ->select('id', 'user_id', 'reference')
            ->selectRaw("'instant-ipe' as service, 'v1' as version")
            ->addSelect('status', 'created_at')
            ->selectRaw("'instant-ipe' as source")->addSelect('tracking_id');

        $verification->unionAll($instantIpe);

        foreach (['personalization' => 'legacy-personalization', 'ipeclearing' => 'legacy-clearance'] as $service => $source) {
            $prefix = VerificationBilling::chargeDescription($service, 'v1', '');
            $referenceStart = mb_strlen($prefix) + 1;
            $legacy = self::source('billing_entries', $userId, $window)
                ->whereNull('actor_id')->where('amount_minor', '<', 0)->where('description', 'like', $prefix.'%')
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('verification_requests as request')
                    ->whereColumn('request.user_id', 'billing_entries.user_id')
                    ->whereRaw('request.reference = SUBSTR(billing_entries.description, ?)', [$referenceStart]))
                ->select('id', 'user_id')
                ->selectRaw('SUBSTR(description, ?) as reference', [$referenceStart])
                ->selectRaw("? as service, 'v1' as version, 'submitted' as status", [$service])
                ->addSelect('created_at')->selectRaw('? as source, NULL as tracking_id', [$source]);
            $verification->unionAll($legacy);
        }

        return DB::query()->fromSub($verification, 'request_history');
    }

    /** @return array<string, int> */
    public static function todayByService(?int $userId = null): array
    {
        $today = now('Africa/Lagos')->startOfDay()->toImmutable();
        $counts = self::query($userId, [$today->utc(), $today->addDay()->utc()])
            ->select('version', 'service')->selectRaw('COUNT(*) as total')
            ->groupBy('version', 'service')->orderBy('version')->orderBy('service')->get()
            ->groupBy('version')->map(fn ($rows) => $rows->pluck('total', 'service'));

        $catalog = config('verification_catalog');
        $catalog['v1'] = ['instant-ipe' => 'Instant-ipe', ...$catalog['v1']];
        $totals = [];

        foreach (array_keys($catalog + $counts->all()) as $version) {
            $services = $catalog[$version] ?? [];
            $versionCounts = $counts->get($version)?->all() ?? [];

            foreach (array_keys($services + $versionCounts) as $service) {
                $label = $services[$service] ?? $service;
                $displayLabel = $service === 'instant-ipe' ? $label : $label.' '.strtoupper($version);
                $totals[$displayLabel] = (int) ($versionCounts[$service] ?? 0);
            }
        }

        return $totals;
    }

    /** @param array{CarbonInterface, CarbonInterface}|null $window */
    private static function source(string $table, ?int $userId, ?array $window): Builder
    {
        $query = DB::table($table);

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($window !== null) {
            $query->where('created_at', '>=', $window[0])->where('created_at', '<', $window[1]);
        }

        return $query;
    }
}
