<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PIN = 'hidden_payments_pin';

    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        $pin = DB::table('users')->orderBy('id')->value(self::PIN);

        if ($pin !== null) {
            DB::table('settings')->insert(['key' => self::PIN, 'value' => $pin, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(self::PIN);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string(self::PIN)->nullable();
        });

        DB::table('users')->orderBy('id')->limit(1)->update([self::PIN => DB::table('settings')->where('key', self::PIN)->value('value')]);
        Schema::dropIfExists('settings');
    }
};
