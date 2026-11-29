<div class="fx-card p-5 mt-4 max-w-xl">
    <p class="fx-heading text-sm mb-1">Credit / Debit</p>
    <p class="fx-muted text-xs mb-3">Credit limit ₹{{ number_format($agent->credit_limit, 2) }} (used ₹{{ number_format($agent->credit_used, 2) }}) · Commission balance ₹{{ number_format($agent->wallet_balance, 2) }}</p>
    @if (auth('admin')->user()?->role === 'super_admin')
    <form method="POST" action="{{ route('admin.agents.adjust', $agent) }}" class="space-y-2">
        @csrf
        <select name="field" class="fx-input text-xs w-full">
            <option value="credit_limit">Credit limit</option>
            <option value="wallet_balance">Commission / wallet balance</option>
        </select>
        <div class="flex gap-2">
            <select name="action" class="fx-input text-xs">
                <option value="credit">Credit (+)</option>
                <option value="debit">Debit (-)</option>
            </select>
            <input type="number" step="0.01" min="0.01" name="amount" placeholder="Amount" class="fx-input text-xs flex-1" required>
        </div>
        <input type="text" name="reason" placeholder="Reason" class="fx-input text-xs w-full" required>
        @error('amount')<p class="text-xs" style="color:#f87171">{{ $message }}</p>@enderror
        <button class="fx-btn text-xs w-full">Apply</button>
    </form>
    @else
        <p class="fx-muted text-xs">Sirf super admin credit/debit kar sakta hai.</p>
    @endif
</div>
