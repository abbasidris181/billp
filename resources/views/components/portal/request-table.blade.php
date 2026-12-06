@props(['records', 'empty' => 'No verification requests found.', 'admin' => false, 'showCharge' => false, 'showBalances' => false])
@if ($records->isEmpty())
    <div class="portal-empty"><span><x-portal.icon name="list" /></span><p>{{ $empty }}</p></div>
@else
    <div class="portal-table-wrap">
        <table class="portal-table">
            <thead><tr><th>Reference</th>@if($admin)<th>Account</th>@endif<th>Service</th><th>Version</th>@if($showCharge)<th>Amount charged</th>@endif @if($admin || $showBalances)<th>Balance before</th><th>Balance after</th>@endif<th>Status</th><th>Date</th><th>Result</th></tr></thead>
            <tbody>
                @foreach ($records as $record)
                    <tr>
                        <td><strong>{{ $record->reference }}</strong></td>
                        @if($admin)<td>{{ $record->email }}</td>@endif
                        <td>{{ $record->service }}</td><td>{{ strtoupper($record->version) }}</td>
                        @if ($showCharge)
                            <td>@if($record->charged_minor !== null)<x-portal.amount :minor="$record->charged_minor" />@else — @endif</td>
                        @endif
                        @if ($admin || $showBalances)
                            <td>@if($record->balance_before !== null)<x-portal.amount :minor="$record->balance_before" />@else — @endif</td>
                            <td>@if($record->balance_after !== null)<x-portal.amount :minor="$record->balance_after" />@else — @endif</td>
                        @endif
                        <td><x-portal.status :status="$record->status" /></td><td>{{ $record->created_at }}</td>
                        <td><a class="portal-link" href="{{ route($admin ? 'admin.result' : 'portal.result', ['id' => $record->id] + (isset($record->source) && $record->source !== 'verification' ? ['source' => $record->source] : [])) }}">Details<span class="sr-only"> for {{ $record->reference }}</span></a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
