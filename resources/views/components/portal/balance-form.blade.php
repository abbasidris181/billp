@props(['action', 'byEmail' => false])
<form class="portal-panel-body portal-form" method="POST" action="{{ $action }}">
    @csrf
    <div class="portal-form-grid">
        @if ($byEmail)
            <label>User email<input type="email" name="email" maxlength="255" value="{{ old('email') }}" required></label>
        @endif
        <label>Transaction type<select name="transaction_type"><option value="credit" @selected(old('transaction_type') === 'credit')>Credit</option><option value="debit" @selected(old('transaction_type') === 'debit')>Debit</option></select></label>
        <label>Amount (₦)<input name="amount" inputmode="decimal" pattern="[0-9]{1,8}(\.[0-9]{1,2})?" value="{{ old('amount') }}" required></label>
        <label>Reason<input name="reason" value="{{ old('reason') }}" maxlength="255" required></label>
    </div>
    <div><button class="portal-btn portal-btn-primary">Apply adjustment</button></div>
</form>
