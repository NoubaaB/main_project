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
        Schema::create('ai_business_rules', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->string('code', 80);
            $table->string('category', 64);
            $table->string('scope', 64)->default('company');
            $table->string('rule_type', 32)->default('formula');
            $table->unsignedBigInteger('active_version_id')->nullable();
            $table->unsignedInteger('latest_version_number')->default(1);
            $table->boolean('is_archived')->default(false);
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('code', 'ai_bk_rules_code_uq');
            $table->index('category', 'ai_bk_rules_cat_idx');
            $table->index('active_version_id', 'ai_bk_rules_active_ver_idx');
            $table->index('is_archived', 'ai_bk_rules_archived_idx');

            $table->foreign('archived_by', 'ai_bk_rules_archived_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('created_by', 'ai_bk_rules_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('updated_by', 'ai_bk_rules_updated_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        Schema::create('ai_business_rule_versions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 24)->default('draft');
            $table->string('name_fr', 180);
            $table->string('name_en', 180);
            $table->string('name_es', 180);
            $table->string('name_ar', 180)->nullable();
            $table->text('description_fr')->nullable();
            $table->text('description_en')->nullable();
            $table->text('description_es')->nullable();
            $table->json('keywords')->nullable();
            $table->json('formula_ast');
            $table->text('formula_human_fr')->nullable();
            $table->text('formula_human_en')->nullable();
            $table->text('formula_human_es')->nullable();
            $table->json('variables');
            $table->json('allowed_filters')->nullable();
            $table->string('unit', 32)->default('%');
            $table->unsignedTinyInteger('precision')->default(2);
            $table->string('rounding_mode', 24)->default('half_up');
            $table->string('zero_denominator_policy', 32)->default('cannot_calculate');
            $table->string('null_policy', 32)->default('explicit_warning');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->unsignedBigInteger('supersedes_version_id')->nullable();
            $table->text('change_reason')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->char('immutable_hash', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['rule_id', 'version_number'], 'ai_bk_rv_rule_ver_uq');
            $table->index('status', 'ai_bk_rv_status_idx');
            $table->index(['status', 'effective_from', 'effective_to'], 'ai_bk_rv_status_eff_idx');
            $table->index('supersedes_version_id', 'ai_bk_rv_supersedes_idx');

            $table->foreign('rule_id', 'ai_bk_rv_rule_id_fk')
                ->references('id')
                ->on('ai_business_rules')
                ->cascadeOnDelete();
            $table->foreign('created_by', 'ai_bk_rv_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('submitted_by', 'ai_bk_rv_submitted_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('approved_by', 'ai_bk_rv_approved_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('rejected_by', 'ai_bk_rv_rejected_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        Schema::create('ai_business_rule_aliases', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('rule_version_id');
            $table->string('locale', 12);
            $table->string('alias', 180);
            $table->string('normalized_alias', 180);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['rule_version_id', 'locale', 'normalized_alias'], 'ai_bk_ra_ver_loc_norm_uq');
            $table->index('locale', 'ai_bk_ra_locale_idx');
            $table->index('normalized_alias', 'ai_bk_ra_norm_idx');

            $table->foreign('rule_id', 'ai_bk_ra_rule_id_fk')
                ->references('id')
                ->on('ai_business_rules')
                ->cascadeOnDelete();
            $table->foreign('rule_version_id', 'ai_bk_ra_ver_id_fk')
                ->references('id')
                ->on('ai_business_rule_versions')
                ->cascadeOnDelete();
        });

        Schema::create('ai_business_rule_tests', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('rule_version_id');
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->json('mock_inputs');
            $table->string('expected_status', 32)->default('ok');
            $table->decimal('expected_value', 18, 6)->nullable();
            $table->decimal('tolerance', 12, 6)->default(0.000100);
            $table->boolean('last_run_passed')->nullable();
            $table->decimal('last_run_actual', 18, 6)->nullable();
            $table->string('last_run_status', 32)->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            $table->index('rule_version_id', 'ai_bk_rt_ver_idx');

            $table->foreign('rule_version_id', 'ai_bk_rt_ver_id_fk')
                ->references('id')
                ->on('ai_business_rule_versions')
                ->cascadeOnDelete();
            $table->foreign('created_by', 'ai_bk_rt_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        Schema::create('ai_business_rule_approvals', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('rule_version_id');
            $table->string('action', 32);
            $table->unsignedBigInteger('actor_id');
            $table->string('actor_role', 100)->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('action', 'ai_bk_rap_action_idx');
            $table->index(['rule_id', 'created_at'], 'ai_bk_rap_rule_created_idx');
            $table->index('rule_version_id', 'ai_bk_rap_ver_idx');

            $table->foreign('rule_id', 'ai_bk_rap_rule_id_fk')
                ->references('id')
                ->on('ai_business_rules')
                ->cascadeOnDelete();
            $table->foreign('rule_version_id', 'ai_bk_rap_ver_id_fk')
                ->references('id')
                ->on('ai_business_rule_versions')
                ->cascadeOnDelete();
            $table->foreign('actor_id', 'ai_bk_rap_actor_id_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        Schema::create('ai_business_knowledge_notes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->string('code', 80);
            $table->string('category', 64);
            $table->string('status', 24)->default('draft');
            $table->string('title_fr', 200);
            $table->string('title_en', 200);
            $table->string('title_es', 200);
            $table->string('title_ar', 200)->nullable();
            $table->longText('content_fr')->nullable();
            $table->longText('content_en')->nullable();
            $table->longText('content_es')->nullable();
            $table->longText('content_ar')->nullable();
            $table->json('keywords')->nullable();
            $table->unsignedBigInteger('linked_rule_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('code', 'ai_bk_notes_code_uq');
            $table->index('category', 'ai_bk_notes_cat_idx');
            $table->index('status', 'ai_bk_notes_status_idx');

            $table->foreign('linked_rule_id', 'ai_bk_notes_rule_id_fk')
                ->references('id')
                ->on('ai_business_rules')
                ->nullOnDelete();
            $table->foreign('created_by', 'ai_bk_notes_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('submitted_by', 'ai_bk_notes_submitted_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('approved_by', 'ai_bk_notes_approved_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('rejected_by', 'ai_bk_notes_rejected_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('archived_by', 'ai_bk_notes_archived_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        Schema::create('ai_business_knowledge_usage_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('rule_id')->nullable();
            $table->unsignedBigInteger('rule_version_id')->nullable();
            $table->unsignedInteger('version_number')->nullable();
            $table->char('immutable_hash', 64)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_role', 100)->nullable();
            $table->string('channel', 32)->default('ai_tool');
            $table->string('action', 32)->default('calculate');
            $table->string('query_text', 300)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->json('filters')->nullable();
            $table->string('outcome', 32);
            $table->string('denied_reason', 500)->nullable();
            $table->decimal('result_value', 18, 6)->nullable();
            $table->string('result_unit', 32)->nullable();
            $table->char('agent_run_id', 36)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('outcome', 'ai_bk_ul_outcome_idx');
            $table->index('agent_run_id', 'ai_bk_ul_run_idx');
            $table->index(['rule_id', 'created_at'], 'ai_bk_ul_rule_created_idx');
            $table->index(['user_id', 'created_at'], 'ai_bk_ul_user_created_idx');

            $table->foreign('rule_id', 'ai_bk_ul_rule_id_fk')
                ->references('id')
                ->on('ai_business_rules')
                ->nullOnDelete();
            $table->foreign('rule_version_id', 'ai_bk_ul_ver_id_fk')
                ->references('id')
                ->on('ai_business_rule_versions')
                ->nullOnDelete();
            $table->foreign('user_id', 'ai_bk_ul_user_id_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_business_knowledge_usage_logs');
        Schema::dropIfExists('ai_business_knowledge_notes');
        Schema::dropIfExists('ai_business_rule_approvals');
        Schema::dropIfExists('ai_business_rule_tests');
        Schema::dropIfExists('ai_business_rule_aliases');
        Schema::dropIfExists('ai_business_rule_versions');
        Schema::dropIfExists('ai_business_rules');
    }
};
