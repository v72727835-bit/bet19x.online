<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminAdjustAndSearchTest extends TestCase
{
    private function admin(string $role = 'super_admin'): Admin
    {
        return Admin::create(['name' => 'Boss', 'email' => uniqid() . '@admin.com', 'password' => 'secret123', 'role' => $role, 'is_active' => true, 'permissions' => $role === 'super_admin' ? null : ['users', 'agents']]);
    }

    private function player(float $dep = 100): User
    {
        $u = User::create(['name' => 'Raju', 'email' => uniqid() . '@p.com', 'password' => 'x']);
        Wallet::create(['user_id' => $u->id, 'deposit_balance' => $dep]);
        return $u;
    }

    private function agent(): Agent
    {
        return Agent::create(['name' => 'M1', 'email' => uniqid() . '@m.com', 'password' => 'secret123', 'role' => 'master_agent', 'commission_rate' => 10, 'credit_limit' => 1000, 'credit_used' => 400, 'wallet_balance' => 50, 'is_active' => true]);
    }

    public function test_admin_can_credit_and_debit_user_and_not_go_negative(): void
    {
        $u = $this->player(100);
        $a = $this->actingAs($this->admin(), 'admin');
        $a->post("/admin/wallet/{$u->id}/adjust", ['action' => 'credit', 'balance_type' => 'deposit_balance', 'amount' => 50, 'reason' => 'bonus'])->assertSessionHasNoErrors();
        $this->assertEquals(150, $u->wallet->fresh()->deposit_balance);
        $a->post("/admin/wallet/{$u->id}/adjust", ['action' => 'debit', 'balance_type' => 'deposit_balance', 'amount' => 70, 'reason' => 'fix'])->assertSessionHasNoErrors();
        $this->assertEquals(80, $u->wallet->fresh()->deposit_balance);
        $a->post("/admin/wallet/{$u->id}/adjust", ['action' => 'debit', 'balance_type' => 'deposit_balance', 'amount' => 500, 'reason' => 'x'])->assertSessionHasErrors('amount');
        $this->assertEquals(80, $u->wallet->fresh()->deposit_balance);
    }

    public function test_user_show_and_edit_have_credit_and_debit(): void
    {
        $u = $this->player();
        $a = $this->actingAs($this->admin(), 'admin');
        foreach (["/admin/users/{$u->id}", "/admin/users/{$u->id}/edit"] as $url) {
            $a->get($url)->assertOk()->assertSee('Credit (+)', false)->assertSee('Debit (-)', false);
        }
    }

    public function test_agent_show_and_edit_adjust(): void
    {
        $g = $this->agent();
        $a = $this->actingAs($this->admin(), 'admin');
        foreach (["/admin/agents/{$g->id}", "/admin/agents/{$g->id}/edit"] as $url) {
            $a->get($url)->assertOk()->assertSee('Debit (-)', false);
        }
        $a->post("/admin/agents/{$g->id}/adjust", ['field' => 'credit_limit', 'action' => 'credit', 'amount' => 200, 'reason' => 'r']);
        $this->assertEquals(1200, $g->fresh()->credit_limit);
        $a->post("/admin/agents/{$g->id}/adjust", ['field' => 'credit_limit', 'action' => 'debit', 'amount' => 900, 'reason' => 'r'])->assertSessionHasErrors('amount'); // below used
        $this->assertEquals(1200, $g->fresh()->credit_limit);
        $a->post("/admin/agents/{$g->id}/adjust", ['field' => 'wallet_balance', 'action' => 'debit', 'amount' => 20, 'reason' => 'r']);
        $this->assertEquals(30, $g->fresh()->wallet_balance);
        $a->post("/admin/agents/{$g->id}/adjust", ['field' => 'wallet_balance', 'action' => 'debit', 'amount' => 99, 'reason' => 'r'])->assertSessionHasErrors('amount');
    }

    public function test_downline_user_links_and_sub_admin_cannot_adjust(): void
    {
        $g = $this->agent();
        $u = $this->player();
        $u->forceFill(['agent_id' => $g->id])->save();
        $this->actingAs($this->admin(), 'admin')->get("/admin/agents/{$g->id}")->assertOk()->assertSee("/admin/users/{$u->id}/edit", false);
        $sub = $this->actingAs($this->admin('sub_admin'), 'admin');
        $sub->post("/admin/wallet/{$u->id}/adjust", ['action' => 'credit', 'balance_type' => 'deposit_balance', 'amount' => 5, 'reason' => 'x'])->assertForbidden();
        $sub->post("/admin/agents/{$g->id}/adjust", ['field' => 'credit_limit', 'action' => 'credit', 'amount' => 5, 'reason' => 'x'])->assertForbidden();
    }

    public function test_category_name_search_returns_only_that_category(): void
    {
        Cache::forget('astech_games');
        Http::fake(['*' => Http::response(['status' => 'success', 'content' => ['games' => [
            ['gameId' => 'a', 'title' => 'Sport Hero', 'provider' => 'p1', 'category' => 'slots', 'currencies' => ['INR']],
            ['gameId' => 'b', 'title' => 'Cricket', 'provider' => 'p2', 'category' => 'sportsbook', 'currencies' => ['INR']],
            ['gameId' => 'c', 'title' => 'Football', 'provider' => 'p2', 'category' => 'sportsbook', 'currencies' => ['INR']],
        ]]])]);
        $this->getJson('/games/list?q=sport')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('matched_category', 'sportsbook');
        $this->getJson('/games/list?q=hero')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('matched_category', null);
    }

    public function test_game_launch_opens_on_our_own_page(): void
    {
        Cache::forget('astech_games');
        $this->mock(\App\Services\AsTechApi::class, fn ($m) => $m->shouldReceive('open')->andReturn(['gameUrl' => 'https://provider.example/play?x=1']));
        $this->actingAs($this->player())->get('/games/launch/g1')->assertOk()->assertSee('<iframe', false)->assertSee('provider.example', false);
    }
}
