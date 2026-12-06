@props(['totals'])

<section class="portal-panel">
    <header class="portal-panel-head"><h2>Today's requests</h2></header>
    <dl class="portal-panel-body portal-today-requests grid gap-x-6 gap-y-1">
        @foreach ($totals as $service => $total)
            <div class="flex min-w-0 items-baseline justify-between gap-3">
                <dt>{{ $service }}</dt>
                <dd class="shrink-0 tabular-nums">{{ number_format($total) }}</dd>
            </div>
        @endforeach
    </dl>
</section>
