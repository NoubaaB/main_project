<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            $needsCanRecover = !Schema::hasColumn('users', 'can_recover_password');
            $needsDailyLimit = !Schema::hasColumn('users', 'daily_recovery_limit');

            if ($needsCanRecover || $needsDailyLimit) {
                Schema::table('users', function (Blueprint $table) use ($needsCanRecover, $needsDailyLimit) {
                    if ($needsCanRecover) {
                        $col = $table->boolean('can_recover_password')->default(true);
                        if (Schema::hasColumn('users', 'is_active')) {
                            $col->after('is_active');
                        }
                    }

                    if ($needsDailyLimit) {
                        $col = $table->unsignedSmallInteger('daily_recovery_limit')->default(10);
                        if (Schema::hasColumn('users', 'can_recover_password')) {
                            $col->after('can_recover_password');
                        } elseif (Schema::hasColumn('users', 'is_active')) {
                            $col->after('is_active');
                        }
                    }
                });
            }

            DB::table('users')
                ->whereNull('can_recover_password')
                ->update(['can_recover_password' => 1]);

            DB::table('users')
                ->whereNull('daily_recovery_limit')
                ->update(['daily_recovery_limit' => 10]);
        }

        Schema::dropIfExists('mail_settings');

        if (!Schema::hasTable('password_reset_logs')) {
            Schema::create('password_reset_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('email')->index();
                $table->foreignId('initiated_by')->nullable()->index();
                $table->string('channel', 30)->default('self_request');
                $table->string('status', 30)->default('sent'); // sent | failed | blocked
                $table->text('error_message')->nullable();
                $table->string('locale', 5)->default('en');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('password_reset_tokens')) {
            Schema::create('password_reset_tokens', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('token');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('company_settings')) {
            $now = now();
            $defaults = [
                'support_contact_name' => 'ELBACHIR NOUBAA',
                'support_phone' => '+212 616-550828',
                'support_whatsapp' => '+212 616-550828',
                'support_email' => 'bachirvillamar@gmail.com',
                'recovery_reset_expire_minutes' => '60',
                'recovery_default_daily_limit' => '10',
                'recovery_mail_active' => '1',
            ];

            foreach ($defaults as $key => $value) {
                $existing = DB::table('company_settings')->where('key', $key)->first();
                if (!$existing) {
                    DB::table('company_settings')->insert([
                        'key' => $key,
                        'value' => $value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } elseif ($existing->value === null || trim((string) $existing->value) === '') {
                    DB::table('company_settings')
                        ->where('id', $existing->id)
                        ->update([
                            'value' => $value,
                            'updated_at' => $now,
                        ]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users')) {
            $dropCols = [];
            if (Schema::hasColumn('users', 'daily_recovery_limit')) {
                $dropCols[] = 'daily_recovery_limit';
            }
            if (Schema::hasColumn('users', 'can_recover_password')) {
                $dropCols[] = 'can_recover_password';
            }
            if (!empty($dropCols)) {
                Schema::table('users', function (Blueprint $table) use ($dropCols) {
                    $table->dropColumn($dropCols);
                });
            }
        }
    }
};
