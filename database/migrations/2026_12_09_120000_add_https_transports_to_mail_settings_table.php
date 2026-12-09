<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mail_settings')) {
            return;
        }

        $needsWebhookUrl = !Schema::hasColumn('mail_settings', 'webhook_url');
        $needsApiKey = !Schema::hasColumn('mail_settings', 'api_key');
        $needsAppBaseUrl = !Schema::hasColumn('mail_settings', 'app_base_url');

        if ($needsWebhookUrl || $needsApiKey || $needsAppBaseUrl) {
            Schema::table('mail_settings', function (Blueprint $table) use ($needsWebhookUrl, $needsApiKey, $needsAppBaseUrl) {
                if ($needsWebhookUrl) {
                    $table->text('webhook_url')->nullable()->after('password');
                }
                if ($needsApiKey) {
                    $table->text('api_key')->nullable()->after('webhook_url');
                }
                if ($needsAppBaseUrl) {
                    $table->string('app_base_url', 255)->nullable()->after('from_name');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('mail_settings')) {
            return;
        }

        $columnsToDrop = [];
        foreach (['webhook_url', 'api_key', 'app_base_url'] as $column) {
            if (Schema::hasColumn('mail_settings', $column)) {
                $columnsToDrop[] = $column;
            }
        }

        if (!empty($columnsToDrop)) {
            Schema::table('mail_settings', function (Blueprint $table) use ($columnsToDrop) {
                $table->dropColumn($columnsToDrop);
            });
        }
    }
};
