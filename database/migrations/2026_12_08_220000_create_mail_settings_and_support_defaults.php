<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mail_settings')) {
            Schema::create('mail_settings', function (Blueprint $table) {
                $table->id();
                $table->string('mailer', 30)->default('smtp');
                $table->string('host')->default('smtp.gmail.com');
                $table->unsignedSmallInteger('port')->default(587);
                $table->string('encryption', 20)->nullable()->default('tls');
                $table->string('username')->nullable();
                $table->text('password')->nullable();
                $table->string('from_address')->nullable();
                $table->string('from_name')->nullable();
                $table->unsignedSmallInteger('reset_expire_minutes')->default(60);
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_tested_at')->nullable();
                $table->string('last_test_status', 30)->nullable();
                $table->text('last_test_error')->nullable();
                $table->foreignId('updated_by')->nullable()->index();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('password_reset_logs')) {
            Schema::create('password_reset_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('email')->index();
                $table->foreignId('initiated_by')->nullable()->index();
                $table->string('channel', 30)->default('self_request');
                $table->string('status', 30)->default('sent');
                $table->text('error_message')->nullable();
                $table->string('locale', 5)->default('en');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
            });
        }

        // Seed initial mail_settings row if empty
        if (DB::table('mail_settings')->count() === 0) {
            $now = now();
            DB::table('mail_settings')->insert([
                'mailer' => 'smtp',
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'encryption' => 'tls',
                'username' => 'bachirvillamar@gmail.com',
                'password' => Crypt::encryptString('azerty123456*'),
                'from_address' => 'bachirvillamar@gmail.com',
                'from_name' => 'Jupiter ERP — Villamar',
                'reset_expire_minutes' => 60,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Seed company_settings support contact defaults only if missing
        if (Schema::hasTable('company_settings')) {
            $now = now();
            $supportDefaults = [
                'support_contact_name' => 'ELBACHIR NOUBAA',
                'support_phone' => '+212 616-550828',
                'support_whatsapp' => '+212 616-550828',
                'support_email' => 'bachirvillamar@gmail.com',
            ];

            foreach ($supportDefaults as $key => $value) {
                $exists = DB::table('company_settings')->where('key', $key)->exists();
                if (!$exists) {
                    DB::table('company_settings')->insert([
                        'key' => $key,
                        'value' => $value,
                        'created_at' => $now,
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
        Schema::dropIfExists('password_reset_logs');
        Schema::dropIfExists('mail_settings');
    }
};
