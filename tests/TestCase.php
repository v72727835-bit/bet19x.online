<?php

namespace Tests;

use App\Http\Middleware\CheckBlockedIp;
use App\Http\Middleware\CheckLicense;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // All product models use the "tenant" connection. In tests point it (and the
        // default connection) at one in-memory sqlite database.
        // TEST_MYSQL=host:db:user:pass runs the suite against MySQL/MariaDB (strict mode, like production)
        $mysql = env('TEST_MYSQL') ? explode(':', env('TEST_MYSQL')) : null;
        config([
            'database.default' => 'tenant',
            'database.connections.tenant' => $mysql
                ? ['driver' => 'mysql', 'host' => $mysql[0], 'port' => 3306, 'database' => $mysql[1], 'username' => $mysql[2], 'password' => $mysql[3] ?? '',
                   'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null]
                : ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'astech.secret' => 'test-secret',
            'astech.currency' => 'INR',
        ]);
        app('db')->purge('tenant');
        if ($mysql) {
            Schema::dropAllTables();
        }

        $this->withoutMiddleware([ResolveTenant::class, CheckBlockedIp::class, CheckLicense::class]);
        $this->createSchema();
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('phone')->nullable();
            $t->timestamp('email_verified_at')->nullable(); $t->string('password'); $t->rememberToken();
            $t->boolean('is_blocked')->default(false); $t->unsignedBigInteger('agent_id')->nullable(); $t->timestamps();
        });
        Schema::create('admins', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->string('role')->default('support'); $t->boolean('is_active')->default(true); $t->text('permissions')->nullable();
            $t->timestamp('email_verified_at')->nullable(); $t->rememberToken(); $t->timestamps();
        });
        Schema::create('wallets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->unique();
            $t->decimal('deposit_balance', 10, 2)->default(0);
            $t->decimal('winnings_balance', 10, 2)->default(0);
            $t->decimal('bonus_balance', 10, 2)->default(0); $t->timestamps();
        });
        Schema::create('wallet_transactions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('wallet_id'); $t->string('type'); $t->decimal('amount', 10, 2);
            $t->string('description')->nullable(); $t->string('reference_id')->nullable(); $t->timestamps();
        });
        Schema::create('deposit_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->decimal('amount', 10, 2);
            $t->unsignedBigInteger('payment_method_id')->nullable(); $t->string('method')->default('manual'); $t->string('reference_note')->nullable(); $t->string('screenshot_path')->nullable();
            $t->string('status')->default('pending'); $t->text('admin_remarks')->nullable();
            $t->unsignedBigInteger('processed_by')->nullable(); $t->timestamp('processed_at')->nullable(); $t->timestamps();
        });
        Schema::create('payment_methods', function (Blueprint $t) {
            $t->id(); $t->string('title'); $t->string('upi_id')->nullable(); $t->string('payee_name')->nullable(); $t->string('qr_image_path')->nullable();
            $t->string('bank_name')->nullable(); $t->string('account_holder')->nullable(); $t->string('account_number')->nullable(); $t->string('ifsc')->nullable();
            $t->text('instructions')->nullable(); $t->decimal('min_amount', 10, 2)->default(100); $t->decimal('max_amount', 10, 2)->nullable();
            $t->unsignedInteger('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('withdrawal_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->decimal('amount', 10, 2);
            $t->string('account_details')->nullable(); $t->string('status')->default('pending');
            $t->text('admin_remarks')->nullable(); $t->unsignedBigInteger('processed_by')->nullable();
            $t->timestamp('processed_at')->nullable(); $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('admin_id')->nullable(); $t->string('module'); $t->string('action');
            $t->text('description')->nullable(); $t->string('ip_address')->nullable(); $t->timestamps();
        });
        Schema::create('support_conversations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->unique(); $t->string('status')->default('open');
            $t->unsignedInteger('user_unread')->default(0); $t->unsignedInteger('admin_unread')->default(0);
            $t->timestamp('last_message_at')->nullable(); $t->timestamps();
        });
        Schema::create('support_messages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('conversation_id'); $t->string('sender'); $t->unsignedBigInteger('admin_id')->nullable();
            $t->text('body'); $t->timestamps();
        });
        Schema::create('site_settings', function (Blueprint $t) {
            $t->id(); $t->string('site_name')->nullable(); $t->string('logo_path')->nullable(); $t->string('favicon_path')->nullable();
            $t->string('ticker_text')->nullable(); $t->text('footer_text')->nullable(); $t->text('provider_order')->nullable(); $t->timestamps();
        });
        Schema::create('agents', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('parent_id')->nullable(); $t->string('name'); $t->string('email')->unique(); $t->string('phone')->nullable();
            $t->string('password'); $t->string('role')->default('agent'); $t->decimal('commission_rate', 5, 2)->default(0);
            $t->decimal('credit_limit', 12, 2)->default(0); $t->decimal('credit_used', 12, 2)->default(0); $t->decimal('wallet_balance', 12, 2)->default(0);
            $t->boolean('is_active')->default(true); $t->timestamp('last_login_at')->nullable(); $t->timestamps();
        });
        Schema::create('hero_banners', function (Blueprint $t) {
            $t->id(); $t->string('image_path'); $t->string('link_url')->nullable(); $t->integer('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        foreach (['site_stats' => ['icon', 'value', 'label'], 'top_winners' => ['avatar', 'name', 'contest_name', 'amount_won'], 'featured_contests' => ['title'], 'sport_categories' => ['name']] as $table => $cols) {
            Schema::create($table, function (Blueprint $t) use ($cols) {
                $t->id(); foreach ($cols as $c) { $t->string($c)->nullable(); } $t->integer('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps();
            });
        }
        Schema::create('menu_items', function (Blueprint $t) {
            $t->id(); $t->string('label'); $t->string('url'); $t->integer('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('user_teams', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('match_event_id')->nullable(); $t->timestamps(); });
        Schema::create('contest_entries', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('contest_id')->nullable(); $t->string('status')->nullable(); $t->decimal('entry_fee_paid', 12, 2)->default(0); $t->decimal('prize_won', 12, 2)->default(0); $t->timestamps(); });
        Schema::create('login_logs', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('admin_id')->nullable(); $t->string('ip_address')->nullable(); $t->string('device')->nullable(); $t->text('user_agent')->nullable(); $t->timestamp('login_at')->nullable(); $t->timestamps(); });
        Schema::create('astech_bet_logs', function (Blueprint $t) {
            $t->id(); $t->string('transaction_id', 191)->unique(); $t->string('user_id', 50)->index();
            $t->string('game_id', 120)->nullable(); $t->string('round_id', 191)->nullable();
            $t->decimal('bet', 12, 2)->default(0); $t->decimal('win', 12, 2)->default(0);
            $t->decimal('from_deposit', 12, 2)->default(0); $t->decimal('from_winnings', 12, 2)->default(0);
            $t->decimal('balance_before', 12, 2)->default(0); $t->decimal('balance_after', 12, 2)->default(0);
            $t->string('currency', 10)->default('INR'); $t->boolean('rolled_back')->default(false); $t->timestamps();
        });
    }
}
