<?php

declare(strict_types=1);

namespace Tests\Feature\Household;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PinMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pin_set_before_the_login_was_removed_is_kept(): void
    {
        $migration = require database_path('migrations/2026_12_26_000004_create_settings_table.php');
        User::factory()->create();
        $migration->down();
        DB::table('users')->update(['hidden_payments_pin' => 'stored-hash']);

        $migration->up();

        $this->assertSame('stored-hash', Setting::query()->find(Setting::HIDDEN_PAYMENTS_PIN)?->value);
    }
}
