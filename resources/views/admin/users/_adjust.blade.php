<div class="fx-card p-5 mt-4 max-w-xl">
    <p class="fx-heading text-sm mb-1">Wallet Credit / Debit</p>
    <p class="fx-muted text-xs mb-3">Current: Deposit ₹{{ number_format($user->wallet->deposit_balance ?? 0, 2) }} · Winnings ₹{{ number_format($user->wallet->winnings_balance ?? 0, 2) }} · Bonus ₹{{ number_format($user->wallet->bonus_balance ?? 0, 2) }}</p>
    @if (auth('admin')->user()?->role === 'super_admin')
    <form method="POST" action="{{ route('admin.wallet.adjust', $user) }}" class="space-y-2">
        @csrf
        <select name="balance_type" class="fx-input text-xs w-full">
            <option value="deposit_balance">Deposit Balance</option>
            <option value="winnings_balance">Winnings Balance</option>
            <option value="bonus_balance">Bonus Balance</option>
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
