<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AgentController extends Controller
{
    public function index(Request $request)
    {
        $query = Agent::with('parent')->withCount('users');

        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->get('role')) {
            $query->where('role', $role);
        }

        $agents = $query->latest()->paginate(20)->withQueryString();
        $masterAgents = Agent::where('role', 'master_agent')->orderBy('name')->get();
        $allAgents = Agent::orderBy('name')->get();

        return view('admin.agents.index', compact('agents', 'masterAgents', 'allAgents'));
    }

    public function show(Agent $agent)
    {
        $agent->load(['parent', 'children', 'users' => fn ($q) => $q->latest()->take(50)]);

        $downlineUserIds = $agent->users()->pluck('id');
        $revenue = \App\Models\ContestEntry::whereIn('user_id', $downlineUserIds)->sum('entry_fee_paid');
        $payouts = \App\Models\ContestEntry::whereIn('user_id', $downlineUserIds)->sum('prize_won');
        $netRevenue = $revenue - $payouts;
        $commissionEarned = max($netRevenue, 0) * ($agent->commission_rate / 100);

        return view('admin.agents.show', compact('agent', 'revenue', 'payouts', 'netRevenue', 'commissionEarned'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'parent_id' => 'nullable|exists:agents,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:agents,email',
            'phone' => 'nullable|string|max:20',
            'password' => 'required|string|min:6',
            'role' => 'required|in:master_agent,agent,sub_agent',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'credit_limit' => 'required|numeric|min:0',
        ]);

        $data['email'] = strtolower(trim($data['email']));
        $data['password'] = Hash::make($data['password']);
        $agent = Agent::create($data);

        AuditLog::record('Agent Management', 'Create Agent', "Created {$agent->role}: {$agent->name}");

        return back()->with('status', 'Agent create ho gaya.');
    }

    public function edit(Agent $agent)
    {
        $blocked = $agent->scopeIds(); // can't become a child of itself or its own downline
        $parents = Agent::whereNotIn('id', $blocked)->orderBy('name')->get();

        return view('admin.agents.edit', compact('agent', 'parents'));
    }

    /** Admin credit / debit of an agent's credit limit or commission balance. */
    public function adjust(Request $request, Agent $agent)
    {
        $data = $request->validate([
            'action' => 'required|in:credit,debit',
            'field' => 'required|in:credit_limit,wallet_balance',
            'amount' => 'required|numeric|min:0.01|max:100000000',
            'reason' => 'required|string|max:255',
        ]);
        $amount = round((float) $data['amount'], 2);
        $field = $data['field'];
        $error = null;

        \Illuminate\Support\Facades\DB::connection($agent->getConnectionName())->transaction(function () use ($agent, $data, $amount, $field, &$error) {
            $a = Agent::whereKey($agent->id)->lockForUpdate()->first();
            $cur = (float) $a->{$field};
            $new = $data['action'] === 'credit' ? $cur + $amount : $cur - $amount;
            if ($new < 0) {
                $error = 'Debit nahi ho sakta: abhi sirf ₹' . number_format($cur, 2) . ' hai.';
                return;
            }
            if ($field === 'credit_limit' && $new < (float) $a->credit_used) {
                $error = 'Credit limit ₹' . number_format((float) $a->credit_used, 2) . ' (jitna agent use kar chuka hai) se neeche nahi ja sakti.';
                return;
            }
            $a->{$field} = $new;
            $a->save();
        });

        if ($error) {
            return back()->withErrors(['amount' => $error]);
        }

        AuditLog::record('Agent Management', 'Agent ' . ucfirst($data['action']), "Agent #{$agent->id} ({$agent->name}): {$data['action']} {$amount} ({$field}) - {$data['reason']}");

        return back()->with('status', ($data['action'] === 'credit' ? 'Credit' : 'Debit') . ' ho gaya: ₹' . number_format($amount, 2));
    }

    public function update(Request $request, Agent $agent)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'credit_limit' => 'required|numeric|min:0',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique($agent->getConnectionName() . '.agents', 'email')->ignore($agent->id)],
            'role' => 'sometimes|required|in:master_agent,agent,sub_agent',
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::notIn($agent->scopeIds())],
            'new_password' => 'nullable|string|min:6|max:100',
        ], ['parent_id.not_in' => 'Agent ko khud ke ya apne neeche wale agent ke under nahi rakh sakte.']);

        if (array_key_exists('parent_id', $data) && $data['parent_id'] && ! Agent::whereKey($data['parent_id'])->exists()) {
            return back()->withErrors(['parent_id' => 'Parent agent nahi mila.'])->withInput();
        }
        if (isset($data['email'])) {
            $data['email'] = strtolower(trim($data['email']));
        }

        $newPassword = $data['new_password'] ?? null;
        unset($data['new_password']);
        $agent->fill($data);
        if ($newPassword) {
            $agent->password = Hash::make($newPassword);
        }
        $agent->save();

        AuditLog::record('Agent Management', 'Update Agent', "Updated agent #{$agent->id} ({$agent->name})" . ($newPassword ? ' and set a new password' : ''));

        return redirect()->route('admin.agents.show', $agent)->with('status', $newPassword ? 'Agent update ho gaya aur naya password set ho gaya.' : 'Agent update ho gaya.');
    }

    /** Admin opens the agent panel as this agent (with that agent's own scope). */
    public function loginAs(Request $request, Agent $agent)
    {
        Auth::guard('agent')->login($agent);
        $request->session()->put('agent_impersonator_admin_id', auth('admin')->id());

        AuditLog::record('Agent Management', 'Login As Agent', "Logged in as {$agent->role} #{$agent->id} ({$agent->email})");

        return redirect()->route('agent.dashboard');
    }

    public function toggle(Agent $agent)
    {
        $agent->update(['is_active' => ! $agent->is_active]);

        AuditLog::record('Agent Management', $agent->is_active ? 'Activate Agent' : 'Deactivate Agent', $agent->name);

        return back()->with('status', 'Agent status update ho gaya.');
    }

    public function assignUser(Request $request, Agent $agent)
    {
        $data = $request->validate(['user_id' => 'required|exists:users,id']);

        $user = \App\Models\User::findOrFail($data['user_id']);
        $user->update(['agent_id' => $agent->id]);

        AuditLog::record('Agent Management', 'Assign User', "User #{$user->id} assigned to agent {$agent->name}");

        return back()->with('status', 'User agent ko assign ho gaya.');
    }

    public function destroy(Agent $agent)
    {
        if ($agent->children()->exists() || $agent->users()->exists()) {
            return back()->with('status', 'Is agent ke under users/sub-agents hain, pehle unhe reassign karo.');
        }

        AuditLog::record('Agent Management', 'Delete Agent', "{$agent->name} ({$agent->email})");
        $agent->delete();

        return redirect()->route('admin.agents.index')->with('status', 'Agent delete ho gaya.');
    }

    /** Admin moves credit or commission balance between agents (e.g. master to master). */
    public function transferForm(Request $request)
    {
        $agents = Agent::orderByRaw("CASE role WHEN 'master_agent' THEN 0 WHEN 'agent' THEN 1 ELSE 2 END")->orderBy('name')->get();
        $history = \App\Services\AgentTransfer::history();
        $userHistory = \App\Services\AgentUserTransfer::history();

        return view('admin.agents.transfer', compact('agents', 'history', 'userHistory'));
    }

    /** Admin moves money between any agent and any player, in either direction. */
    public function transferUser(Request $request)
    {
        $data = $request->validate([
            'direction' => 'required|in:agent_to_user,user_to_agent',
            'agent_id' => 'required|integer',
            'user' => 'required|max:255',
            'kind' => 'required|in:' . implode(',', array_keys(\App\Services\AgentTransfer::KINDS)),
            'amount' => 'required|numeric|min:' . \App\Services\AgentUserTransfer::MIN . '|max:' . \App\Services\AgentUserTransfer::MAX,
            'reason' => 'required|string|max:120',
        ]);

        $agent = Agent::find($data['agent_id']);
        $user = \App\Services\WalletTransfer::findUser($data['user']);
        if (! $agent) {
            return back()->withInput()->withErrors(['agent_id' => 'Agent nahi mila.']);
        }
        if (! $user) {
            return back()->withInput()->withErrors(['user' => 'Player nahi mila (user ID, email ya phone check karein).']);
        }

        $by = 'admin ' . auth('admin')->user()->name;
        try {
            $ref = $data['direction'] === 'agent_to_user'
                ? \App\Services\AgentUserTransfer::agentToUser($agent, $user, (float) $data['amount'], $data['kind'], $by, $data['reason'])
                : \App\Services\AgentUserTransfer::userToAgent($user, $agent, (float) $data['amount'], $data['kind'], $by, $data['reason']);
        } catch (\DomainException $e) {
            return back()->withInput()->withErrors(['user_amount' => $e->getMessage()]);
        }

        [$fromName, $toName] = $data['direction'] === 'agent_to_user' ? [$agent->name, $user->name] : [$user->name, $agent->name];

        return back()->with('status', '₹' . number_format((float) $data['amount'], 2) . " {$fromName} se {$toName} ko transfer ho gaya. Ref {$ref}");
    }

    public function transfer(Request $request)
    {
        $data = $request->validate([
            'from_id' => 'required|integer|different:to_id',
            'to_id' => 'required|integer',
            'kind' => 'required|in:' . implode(',', array_keys(\App\Services\AgentTransfer::KINDS)),
            'amount' => 'required|numeric|min:' . \App\Services\AgentTransfer::MIN,
            'reason' => 'required|string|max:120',
        ], ['from_id.different' => 'Bhejne wala aur paane wala agent alag hone chahiye.']);

        $from = Agent::find($data['from_id']);
        $to = Agent::find($data['to_id']);
        if (! $from || ! $to) {
            return back()->withInput()->withErrors(['from_id' => 'Agent nahi mila.']);
        }

        try {
            $ref = \App\Services\AgentTransfer::send($from, $to, (float) $data['amount'], $data['kind'], 'admin ' . auth('admin')->user()->name, $data['reason']);
        } catch (\DomainException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('status', '₹' . number_format((float) $data['amount'], 2) . ' ' . strtolower(\App\Services\AgentTransfer::KINDS[$data['kind']]) . " {$from->name} se {$to->name} ko transfer ho gaya. Ref {$ref}");
    }
}
