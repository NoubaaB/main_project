<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Create quality_parameters catalog table
        if (!Schema::hasTable('quality_parameters')) {
            Schema::create('quality_parameters', function (Blueprint $table) {
                $table->id();
                $table->string('code', 80)->unique();
                $table->string('category', 40)->default('custom')->index();
                $table->string('name_fr', 160);
                $table->string('name_en', 160);
                $table->string('name_es', 160);
                $table->text('description_fr')->nullable();
                $table->text('description_en')->nullable();
                $table->text('description_es')->nullable();
                $table->string('input_type', 30)->default('numeric_range');
                $table->string('unit', 30)->nullable();
                $table->decimal('min_value', 12, 4)->nullable();
                $table->decimal('max_value', 12, 4)->nullable();
                $table->decimal('warning_min', 12, 4)->nullable();
                $table->decimal('warning_max', 12, 4)->nullable();
                $table->decimal('target_value', 12, 4)->nullable();
                $table->smallInteger('scale_min')->nullable();
                $table->smallInteger('scale_max')->nullable();
                $table->boolean('expected_boolean')->nullable()->default(true);
                $table->json('options')->nullable();
                $table->json('applies_to_modules');
                $table->json('applies_to_states');
                $table->json('applies_to_inspection_types')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->boolean('is_required')->default(false);
                $table->boolean('is_critical')->default(false);
                $table->boolean('is_system')->default(false);
                $table->boolean('show_on_certificate')->default(true);
                $table->string('legacy_column', 40)->nullable();
                $table->string('icon', 60)->nullable();
                $table->decimal('weight_score', 5, 2)->default(1.00);
                $table->unsignedSmallInteger('display_order')->default(0)->index();
                $table->timestamps();
                $table->softDeletes();

                $table->comment('Configurable quality control parameters catalog (EU 103/76, HACCP thermal, physicochemical, hygiene)');
            });
        }

        // 2. Create quality_templates table
        if (!Schema::hasTable('quality_templates')) {
            Schema::create('quality_templates', function (Blueprint $table) {
                $table->id();
                $table->string('code', 80)->unique();
                $table->string('name_fr', 160);
                $table->string('name_en', 160);
                $table->string('name_es', 160);
                $table->text('description_fr')->nullable();
                $table->text('description_en')->nullable();
                $table->text('description_es')->nullable();
                $table->string('source_module', 20)->default('all');
                $table->string('storage_type', 20)->default('all');
                $table->string('default_inspection_type', 40)->nullable();
                $table->json('parameter_ids');
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->boolean('is_system')->default(false);
                $table->unsignedSmallInteger('display_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->comment('Reusable quality control inspection templates / checklists');
            });
        }

        // 3. Create quality_settings singleton table
        if (!Schema::hasTable('quality_settings')) {
            Schema::create('quality_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('enable_qc_on_productions')->default(true);
                $table->boolean('enable_qc_on_charges')->default(true);
                $table->boolean('enable_qc_on_shippings')->default(true);
                $table->boolean('auto_evaluate_decision')->default(true);
                $table->string('evaluation_mode', 30)->default('strict_worst');
                $table->boolean('auto_reject_on_critical_fail')->default(true);
                $table->boolean('auto_reject_on_non_admis')->default(true);
                $table->boolean('auto_reinspection_on_warning')->default(false);
                $table->boolean('allow_manual_decision_override')->default(true);
                $table->decimal('min_pass_score_percent', 5, 2)->default(80.00);
                $table->decimal('min_warning_score_percent', 5, 2)->default(60.00);
                $table->decimal('fresh_temp_min', 8, 2)->default(-1.00);
                $table->decimal('fresh_temp_max', 8, 2)->default(4.00);
                $table->decimal('frozen_temp_min', 8, 2)->default(-30.00);
                $table->decimal('frozen_temp_max', 8, 2)->default(-18.00);
                $table->boolean('require_inspector_signoff')->default(true);
                $table->boolean('require_supervisor_approval')->default(false);
                $table->boolean('require_corrective_action_on_fail')->default(true);
                $table->boolean('lock_production_on_approved_qc')->default(true);
                $table->string('reference_prefix', 20)->default('QC');
                $table->string('sanitary_approval_number', 80)->nullable();
                $table->string('regulatory_standard_label', 160)->default('EU Reg. 103/76 & HACCP Cold-Chain');
                $table->text('certificate_header_note_fr')->nullable();
                $table->text('certificate_header_note_en')->nullable();
                $table->text('certificate_header_note_es')->nullable();
                $table->text('certificate_footer_note_fr')->nullable();
                $table->text('certificate_footer_note_en')->nullable();
                $table->text('certificate_footer_note_es')->nullable();
                $table->boolean('show_signature_blocks')->default(true);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->comment('Global quality control policy and certificate configuration singleton');
            });
        }

        // 4. Upgrade quality_controls (nullable production_id across MySQL & SQLite + additive columns)
        if (Schema::hasTable('quality_controls')) {
            if (Schema::hasColumn('quality_controls', 'production_id')) {
                $driver = DB::getDriverName();
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $this->dropForeignKeysOnMySql('quality_controls', 'production_id');
                    DB::statement('ALTER TABLE `quality_controls` MODIFY COLUMN `production_id` BIGINT UNSIGNED NULL');
                    Schema::table('quality_controls', function (Blueprint $table) {
                        $table->foreign('production_id', 'quality_controls_production_id_foreign')
                            ->references('id')
                            ->on('productions')
                            ->cascadeOnDelete();
                    });
                } else {
                    Schema::table('quality_controls', function (Blueprint $table) {
                        $table->unsignedBigInteger('production_id')->nullable()->change();
                    });
                }
            }

            Schema::table('quality_controls', function (Blueprint $table) {
                if (!Schema::hasColumn('quality_controls', 'reference_code')) {
                    $table->string('reference_code', 40)->nullable()->unique()->after('id');
                }
                if (!Schema::hasColumn('quality_controls', 'source_type')) {
                    $table->string('source_type', 20)->default('production')->index()->after('reference_code');
                }
                if (!Schema::hasColumn('quality_controls', 'charge_id')) {
                    $table->foreignId('charge_id')->nullable()->after('production_id')->constrained('charges')->nullOnDelete();
                }
                if (!Schema::hasColumn('quality_controls', 'shipping_id')) {
                    $table->foreignId('shipping_id')->nullable()->after('charge_id')->constrained('shippings')->nullOnDelete();
                }
                if (!Schema::hasColumn('quality_controls', 'quality_template_id')) {
                    $table->foreignId('quality_template_id')->nullable()->after('shipping_id')->constrained('quality_templates')->nullOnDelete();
                }
                if (!Schema::hasColumn('quality_controls', 'conformity_status')) {
                    $table->string('conformity_status', 20)->default('pending')->index()->after('decision');
                }
                if (!Schema::hasColumn('quality_controls', 'conformity_score')) {
                    $table->decimal('conformity_score', 5, 2)->nullable()->after('conformity_status');
                }
                if (!Schema::hasColumn('quality_controls', 'evaluated_params_count')) {
                    $table->unsignedSmallInteger('evaluated_params_count')->default(0)->after('conformity_score');
                }
                if (!Schema::hasColumn('quality_controls', 'failed_params_count')) {
                    $table->unsignedSmallInteger('failed_params_count')->default(0)->after('evaluated_params_count');
                }
                if (!Schema::hasColumn('quality_controls', 'warning_params_count')) {
                    $table->unsignedSmallInteger('warning_params_count')->default(0)->after('failed_params_count');
                }
                if (!Schema::hasColumn('quality_controls', 'critical_failed')) {
                    $table->boolean('critical_failed')->default(false)->after('warning_params_count');
                }
                if (!Schema::hasColumn('quality_controls', 'evaluation_summary')) {
                    $table->json('evaluation_summary')->nullable()->after('critical_failed');
                }
                if (!Schema::hasColumn('quality_controls', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approval_status');
                }
            });
        }

        // 5. Upgrade quality_control_items (preserving check_name, result, value, notes)
        if (Schema::hasTable('quality_control_items')) {
            Schema::table('quality_control_items', function (Blueprint $table) {
                if (!Schema::hasColumn('quality_control_items', 'quality_parameter_id')) {
                    $table->foreignId('quality_parameter_id')->nullable()->after('quality_control_id')->constrained('quality_parameters')->nullOnDelete();
                }
                if (!Schema::hasColumn('quality_control_items', 'parameter_code')) {
                    $table->string('parameter_code', 80)->nullable()->index()->after('quality_parameter_id');
                }
                if (!Schema::hasColumn('quality_control_items', 'parameter_type')) {
                    $table->string('parameter_type', 30)->nullable()->after('parameter_code');
                }
                if (!Schema::hasColumn('quality_control_items', 'numeric_value')) {
                    $table->decimal('numeric_value', 12, 4)->nullable()->after('value');
                }
                if (!Schema::hasColumn('quality_control_items', 'boolean_value')) {
                    $table->boolean('boolean_value')->nullable()->after('numeric_value');
                }
                if (!Schema::hasColumn('quality_control_items', 'unit')) {
                    $table->string('unit', 30)->nullable()->after('boolean_value');
                }
                if (!Schema::hasColumn('quality_control_items', 'status')) {
                    $table->string('status', 20)->default('n_a')->after('result');
                }
                if (!Schema::hasColumn('quality_control_items', 'is_critical_breach')) {
                    $table->boolean('is_critical_breach')->default(false)->after('status');
                }
                if (!Schema::hasColumn('quality_control_items', 'threshold_snapshot')) {
                    $table->json('threshold_snapshot')->nullable()->after('is_critical_breach');
                }
                if (!Schema::hasColumn('quality_control_items', 'display_order')) {
                    $table->unsignedSmallInteger('display_order')->default(0)->after('threshold_snapshot');
                }
            });
        }

        // 6. Add enable_quality_control flag to charge_categories & shipping_categories
        if (Schema::hasTable('charge_categories') && !Schema::hasColumn('charge_categories', 'enable_quality_control')) {
            Schema::table('charge_categories', function (Blueprint $table) {
                $table->boolean('enable_quality_control')->default(false)->after('enable_invoices');
            });
        }

        if (Schema::hasTable('shipping_categories') && !Schema::hasColumn('shipping_categories', 'enable_quality_control')) {
            Schema::table('shipping_categories', function (Blueprint $table) {
                $table->boolean('enable_quality_control')->default(false)->after('enable_invoices');
            });
        }

        // 7. Seed 17 system parameters, 3 system templates, and singleton quality_settings (idempotent)
        $this->seedSystemDefaults();
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (Schema::hasTable('shipping_categories') && Schema::hasColumn('shipping_categories', 'enable_quality_control')) {
            Schema::table('shipping_categories', function (Blueprint $table) {
                $table->dropColumn('enable_quality_control');
            });
        }

        if (Schema::hasTable('charge_categories') && Schema::hasColumn('charge_categories', 'enable_quality_control')) {
            Schema::table('charge_categories', function (Blueprint $table) {
                $table->dropColumn('enable_quality_control');
            });
        }

        if (Schema::hasTable('quality_control_items')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->dropForeignKeysOnMySql('quality_control_items', 'quality_parameter_id');
            } elseif (Schema::hasColumn('quality_control_items', 'quality_parameter_id')) {
                try {
                    Schema::table('quality_control_items', function (Blueprint $table) {
                        $table->dropForeign(['quality_parameter_id']);
                    });
                } catch (\Throwable) {
                }
            }

            if (Schema::hasColumn('quality_control_items', 'parameter_code')) {
                try {
                    Schema::table('quality_control_items', function (Blueprint $table) {
                        $table->dropIndex(['parameter_code']);
                    });
                } catch (\Throwable) {
                }
            }

            Schema::table('quality_control_items', function (Blueprint $table) {
                $cols = [
                    'quality_parameter_id', 'parameter_code', 'parameter_type',
                    'numeric_value', 'boolean_value', 'unit', 'status',
                    'is_critical_breach', 'threshold_snapshot', 'display_order',
                ];
                $existing = array_values(array_filter($cols, fn (string $c) => Schema::hasColumn('quality_control_items', $c)));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });
        }

        if (Schema::hasTable('quality_controls')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->dropForeignKeysOnMySql('quality_controls', 'charge_id');
                $this->dropForeignKeysOnMySql('quality_controls', 'shipping_id');
                $this->dropForeignKeysOnMySql('quality_controls', 'quality_template_id');
            } else {
                foreach (['charge_id', 'shipping_id', 'quality_template_id'] as $fkCol) {
                    if (Schema::hasColumn('quality_controls', $fkCol)) {
                        try {
                            Schema::table('quality_controls', function (Blueprint $table) use ($fkCol) {
                                $table->dropForeign([$fkCol]);
                            });
                        } catch (\Throwable) {
                        }
                    }
                }
            }

            foreach ([
                ['reference_code', 'dropUnique'],
                ['source_type', 'dropIndex'],
                ['conformity_status', 'dropIndex'],
            ] as [$idxCol, $dropMethod]) {
                if (Schema::hasColumn('quality_controls', $idxCol)) {
                    try {
                        Schema::table('quality_controls', function (Blueprint $table) use ($idxCol, $dropMethod) {
                            $table->{$dropMethod}([$idxCol]);
                        });
                    } catch (\Throwable) {
                    }
                }
            }

            Schema::table('quality_controls', function (Blueprint $table) {
                $cols = [
                    'reference_code', 'source_type', 'charge_id', 'shipping_id',
                    'quality_template_id', 'conformity_status', 'conformity_score',
                    'evaluated_params_count', 'failed_params_count', 'warning_params_count',
                    'critical_failed', 'evaluation_summary', 'approved_at',
                ];
                $existing = array_values(array_filter($cols, fn (string $c) => Schema::hasColumn('quality_controls', $c)));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });

            if (Schema::hasColumn('quality_controls', 'production_id')) {
                DB::table('quality_controls')->whereNull('production_id')->delete();
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $this->dropForeignKeysOnMySql('quality_controls', 'production_id');
                    DB::statement('ALTER TABLE `quality_controls` MODIFY COLUMN `production_id` BIGINT UNSIGNED NOT NULL');
                    Schema::table('quality_controls', function (Blueprint $table) {
                        $table->foreign('production_id', 'quality_controls_production_id_foreign')
                            ->references('id')
                            ->on('productions')
                            ->cascadeOnDelete();
                    });
                } else {
                    Schema::table('quality_controls', function (Blueprint $table) {
                        $table->unsignedBigInteger('production_id')->nullable(false)->change();
                    });
                }
            }
        }

        Schema::dropIfExists('quality_settings');
        Schema::dropIfExists('quality_templates');
        Schema::dropIfExists('quality_parameters');
    }

    private function dropForeignKeysOnMySql(string $tableName, string $columnName): void
    {
        $dbName = DB::getDatabaseName();
        $constraints = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$dbName, $tableName, $columnName]
        );

        foreach ($constraints as $constraint) {
            $name = $constraint->CONSTRAINT_NAME ?? null;
            if ($name) {
                DB::statement("ALTER TABLE `{$tableName}` DROP FOREIGN KEY `{$name}`");
            }
        }
    }

    private function seedSystemDefaults(): void
    {
        $now = now();

        $euOptions = static function (array $descFr, array $descEn, array $descEs): array {
            return [
                [
                    'value' => 'extra',
                    'label_fr' => 'Extra',
                    'label_en' => 'Extra',
                    'label_es' => 'Extra',
                    'description_fr' => $descFr['extra'],
                    'description_en' => $descEn['extra'],
                    'description_es' => $descEs['extra'],
                    'score' => 100,
                    'status' => 'pass',
                    'color' => '#2E7D32',
                ],
                [
                    'value' => 'a',
                    'label_fr' => 'Catégorie A',
                    'label_en' => 'Grade A',
                    'label_es' => 'Categoría A',
                    'description_fr' => $descFr['a'],
                    'description_en' => $descEn['a'],
                    'description_es' => $descEs['a'],
                    'score' => 85,
                    'status' => 'pass',
                    'color' => '#1565C0',
                ],
                [
                    'value' => 'b',
                    'label_fr' => 'Catégorie B',
                    'label_en' => 'Grade B',
                    'label_es' => 'Categoría B',
                    'description_fr' => $descFr['b'],
                    'description_en' => $descEn['b'],
                    'description_es' => $descEs['b'],
                    'score' => 65,
                    'status' => 'warning',
                    'color' => '#EF6C00',
                ],
                [
                    'value' => 'non_admis',
                    'label_fr' => 'Non Admis',
                    'label_en' => 'Not Admitted',
                    'label_es' => 'No Admitido',
                    'description_fr' => $descFr['non_admis'],
                    'description_en' => $descEn['non_admis'],
                    'description_es' => $descEs['non_admis'],
                    'score' => 0,
                    'status' => 'fail',
                    'color' => '#C62828',
                ],
            ];
        };

        $parameters = [
            // 1-8: EU 103/76 Organoleptic Freshness Criteria
            [
                'code' => 'eu_skin',
                'category' => 'organoleptic',
                'name_fr' => 'Peau & Pigmentation (UE 103/76)',
                'name_en' => 'Skin & Pigmentation (EU 103/76)',
                'name_es' => 'Piel y Pigmentación (UE 103/76)',
                'description_fr' => 'Aspect de la peau, éclat irisé et limpidité du mucus cutané.',
                'description_en' => 'Skin appearance, iridescent luster, and clarity of cutaneous mucus.',
                'description_es' => 'Aspecto de la piel, brillo iridiscente y claridad del mucus cutáneo.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Pigmentation vive et irisée ; mucus transparent',
                        'a' => 'Pigmentation vive sans éclat ; mucus légèrement trouble',
                        'b' => 'Pigmentation en voie de décoloration, terne ; mucus opaque',
                        'non_admis' => 'Peau terne ; mucus laiteux',
                    ],
                    [
                        'extra' => 'Bright, iridescent pigmentation; transparent mucus',
                        'a' => 'Bright but not shiny; slightly cloudy mucus',
                        'b' => 'Discoloring, dull; opaque mucus',
                        'non_admis' => 'Dull skin; milky mucus',
                    ],
                    [
                        'extra' => 'Pigmentación viva e iridiscente; mucus transparente',
                        'a' => 'Pigmentación viva sin brillo; mucus ligeramente turbio',
                        'b' => 'Decolorada y apagada; mucus opaco',
                        'non_admis' => 'Piel apagada; mucus lechoso',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'skin_grade',
                'icon' => 'mdi-fish',
                'weight_score' => 1.00,
                'display_order' => 10,
            ],
            [
                'code' => 'eu_eyes',
                'category' => 'organoleptic',
                'name_fr' => 'Œil & Cornée (UE 103/76)',
                'name_en' => 'Eyes & Cornea (EU 103/76)',
                'name_es' => 'Ojos y Córnea (UE 103/76)',
                'description_fr' => 'Convexité du globe oculaire, transparence de la cornée et pupille.',
                'description_en' => 'Eye convexity, corneal clarity, and pupil brightness.',
                'description_es' => 'Convexidad ocular, transparencia de la córnea y pupila.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Convexe, cornée transparente ; pupille noire brillante',
                        'a' => 'Légèrement affaissé ; cornée légèrement opalescente',
                        'b' => 'Œil plat ; pupille opaque',
                        'non_admis' => 'Concave ; cornée laiteuse ; pupille grise',
                    ],
                    [
                        'extra' => 'Convex, transparent cornea; bright black pupil',
                        'a' => 'Slightly sunken; slightly opalescent cornea',
                        'b' => 'Flat eye; opaque pupil',
                        'non_admis' => 'Concave; milky cornea; grey pupil',
                    ],
                    [
                        'extra' => 'Convexo, córnea transparente; pupila negra brillante',
                        'a' => 'Ligeramente hundido; córnea ligeramente opalescente',
                        'b' => 'Ojo plano; pupila opaca',
                        'non_admis' => 'Cóncavo; córnea lechosa; pupila gris',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'eye_grade',
                'icon' => 'mdi-eye-outline',
                'weight_score' => 1.00,
                'display_order' => 20,
            ],
            [
                'code' => 'eu_gills',
                'category' => 'organoleptic',
                'name_fr' => 'Branchies (UE 103/76)',
                'name_en' => 'Gills (EU 103/76)',
                'name_es' => 'Branquias (UE 103/76)',
                'description_fr' => 'Couleur des lamelles branchiales et absence de mucus altéré.',
                'description_en' => 'Color of gill filaments and absence of discolored mucus.',
                'description_es' => 'Color de las láminas branquiales y ausencia de mucus alterado.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Couleur vive ; absence de mucus',
                        'a' => 'Moins colorées ; traces de mucus clair',
                        'b' => 'En voie de décoloration ; mucus opaque',
                        'non_admis' => 'Jaunâtres ; mucus laiteux',
                    ],
                    [
                        'extra' => 'Bright color; no mucus',
                        'a' => 'Less colored; slight clear mucus',
                        'b' => 'Discoloring; opaque mucus',
                        'non_admis' => 'Yellowish; milky mucus',
                    ],
                    [
                        'extra' => 'Color vivo; sin mucus',
                        'a' => 'Menos coloreadas; ligero mucus claro',
                        'b' => 'Decoloradas; mucus opaco',
                        'non_admis' => 'Amarillentas; mucus lechoso',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'gills_grade',
                'icon' => 'mdi-waves',
                'weight_score' => 1.00,
                'display_order' => 30,
            ],
            [
                'code' => 'eu_abdomen',
                'category' => 'organoleptic',
                'name_fr' => 'Paroi Abdominale (UE 103/76)',
                'name_en' => 'Abdominal Wall (EU 103/76)',
                'name_es' => 'Pared Abdominal (UE 103/76)',
                'description_fr' => 'Translucidité, fermeté et éclat de la cavité abdominale.',
                'description_en' => 'Translucency, luster, and integrity of abdominal wall.',
                'description_es' => 'Translucidez, brillo e integridad de la cavidad abdominal.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Bleutée, translucide, brillante',
                        'a' => 'Légèrement altérée, veloutée',
                        'b' => 'Légèrement opaque',
                        'non_admis' => 'Opaque',
                    ],
                    [
                        'extra' => 'Bluish, translucent, shiny',
                        'a' => 'Slightly altered, velvety',
                        'b' => 'Slightly opaque',
                        'non_admis' => 'Opaque',
                    ],
                    [
                        'extra' => 'Azulada, translúcida, brillante',
                        'a' => 'Ligeramente alterada, aterciopelada',
                        'b' => 'Ligeramente opaca',
                        'non_admis' => 'Opaca',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'abdomen_grade',
                'icon' => 'mdi-stomach',
                'weight_score' => 1.00,
                'display_order' => 40,
            ],
            [
                'code' => 'eu_backbone',
                'category' => 'organoleptic',
                'name_fr' => 'Colonne Vertébrale (UE 103/76)',
                'name_en' => 'Backbone Color (EU 103/76)',
                'name_es' => 'Espina Dorsal (UE 103/76)',
                'description_fr' => 'Coloration le long de la colonne vertébrale après coupe.',
                'description_en' => 'Coloration along the vertebral column.',
                'description_es' => 'Coloración a lo largo de la espina dorsal.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Incolore',
                        'a' => 'Légèrement rosée',
                        'b' => 'Rosée',
                        'non_admis' => 'Rouge / brunâtre',
                    ],
                    [
                        'extra' => 'Colorless',
                        'a' => 'Slightly pink',
                        'b' => 'Pink',
                        'non_admis' => 'Red / brownish',
                    ],
                    [
                        'extra' => 'Incolora',
                        'a' => 'Ligeramente rosada',
                        'b' => 'Rosada',
                        'non_admis' => 'Roja / parduzca',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'backbone_grade',
                'icon' => 'mdi-bone',
                'weight_score' => 1.00,
                'display_order' => 50,
            ],
            [
                'code' => 'eu_organs',
                'category' => 'organoleptic',
                'name_fr' => 'Organes & Sang (UE 103/76)',
                'name_en' => 'Organs & Blood (EU 103/76)',
                'name_es' => 'Órganos y Sangre (UE 103/76)',
                'description_fr' => 'Aspect et coloration des reins, viscères et sang.',
                'description_en' => 'Appearance and color of kidneys, viscera, and blood.',
                'description_es' => 'Aspecto y color de los riñones, vísceras y sangre.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Organes et sang rouge vif',
                        'a' => 'Rouge terne, mat',
                        'b' => 'Rouge pâle / pâle',
                        'non_admis' => 'Organes et sang brunâtres',
                    ],
                    [
                        'extra' => 'Bright red organs and blood',
                        'a' => 'Dull red, matte',
                        'b' => 'Pale red / pale',
                        'non_admis' => 'Brownish organs and blood',
                    ],
                    [
                        'extra' => 'Órganos y sangre rojo vivo',
                        'a' => 'Rojo apagado, mate',
                        'b' => 'Rojo pálido / pálido',
                        'non_admis' => 'Órganos y sangre parduzcos',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'organs_grade',
                'icon' => 'mdi-heart-pulse',
                'weight_score' => 1.00,
                'display_order' => 60,
            ],
            [
                'code' => 'eu_texture',
                'category' => 'organoleptic',
                'name_fr' => 'Texture & Fermeté Chair (UE 103/76)',
                'name_en' => 'Flesh Texture & Firmness (EU 103/76)',
                'name_es' => 'Textura y Firmeza (UE 103/76)',
                'description_fr' => 'Fermeté, élasticité musculaire et adhérence des écailles.',
                'description_en' => 'Muscle firmness, elasticity, and scale adherence.',
                'description_es' => 'Firmeza, elasticidad muscular y adherencia de escamas.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Chair ferme et élastique',
                        'a' => 'Moins élastique',
                        'b' => 'Légèrement molle',
                        'non_admis' => 'Flasque ; écailles se détachent facilement',
                    ],
                    [
                        'extra' => 'Firm, elastic flesh',
                        'a' => 'Less elastic',
                        'b' => 'Slightly soft',
                        'non_admis' => 'Flabby; scales detach easily',
                    ],
                    [
                        'extra' => 'Carne firme y elástica',
                        'a' => 'Menos elástica',
                        'b' => 'Ligeramente blanda',
                        'non_admis' => 'Flácida; escamas se desprenden fácilmente',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'texture_grade',
                'icon' => 'mdi-hand-back-right-outline',
                'weight_score' => 1.25,
                'display_order' => 70,
            ],
            [
                'code' => 'eu_odor',
                'category' => 'organoleptic',
                'name_fr' => 'Odeur Branchiale & Chair (UE 103/76)',
                'name_en' => 'Gill & Flesh Odor (EU 103/76)',
                'name_es' => 'Olor de Branquias y Carne (UE 103/76)',
                'description_fr' => 'Odeur marine fraîche sans note aigre ni ammoniacale.',
                'description_en' => 'Fresh marine/seaweed smell without sour or ammoniac notes.',
                'description_es' => 'Olor marino fresco sin notas agrias ni amoniacales.',
                'input_type' => 'eu_grade',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => $euOptions(
                    [
                        'extra' => 'Odeur d\'algues / marine fraîche',
                        'a' => 'Neutre, sans mauvaise odeur',
                        'b' => 'Légèrement aigre',
                        'non_admis' => 'Odeur putride / acide',
                    ],
                    [
                        'extra' => 'Seaweed / marine smell',
                        'a' => 'Neutral, no bad smell',
                        'b' => 'Slightly sour',
                        'non_admis' => 'Putrid / sour odor',
                    ],
                    [
                        'extra' => 'Olor a algas / marino fresco',
                        'a' => 'Neutro, sin mal olor',
                        'b' => 'Ligeramente agrio',
                        'non_admis' => 'Olor pútrido / agrio',
                    ]
                ),
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'odor_grade',
                'icon' => 'mdi-scent',
                'weight_score' => 1.50,
                'display_order' => 80,
            ],

            // 9-11: Thermal Cold-Chain CCP Parameters
            [
                'code' => 'core_temp_fresh',
                'category' => 'thermal',
                'name_fr' => 'Température à Cœur — Frais / Réfrigéré',
                'name_en' => 'Core Temperature — Fresh / Chilled',
                'name_es' => 'Temperatura Interna — Fresco / Refrigerado',
                'description_fr' => 'Point critique HACCP : température interne du poisson frais sous glace (-1 à 4 °C, optimal 0 à 2.5 °C).',
                'description_en' => 'HACCP CCP: internal temperature of fresh/iced fish (-1 to 4 °C, optimal 0 to 2.5 °C).',
                'description_es' => 'PCC HACCP: temperatura interna del pescado fresco con hielo (-1 a 4 °C, óptimo 0 a 2.5 °C).',
                'input_type' => 'numeric_range',
                'unit' => '°C',
                'min_value' => -1.0000,
                'max_value' => 4.0000,
                'warning_min' => 0.0000,
                'warning_max' => 2.5000,
                'target_value' => 1.0000,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => null,
                'applies_to_modules' => ['production', 'charge'],
                'applies_to_states' => ['fresh', 'chilled'],
                'applies_to_inspection_types' => ['reception', 'pre_freezing', 'recheck'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => true,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'temperature',
                'icon' => 'mdi-thermometer',
                'weight_score' => 2.00,
                'display_order' => 90,
            ],
            [
                'code' => 'core_temp_frozen',
                'category' => 'thermal',
                'name_fr' => 'Température à Cœur — Surgelé',
                'name_en' => 'Core Temperature — Deep Frozen',
                'name_es' => 'Temperatura Interna — Ultracongelado',
                'description_fr' => 'Point critique HACCP : température à cœur des blocs surgelés (optimal -30 à -18 °C, alerte -18 à -15 °C).',
                'description_en' => 'HACCP CCP: core temperature of deep-frozen fish blocks (optimal -30 to -18 °C, warning -18 to -15 °C).',
                'description_es' => 'PCC HACCP: temperatura interna de bloques ultracongelados (óptimo -30 a -18 °C, alerta -18 a -15 °C).',
                'input_type' => 'numeric_range',
                'unit' => '°C',
                'min_value' => -35.0000,
                'max_value' => -15.0000,
                'warning_min' => -30.0000,
                'warning_max' => -18.0000,
                'target_value' => -20.0000,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => null,
                'applies_to_modules' => ['production', 'charge', 'shipping'],
                'applies_to_states' => ['frozen'],
                'applies_to_inspection_types' => ['post_freezing', 'recheck', 'export_release'],
                'is_active' => true,
                'is_required' => true,
                'is_critical' => true,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => 'temperature',
                'icon' => 'mdi-snowflake-thermometer',
                'weight_score' => 2.00,
                'display_order' => 100,
            ],
            [
                'code' => 'truck_temp',
                'category' => 'thermal',
                'name_fr' => 'Température Camion / Conteneur Frigorifique',
                'name_en' => 'Reefer Truck / Container Temperature',
                'name_es' => 'Temperatura Camión / Contenedor Frigorífico',
                'description_fr' => 'Température ambiante de la caisse frigorifique avant chargement ou à réception.',
                'description_en' => 'Ambient temperature inside refrigerated truck/container at reception or pre-loading.',
                'description_es' => 'Temperatura ambiente del camión/contenedor frigorífico en recepción o precarga.',
                'input_type' => 'numeric_range',
                'unit' => '°C',
                'min_value' => -35.0000,
                'max_value' => -15.0000,
                'warning_min' => -30.0000,
                'warning_max' => -18.0000,
                'target_value' => -20.0000,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => null,
                'applies_to_modules' => ['charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => ['reception', 'export_release'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => true,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-truck-snowflake',
                'weight_score' => 1.50,
                'display_order' => 110,
            ],

            // 12-13: Physicochemical Parameters
            [
                'code' => 'glazing_percent',
                'category' => 'physicochemical',
                'name_fr' => 'Taux de Glaçage (Glazing %)',
                'name_en' => 'Ice Glazing Rate (%)',
                'name_es' => 'Porcentaje de Glaseado (%)',
                'description_fr' => 'Pourcentage de pellicule de glace protectrice sur produit surgelé (optimal 2 à 8 %, max 12 %).',
                'description_en' => 'Protective ice glaze percentage on frozen fish (optimal 2–8%, max 12%).',
                'description_es' => 'Porcentaje de glaseado protector en pescado congelado (óptimo 2–8%, máx. 12%).',
                'input_type' => 'numeric_range',
                'unit' => '%',
                'min_value' => 0.0000,
                'max_value' => 12.0000,
                'warning_min' => 2.0000,
                'warning_max' => 8.0000,
                'target_value' => 5.0000,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => null,
                'applies_to_modules' => ['production', 'shipping'],
                'applies_to_states' => ['frozen'],
                'applies_to_inspection_types' => ['post_freezing', 'export_release'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-water-percent',
                'weight_score' => 1.00,
                'display_order' => 120,
            ],
            [
                'code' => 'histamine_ppm',
                'category' => 'physicochemical',
                'name_fr' => 'Taux d\'Histamine (CE 2073/2005)',
                'name_en' => 'Histamine Level (EC 2073/2005)',
                'name_es' => 'Nivel de Histamina (CE 2073/2005)',
                'description_fr' => 'Point critique HACCP pour espèces scombroïdes : limite réglementaire 100 ppm, seuil d\'alerte 50 ppm.',
                'description_en' => 'HACCP CCP for scombroid species: regulatory limit 100 ppm, warning threshold 50 ppm.',
                'description_es' => 'PCC HACCP para especies escómbridas: límite reglamentario 100 ppm, alerta 50 ppm.',
                'input_type' => 'numeric_range',
                'unit' => 'ppm',
                'min_value' => 0.0000,
                'max_value' => 100.0000,
                'warning_min' => null,
                'warning_max' => 50.0000,
                'target_value' => 10.0000,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => null,
                'options' => null,
                'applies_to_modules' => ['production', 'charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => ['reception', 'post_freezing', 'export_release'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => true,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-flask-outline',
                'weight_score' => 2.00,
                'display_order' => 130,
            ],

            // 14-17: Hygiene, Packaging & Logistics Traceability
            [
                'code' => 'packaging_integrity',
                'category' => 'hygiene_packaging',
                'name_fr' => 'Intégrité Emballage & Cartons',
                'name_en' => 'Packaging & Carton Integrity',
                'name_es' => 'Integridad de Envases y Cartones',
                'description_fr' => 'Cartons propres, secs, non écrasés, films polyéthylène alimentaires intacts.',
                'description_en' => 'Clean, dry, undamaged cartons and intact food-grade polyethylene liners.',
                'description_es' => 'Cartones limpios, secos, sin daños y bolsas alimentarias intactas.',
                'input_type' => 'boolean',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => true,
                'options' => null,
                'applies_to_modules' => ['production', 'charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => null,
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-package-variant-closed-check',
                'weight_score' => 1.00,
                'display_order' => 140,
            ],
            [
                'code' => 'labeling_traceability',
                'category' => 'logistics_traceability',
                'name_fr' => 'Étiquetage & Traçabilité Lot (ONSSA)',
                'name_en' => 'Labeling & Lot Traceability',
                'name_es' => 'Etiquetado y Trazabilidad de Lote',
                'description_fr' => 'Présence du N° de lot, espèce, zone FAO, date de production/DLC et agrément sanitaire.',
                'description_en' => 'Presence of lot number, species, FAO zone, production/expiry date, and sanitary approval mark.',
                'description_es' => 'Presencia de lote, especie, zona FAO, fecha de producción/caducidad y registro sanitario.',
                'input_type' => 'boolean',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => true,
                'options' => null,
                'applies_to_modules' => ['production', 'charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => null,
                'is_active' => true,
                'is_required' => true,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-barcode-scan',
                'weight_score' => 1.00,
                'display_order' => 150,
            ],
            [
                'code' => 'foreign_matter_free',
                'category' => 'hygiene_packaging',
                'name_fr' => 'Absence de Corps Étrangers / Parasites',
                'name_en' => 'Free of Foreign Matter & Parasites',
                'name_es' => 'Ausencia de Cuerpos Extraños y Parásitos',
                'description_fr' => 'Point critique HACCP : absence totale de métal, plastique, verre, hydrocarbures ou parasites visibles.',
                'description_en' => 'HACCP CCP: complete absence of metal, plastic, glass, fuel odor, or visible parasites.',
                'description_es' => 'PCC HACCP: ausencia total de metal, plástico, vidrio, hidrocarburos o parásitos visibles.',
                'input_type' => 'boolean',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => true,
                'options' => null,
                'applies_to_modules' => ['production', 'charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => null,
                'is_active' => true,
                'is_required' => true,
                'is_critical' => true,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-shield-check-outline',
                'weight_score' => 2.00,
                'display_order' => 160,
            ],
            [
                'code' => 'cold_chain_seal',
                'category' => 'logistics_traceability',
                'name_fr' => 'Scellé & Enregistreur Chaîne du Froid',
                'name_en' => 'Cold-Chain Seal & Thermograph Check',
                'name_es' => 'Precinto y Termógrafo Cadena de Frío',
                'description_fr' => 'Intégrité du plomb/scellé camion ou conteneur et conformité du relevé thermographe.',
                'description_en' => 'Integrity of truck/container security seal and verified thermograph data logger.',
                'description_es' => 'Integridad del precinto de camión/contenedor y registro de termógrafo conforme.',
                'input_type' => 'boolean',
                'unit' => null,
                'min_value' => null,
                'max_value' => null,
                'warning_min' => null,
                'warning_max' => null,
                'target_value' => null,
                'scale_min' => null,
                'scale_max' => null,
                'expected_boolean' => true,
                'options' => null,
                'applies_to_modules' => ['charge', 'shipping'],
                'applies_to_states' => ['fresh', 'chilled', 'frozen'],
                'applies_to_inspection_types' => ['reception', 'export_release'],
                'is_active' => true,
                'is_required' => false,
                'is_critical' => false,
                'is_system' => true,
                'show_on_certificate' => true,
                'legacy_column' => null,
                'icon' => 'mdi-lock-check-outline',
                'weight_score' => 1.00,
                'display_order' => 170,
            ],
        ];

        $paramIdByCode = [];
        foreach ($parameters as $param) {
            $existing = DB::table('quality_parameters')->where('code', $param['code'])->first();
            $record = [
                'category' => $param['category'],
                'name_fr' => $param['name_fr'],
                'name_en' => $param['name_en'],
                'name_es' => $param['name_es'],
                'description_fr' => $param['description_fr'],
                'description_en' => $param['description_en'],
                'description_es' => $param['description_es'],
                'input_type' => $param['input_type'],
                'unit' => $param['unit'],
                'min_value' => $param['min_value'],
                'max_value' => $param['max_value'],
                'warning_min' => $param['warning_min'],
                'warning_max' => $param['warning_max'],
                'target_value' => $param['target_value'],
                'scale_min' => $param['scale_min'],
                'scale_max' => $param['scale_max'],
                'expected_boolean' => $param['expected_boolean'],
                'options' => $param['options'] !== null ? json_encode($param['options']) : null,
                'applies_to_modules' => json_encode($param['applies_to_modules']),
                'applies_to_states' => json_encode($param['applies_to_states']),
                'applies_to_inspection_types' => $param['applies_to_inspection_types'] !== null ? json_encode($param['applies_to_inspection_types']) : null,
                'is_active' => $param['is_active'],
                'is_required' => $param['is_required'],
                'is_critical' => $param['is_critical'],
                'is_system' => $param['is_system'],
                'show_on_certificate' => $param['show_on_certificate'],
                'legacy_column' => $param['legacy_column'],
                'icon' => $param['icon'],
                'weight_score' => $param['weight_score'],
                'display_order' => $param['display_order'],
                'updated_at' => $now,
            ];

            if ($existing) {
                $paramIdByCode[$param['code']] = (int) $existing->id;
            } else {
                $record['code'] = $param['code'];
                $record['created_at'] = $now;
                $paramIdByCode[$param['code']] = (int) DB::table('quality_parameters')->insertGetId($record);
            }
        }

        $resolveIds = static function (array $codes) use ($paramIdByCode): array {
            $ids = [];
            foreach ($codes as $code) {
                if (isset($paramIdByCode[$code])) {
                    $ids[] = $paramIdByCode[$code];
                }
            }
            return $ids;
        };

        $templates = [
            [
                'code' => 'fresh_reception_eu',
                'name_fr' => 'Réception Poisson Frais (UE 103/76)',
                'name_en' => 'Fresh Fish Reception (EU 103/76)',
                'name_es' => 'Recepción Pescado Fresco (UE 103/76)',
                'description_fr' => 'Contrôle organoleptique complet UE 103/76 + température à cœur frais + hygiène & traçabilité.',
                'description_en' => 'Full EU 103/76 organoleptic evaluation + fresh core temperature + hygiene & traceability.',
                'description_es' => 'Evaluación organoléptica completa UE 103/76 + temperatura interna fresco + higiene y trazabilidad.',
                'source_module' => 'charge',
                'storage_type' => 'fresh',
                'default_inspection_type' => 'reception',
                'parameter_ids' => $resolveIds([
                    'eu_skin', 'eu_eyes', 'eu_gills', 'eu_abdomen',
                    'eu_backbone', 'eu_organs', 'eu_texture', 'eu_odor',
                    'core_temp_fresh', 'packaging_integrity', 'labeling_traceability', 'foreign_matter_free',
                ]),
                'is_default' => true,
                'is_active' => true,
                'is_system' => true,
                'display_order' => 10,
            ],
            [
                'code' => 'frozen_post_production',
                'name_fr' => 'Contrôle Surgelé Post-Production',
                'name_en' => 'Frozen Post-Production Check',
                'name_es' => 'Control Ultracongelado Post-Producción',
                'description_fr' => 'Température cœur surgelé, taux de glaçage, histamine, emballage, étiquetage et corps étrangers.',
                'description_en' => 'Deep-frozen core temp, glazing rate, histamine, packaging, labeling, and foreign matter check.',
                'description_es' => 'Temperatura interna congelado, glaseado, histamina, envasado, etiquetado y cuerpos extraños.',
                'source_module' => 'production',
                'storage_type' => 'frozen',
                'default_inspection_type' => 'post_freezing',
                'parameter_ids' => $resolveIds([
                    'core_temp_frozen', 'glazing_percent', 'histamine_ppm',
                    'packaging_integrity', 'labeling_traceability', 'foreign_matter_free',
                ]),
                'is_default' => true,
                'is_active' => true,
                'is_system' => true,
                'display_order' => 20,
            ],
            [
                'code' => 'export_pre_loading',
                'name_fr' => 'Libération Expédition / Export Conteneur',
                'name_en' => 'Export / Shipping Pre-Loading Release',
                'name_es' => 'Liberación Expedición / Exportación',
                'description_fr' => 'Contrôle avant chargement : cœur surgelé, température camion, glaçage, scellé froid et conformité colis.',
                'description_en' => 'Pre-loading verification: frozen core temp, reefer temp, glazing, cold-chain seal, and carton compliance.',
                'description_es' => 'Control precarga: temperatura interna, camión frigorífico, glaseado, precinto frío y conformidad de bultos.',
                'source_module' => 'shipping',
                'storage_type' => 'frozen',
                'default_inspection_type' => 'export_release',
                'parameter_ids' => $resolveIds([
                    'core_temp_frozen', 'truck_temp', 'glazing_percent',
                    'packaging_integrity', 'labeling_traceability', 'foreign_matter_free', 'cold_chain_seal',
                ]),
                'is_default' => true,
                'is_active' => true,
                'is_system' => true,
                'display_order' => 30,
            ],
        ];

        foreach ($templates as $tpl) {
            $exists = DB::table('quality_templates')->where('code', $tpl['code'])->exists();
            if (!$exists) {
                DB::table('quality_templates')->insert([
                    'code' => $tpl['code'],
                    'name_fr' => $tpl['name_fr'],
                    'name_en' => $tpl['name_en'],
                    'name_es' => $tpl['name_es'],
                    'description_fr' => $tpl['description_fr'],
                    'description_en' => $tpl['description_en'],
                    'description_es' => $tpl['description_es'],
                    'source_module' => $tpl['source_module'],
                    'storage_type' => $tpl['storage_type'],
                    'default_inspection_type' => $tpl['default_inspection_type'],
                    'parameter_ids' => json_encode($tpl['parameter_ids']),
                    'is_default' => $tpl['is_default'],
                    'is_active' => $tpl['is_active'],
                    'is_system' => $tpl['is_system'],
                    'display_order' => $tpl['display_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Seed singleton quality_settings (id = 1)
        if (!DB::table('quality_settings')->where('id', 1)->exists()) {
            DB::table('quality_settings')->insert([
                'id' => 1,
                'enable_qc_on_productions' => true,
                'enable_qc_on_charges' => true,
                'enable_qc_on_shippings' => true,
                'auto_evaluate_decision' => true,
                'evaluation_mode' => 'strict_worst',
                'auto_reject_on_critical_fail' => true,
                'auto_reject_on_non_admis' => true,
                'auto_reinspection_on_warning' => false,
                'allow_manual_decision_override' => true,
                'min_pass_score_percent' => 80.00,
                'min_warning_score_percent' => 60.00,
                'fresh_temp_min' => -1.00,
                'fresh_temp_max' => 4.00,
                'frozen_temp_min' => -30.00,
                'frozen_temp_max' => -18.00,
                'require_inspector_signoff' => true,
                'require_supervisor_approval' => false,
                'require_corrective_action_on_fail' => true,
                'lock_production_on_approved_qc' => true,
                'reference_prefix' => 'QC',
                'sanitary_approval_number' => null,
                'regulatory_standard_label' => 'EU Reg. 103/76 & HACCP Cold-Chain',
                'certificate_header_note_fr' => 'Certificat officiel de contrôle qualité interne — Conforme HACCP & Règlement (CE) n° 103/76.',
                'certificate_header_note_en' => 'Official internal quality control certificate — Compliant with HACCP & Regulation (EC) No. 103/76.',
                'certificate_header_note_es' => 'Certificado oficial de control de calidad interno — Conforme HACCP y Reglamento (CE) n.º 103/76.',
                'certificate_footer_note_fr' => 'Document contrôlé et archivé dans le système qualité. Toute non-conformité critique entraîne l\'isolement immédiat du lot.',
                'certificate_footer_note_en' => 'Controlled quality document. Any critical non-conformity triggers immediate lot quarantine.',
                'certificate_footer_note_es' => 'Documento de calidad controlado. Toda no conformidad crítica conlleva el aislamiento inmediato del lote.',
                'show_signature_blocks' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
