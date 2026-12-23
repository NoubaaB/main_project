<?php

use App\Services\Accounting\AccountingReferenceDataService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('accounting_journals') || !Schema::hasTable('accounting_accounts')) {
            return;
        }

        app(AccountingReferenceDataService::class)->ensureSeeded((int) date('Y'));
    }

    public function down(): void
    {
        $hasEntries = Schema::hasTable('accounting_entries')
            && DB::table('accounting_entries')->exists();

        if ($hasEntries) {
            return;
        }

        if (Schema::hasTable('accounting_account_mappings')) {
            DB::table('accounting_account_mappings')
                ->where('is_confirmed', false)
                ->where('version', 1)
                ->whereNull('updated_by')
                ->delete();
        }

        if (Schema::hasTable('accounting_fec_settings')) {
            DB::table('accounting_fec_settings')
                ->whereNull('updated_by')
                ->delete();
        }

        if (Schema::hasTable('accounting_accounts')) {
            $defaultCodes = array_column(AccountingReferenceDataService::DEFAULT_CGNC_ACCOUNTS, 'code');
            DB::table('accounting_accounts')
                ->whereIn('code', $defaultCodes)
                ->where('is_auxiliary', false)
                ->delete();
        }

        if (Schema::hasTable('accounting_journals')) {
            $defaultJournals = array_column(AccountingReferenceDataService::DEFAULT_JOURNALS, 'code');
            DB::table('accounting_journals')
                ->whereIn('code', $defaultJournals)
                ->delete();
        }
    }
};
