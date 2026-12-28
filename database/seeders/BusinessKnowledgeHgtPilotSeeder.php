<?php

namespace Database\Seeders;

use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleAlias;
use App\Models\AiBusinessRuleTest;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard;
use App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Idempotent pilot seeder for the owner-approved PRODUCTION_HGT_YIELD rule (Draft v1)
 * and its 5 exact isolated test fixtures.
 *
 * Never auto-approves the rule: leaves Draft v1 strictly in `draft` status until
 * an authorized human submits and a separate authorized approver approves it.
 */
class BusinessKnowledgeHgtPilotSeeder extends Seeder
{
    public const RULE_CODE = 'PRODUCTION_HGT_YIELD';

    /**
     * Exact owner-specified HGT rule definition matching Owner's 9 Approved Decisions.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => self::RULE_CODE,
            'category' => AiBusinessRule::CATEGORY_PRODUCTION_YIELD,
            'scope' => AiBusinessRule::SCOPE_PRODUCTION,
            'rule_type' => AiBusinessRule::TYPE_FORMULA,
            'name_en' => 'HGT Production Yield (%)',
            'name_fr' => 'Rendement Production HGT (%)',
            'name_es' => 'Rendimiento de Producción HGT (%)',
            'name_ar' => 'نسبة مردودية إنتاج HGT (%)',
            'description_en' => 'Official HGT production yield percentage: (HGT fish production weight + exact HGT guano production weight) divided by production HGT fish charge weight × 100. Anchored independently on productions.date and charges.date, excluding soft-deleted transactions.',
            'description_fr' => 'Rendement officiel de production HGT (%) : (poids de production poisson HGT + poids de production guano exact HGT) divisé par le poids des réceptions/charges poisson HGT de production × 100. Ancrage indépendant sur productions.date et charges.date, hors enregistrements supprimés.',
            'description_es' => 'Rendimiento oficial de producción HGT (%): (peso de producción pescado HGT + peso de producción guano exacto HGT) dividido por el peso de cargas/recepciones pescado HGT de producción × 100. Anclaje independiente en productions.date y charges.date, excluyendo registros eliminados.',
            'formula_human_en' => '(HGT Fish Production Weight + HGT Guano Production Weight) / HGT Production Charge Weight × 100',
            'formula_human_fr' => '(Poids Production Poisson HGT + Poids Production Guano HGT) / Poids Réception Production HGT × 100',
            'formula_human_es' => '(Peso Producción Pescado HGT + Peso Producción Guano HGT) / Peso Carga Producción HGT × 100',
            'unit' => '%',
            'precision' => 2,
            'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
            'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
            'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
            'allowed_filters' => [
                'date_from',
                'date_to',
                'fish_type_id',
                'guano_type_id',
                'supplier_id',
                'warehouse_id',
            ],
            'variables' => [
                [
                    'name' => 'hgt_fish_production_weight',
                    'label_en' => 'HGT Fish Production Weight',
                    'label_fr' => 'Poids Production Poisson HGT',
                    'label_es' => 'Peso Producción Pescado HGT',
                    'label_ar' => 'وزن إنتاج السمك HGT',
                    'source_key' => 'production_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                        ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                    ],
                ],
                [
                    'name' => 'hgt_guano_production_weight',
                    'label_en' => 'HGT Guano Production Weight',
                    'label_fr' => 'Poids Production Guano HGT',
                    'label_es' => 'Peso Producción Guano HGT',
                    'label_ar' => 'وزن إنتاج الغوانو HGT',
                    'source_key' => 'production_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                        ['field' => 'guano_type_name', 'op' => 'eq_ci', 'value' => 'hgt'],
                    ],
                ],
                [
                    'name' => 'hgt_charge_weight',
                    'label_en' => 'HGT Production Charge Weight',
                    'label_fr' => 'Poids Charge Production HGT',
                    'label_es' => 'Peso Carga Producción HGT',
                    'label_ar' => 'وزن شحنة الإنتاج HGT',
                    'source_key' => 'charge_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                        ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                        ['field' => 'charge_is_production', 'op' => '=', 'value' => true],
                    ],
                ],
            ],
            'formula_ast' => [
                'type' => 'percentage',
                'numerator' => [
                    'type' => 'binary',
                    'op' => 'ADD',
                    'left' => [
                        'type' => 'variable',
                        'name' => 'hgt_fish_production_weight',
                    ],
                    'right' => [
                        'type' => 'variable',
                        'name' => 'hgt_guano_production_weight',
                    ],
                ],
                'denominator' => [
                    'type' => 'variable',
                    'name' => 'hgt_charge_weight',
                ],
            ],
            'keywords' => [
                'HGT',
                'HGT yield',
                'HGT production yield',
                'rendement HGT',
                'rendement production HGT',
                'rendimiento HGT',
                'rendimiento de produccion HGT',
                'نسبة HGT',
                'مردودية HGT',
                'مردودية إنتاج HGT',
                'rendement dial HGT',
                'nisbat HGT',
                'chhal khraj HGT',
                'taux HGT',
                'guano HGT',
            ],
            'aliases' => [
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'HGT yield', 'is_primary' => true],
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'HGT production yield', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'HGT yield percentage', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'rendement HGT', 'is_primary' => true],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'rendement production HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'taux de rendement HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_ES, 'alias' => 'rendimiento HGT', 'is_primary' => true],
                ['locale' => AiBusinessRuleAlias::LOCALE_ES, 'alias' => 'rendimiento de producción HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_AR, 'alias' => 'نسبة HGT', 'is_primary' => true],
                ['locale' => AiBusinessRuleAlias::LOCALE_AR, 'alias' => 'مردودية HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_AR, 'alias' => 'نسبة مردودية إنتاج HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'rendement dial HGT', 'is_primary' => true],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'nisbat HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'chhal khraj HGT', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'chhal ta3t HGT', 'is_primary' => false],
            ],
            'tests' => [
                [
                    'name' => '600 + 100 / 1000 = 70%',
                    'description' => 'Standard HGT yield with both fish production and guano HGT production.',
                    'mock_inputs' => [
                        'hgt_fish_production_weight' => 600,
                        'hgt_guano_production_weight' => 100,
                        'hgt_charge_weight' => 1000,
                    ],
                    'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
                    'expected_value' => 70.0,
                    'tolerance' => 0.0001,
                ],
                [
                    'name' => '700 + 0 / 1000 = 70%',
                    'description' => 'HGT yield with zero guano HGT component.',
                    'mock_inputs' => [
                        'hgt_fish_production_weight' => 700,
                        'hgt_guano_production_weight' => 0,
                        'hgt_charge_weight' => 1000,
                    ],
                    'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
                    'expected_value' => 70.0,
                    'tolerance' => 0.0001,
                ],
                [
                    'name' => '0 + 300 / 1000 = 30%',
                    'description' => 'HGT yield with zero fish production and non-zero guano HGT component.',
                    'mock_inputs' => [
                        'hgt_fish_production_weight' => 0,
                        'hgt_guano_production_weight' => 300,
                        'hgt_charge_weight' => 1000,
                    ],
                    'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
                    'expected_value' => 30.0,
                    'tolerance' => 0.0001,
                ],
                [
                    'name' => 'denom 0 = cannot calculate',
                    'description' => 'Zero charge denominator must return cannot_calculate under zero_denominator_policy.',
                    'mock_inputs' => [
                        'hgt_fish_production_weight' => 500,
                        'hgt_guano_production_weight' => 100,
                        'hgt_charge_weight' => 0,
                    ],
                    'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_CANNOT_CALCULATE,
                    'expected_value' => null,
                    'tolerance' => 0.0001,
                ],
                [
                    'name' => '0 + 0 / 1000 = 0%',
                    'description' => 'Zero numerator with positive charge denominator yields 0.00%.',
                    'mock_inputs' => [
                        'hgt_fish_production_weight' => 0,
                        'hgt_guano_production_weight' => 0,
                        'hgt_charge_weight' => 1000,
                    ],
                    'expected_status' => AiBusinessRuleTest::EXPECTED_STATUS_OK,
                    'expected_value' => 0.0,
                    'tolerance' => 0.0001,
                ],
            ],
            'change_reason' => 'Initial owner-approved HGT Pilot Draft v1 seed (9 approved domain decisions).',
        ];
    }

    /**
     * Stage 7 operational revision (Draft v2): aligned with live factory data where
     * fresh production receptions (is_production=1) are whole fresh fish linked via
     * productions.charge_id to pure-HGT batches, and HGT by-product guano is recorded
     * under Guano Entier (Guano HGT is unused).
     *
     * @return array<string, mixed>
     */
    public static function revisedDefinitionV2(): array
    {
        $v1 = self::definition();

        return [
            'code' => self::RULE_CODE,
            'category' => $v1['category'],
            'scope' => $v1['scope'],
            'rule_type' => $v1['rule_type'],
            'name_en' => 'HGT Production Yield (%)',
            'name_fr' => 'Rendement Production HGT (%)',
            'name_es' => 'Rendimiento de Producción HGT (%)',
            'name_ar' => 'نسبة مردودية إنتاج HGT (%)',
            'description_en' => 'Stage 7 operational HGT production yield percentage: (Pure-HGT fish production weight + Guano Entier weight on pure-HGT batches) divided by fresh production reception/charge fish weight linked via productions.charge_id to pure-HGT batches × 100. Anchored independently on productions.date and charges.date, excluding soft-deleted transactions.',
            'description_fr' => 'Rendement opérationnel de production HGT (%) — Révision Étape 7 : (poids de production poisson HGT sur lots HGT purs + poids de production Guano Entier sur lots HGT purs) divisé par le poids des réceptions/charges de poisson frais de production (is_production=1) liées via productions.charge_id à des lots HGT purs × 100. Ancrage indépendant sur productions.date et charges.date, hors enregistrements supprimés.',
            'description_es' => 'Rendimiento operativo de producción HGT (%) — Revisión Etapa 7: (peso de producción pescado HGT en lotes HGT puros + peso de producción Guano Entier en lotes HGT puros) dividido por el peso de cargas/recepciones de pescado fresco de producción (is_production=1) vinculadas mediante productions.charge_id a lotes HGT puros × 100. Anclaje independiente en productions.date y charges.date, excluyendo registros eliminados.',
            'formula_human_en' => '(Pure-HGT Fish Production Weight + Pure-HGT Guano Entier Weight) / Fresh Production Charge Weight (Linked to Pure-HGT Batch) × 100',
            'formula_human_fr' => '(Poids Production Poisson HGT Pur + Poids Guano Entier sur Lot HGT Pur) / Poids Réception Frais Production (Liée à un Lot HGT Pur) × 100',
            'formula_human_es' => '(Peso Producción Pescado HGT Puro + Peso Guano Entier en Lote HGT Puro) / Peso Carga Fresca Producción (Vinculada a Lote HGT Puro) × 100',
            'unit' => '%',
            'precision' => 2,
            'rounding_mode' => AiBusinessRuleVersion::ROUND_HALF_UP,
            'zero_denominator_policy' => AiBusinessRuleVersion::ZERO_DENOM_CANNOT_CALCULATE,
            'null_policy' => AiBusinessRuleVersion::NULL_EXPLICIT_WARNING,
            'allowed_filters' => [
                'date_from',
                'date_to',
                'fish_type_id',
                'guano_type_id',
                'supplier_id',
                'warehouse_id',
            ],
            'variables' => [
                [
                    'name' => 'hgt_fish_production_weight',
                    'label_en' => 'Pure-HGT Fish Production Weight',
                    'label_fr' => 'Poids Production Poisson HGT Pur',
                    'label_es' => 'Peso Producción Pescado HGT Puro',
                    'label_ar' => 'وزن إنتاج السمك HGT الصافي',
                    'source_key' => 'production_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                        ['field' => 'fish_process_type_name', 'op' => 'eq_ci', 'value' => 'HGT'],
                        ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                    ],
                ],
                [
                    'name' => 'hgt_guano_production_weight',
                    'label_en' => 'Pure-HGT Guano Entier Weight',
                    'label_fr' => 'Poids Production Guano Entier (Lots HGT Purs)',
                    'label_es' => 'Peso Producción Guano Entier (Lotes HGT Puros)',
                    'label_ar' => 'وزن إنتاج غوانو كامل (دفعات HGT الصافية)',
                    'source_key' => 'production_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'GuanoType'],
                        ['field' => 'guano_type_name', 'op' => 'eq_ci', 'value' => 'Guano Entier'],
                        ['field' => 'production_only_hgt_fish', 'op' => '=', 'value' => true],
                    ],
                ],
                [
                    'name' => 'hgt_charge_weight',
                    'label_en' => 'Fresh Production Charge Weight (Linked to Pure-HGT Batch)',
                    'label_fr' => 'Poids Réception Frais Production (Liée à Lot HGT Pur)',
                    'label_es' => 'Peso Carga Fresca Producción (Vinculada a Lote HGT Puro)',
                    'label_ar' => 'وزن شحنة السمك الطازج للإنتاج (المرتبطة بدفعة HGT الصافية)',
                    'source_key' => 'charge_details',
                    'aggregate' => 'SUM',
                    'field' => 'weight',
                    'filters' => [
                        ['field' => 'stockable_type', 'op' => '=', 'value' => 'FishType'],
                        ['field' => 'fish_type_type', 'op' => '=', 'value' => 'fresh'],
                        ['field' => 'charge_is_production', 'op' => '=', 'value' => true],
                        ['field' => 'linked_to_pure_hgt_production', 'op' => '=', 'value' => true],
                    ],
                ],
            ],
            'formula_ast' => $v1['formula_ast'],
            'keywords' => array_values(array_unique(array_merge($v1['keywords'], [
                'pure HGT yield',
                'rendement HGT pur',
                'rendimiento HGT puro',
                'Guano Entier',
                'guano entier HGT',
                'linked HGT batch',
            ]))),
            'aliases' => array_merge($v1['aliases'], [
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'pure HGT yield', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'rendement HGT pur', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_ES, 'alias' => 'rendimiento HGT puro', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_AR, 'alias' => 'مردودية HGT الصافية', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'rendement HGT safi', 'is_primary' => false],
            ]),
            'tests' => $v1['tests'],
            'change_reason' => 'Stage 7 operational revision (Draft v2): aligned with live factory data where fresh production receptions (is_production=1) are whole fresh fish linked via productions.charge_id to pure-HGT batches, and HGT by-product guano is recorded under Guano Entier (Guano HGT is unused).',
        ];
    }

    /**
     * Stage 7 matched-scope operational revision (Draft v3): branches from Draft v2 and adds
     * the linked eligible charge numerator constraint (`productions.charge_id IS NOT NULL` +
     * linked to a non-deleted `is_production=1` fresh-fish charge) to BOTH numerator variables
     * (`hgt_fish_production_weight` and `hgt_guano_production_weight`), ensuring numerator and
     * denominator evaluate the exact same matched charge-linked pure-HGT production batches.
     *
     * @return array<string, mixed>
     */
    public static function revisedDefinitionV3(): array
    {
        $v2 = self::revisedDefinitionV2();

        $fishVar = $v2['variables'][0];
        $fishVar['label_en'] = 'Pure-HGT Fish Production Weight (Linked to Eligible Charge)';
        $fishVar['label_fr'] = 'Poids Production Poisson HGT Pur (Liée à Charge Éligible)';
        $fishVar['label_es'] = 'Peso Producción Pescado HGT Puro (Vinculada a Carga Elegible)';
        $fishVar['label_ar'] = 'وزن إنتاج السمك HGT الصافي (المرتبط بشحنة مؤهلة)';
        $fishVar['filters'][] = [
            'field' => 'production_linked_to_eligible_hgt_charge',
            'op' => '=',
            'value' => true,
        ];

        $guanoVar = $v2['variables'][1];
        $guanoVar['label_en'] = 'Pure-HGT Guano Entier Weight (Linked to Eligible Charge)';
        $guanoVar['label_fr'] = 'Poids Production Guano Entier (Lots HGT Purs Liés à Charge Éligible)';
        $guanoVar['label_es'] = 'Peso Producción Guano Entier (Lotes HGT Puros Vinculados a Carga Elegible)';
        $guanoVar['label_ar'] = 'وزن إنتاج غوانو كامل (دفعات HGT الصافية المرتبطة بشحنة مؤهلة)';
        $guanoVar['filters'][] = [
            'field' => 'production_linked_to_eligible_hgt_charge',
            'op' => '=',
            'value' => true,
        ];

        $chargeVar = $v2['variables'][2];

        return [
            'code' => self::RULE_CODE,
            'category' => $v2['category'],
            'scope' => $v2['scope'],
            'rule_type' => $v2['rule_type'],
            'name_en' => $v2['name_en'],
            'name_fr' => $v2['name_fr'],
            'name_es' => $v2['name_es'],
            'name_ar' => $v2['name_ar'],
            'description_en' => 'Stage 7 matched-scope operational HGT production yield percentage (Draft v3): (Pure-HGT fish production weight + Guano Entier weight on pure-HGT batches linked via productions.charge_id to an eligible fresh is_production=1 charge) divided by fresh production reception/charge fish weight linked via productions.charge_id to pure-HGT batches × 100. Anchored independently on productions.date and charges.date, excluding soft-deleted transactions.',
            'description_fr' => 'Rendement opérationnel de production HGT (%) à périmètre aligné — Révision Étape 7 (Brouillon v3) : (poids de production poisson HGT sur lots HGT purs liés via productions.charge_id à une réception frais is_production=1 éligible + poids de production Guano Entier sur ces mêmes lots) divisé par le poids des réceptions/charges de poisson frais de production (is_production=1) liées via productions.charge_id à des lots HGT purs × 100. Ancrage indépendant sur productions.date et charges.date, hors enregistrements supprimés.',
            'description_es' => 'Rendimiento operativo de producción HGT (%) de alcance emparejado — Revisión Etapa 7 (Borrador v3): (peso de producción pescado HGT en lotes HGT puros vinculados mediante productions.charge_id a una carga fresca elegible is_production=1 + peso de producción Guano Entier en esos mismos lotes) dividido por el peso de cargas/recepciones de pescado fresco de producción (is_production=1) vinculadas mediante productions.charge_id a lotes HGT puros × 100. Anclaje independiente en productions.date y charges.date, excluyendo registros eliminados.',
            'formula_human_en' => '(Pure-HGT Fish Production Weight [Linked Eligible Charge] + Pure-HGT Guano Entier Weight [Linked Eligible Charge]) / Fresh Production Charge Weight (Linked to Pure-HGT Batch) × 100',
            'formula_human_fr' => '(Poids Production Poisson HGT Pur [Lié à Charge Éligible] + Poids Guano Entier sur Lot HGT Pur [Lié à Charge Éligible]) / Poids Réception Frais Production (Liée à Lot HGT Pur) × 100',
            'formula_human_es' => '(Peso Producción Pescado HGT Puro [Vinculado a Carga Elegible] + Peso Guano Entier en Lote HGT Puro [Vinculado a Carga Elegible]) / Peso Carga Fresca Producción (Vinculada a Lote HGT Puro) × 100',
            'unit' => $v2['unit'],
            'precision' => $v2['precision'],
            'rounding_mode' => $v2['rounding_mode'],
            'zero_denominator_policy' => $v2['zero_denominator_policy'],
            'null_policy' => $v2['null_policy'],
            'allowed_filters' => $v2['allowed_filters'],
            'variables' => [$fishVar, $guanoVar, $chargeVar],
            'formula_ast' => $v2['formula_ast'],
            'keywords' => array_values(array_unique(array_merge($v2['keywords'], [
                'linked eligible charge',
                'matched scope HGT yield',
                'v3',
                'charge éligible liée',
                'carga elegible vinculada',
                'شحنة مؤهلة مرتبطة',
            ]))),
            'aliases' => array_merge($v2['aliases'], [
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'linked eligible charge HGT yield', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_EN, 'alias' => 'HGT yield v3', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'rendement HGT charge éligible liée', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_FR, 'alias' => 'rendement HGT v3', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_ES, 'alias' => 'rendimiento HGT carga elegible vinculada', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_ES, 'alias' => 'rendimiento HGT v3', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_AR, 'alias' => 'مردودية HGT المرتبطة بشحنة مؤهلة', 'is_primary' => false],
                ['locale' => AiBusinessRuleAlias::LOCALE_DARIJA, 'alias' => 'rendement HGT b charge marbouta', 'is_primary' => false],
            ]),
            'tests' => $v2['tests'],
            'change_reason' => 'Stage 7 matched-scope operational revision (Draft v3): restricts numerator (both pure-HGT fish production and Guano Entier) to productions linked via productions.charge_id to an eligible non-deleted fresh production charge (is_production=1, FishType fresh), eliminating unlinked-production numerator inflation.',
        ];
    }

    /**
     * Idempotently seed PRODUCTION_HGT_YIELD as Draft v1 (never auto-approves).
     */
    public function seedDraft(User $creator): AiBusinessRule
    {
        $existing = AiBusinessRule::withTrashed()
            ->with(['versions.aliases', 'versions.tests', 'activeVersion'])
            ->whereRaw('LOWER(code) = ?', [mb_strtolower(self::RULE_CODE, 'UTF-8')])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var BusinessKnowledgeRuleService $ruleService */
        $ruleService = app(BusinessKnowledgeRuleService::class);

        return $ruleService->createDraft($creator, self::definition());
    }

    /**
     * Idempotently branch Draft v2 from PRODUCTION_HGT_YIELD (creating Draft v1 first if missing).
     * Keeps Draft v2 strictly in `draft` status awaiting separate owner approval — NEVER auto-approves.
     */
    public function seedRevisedDraftV2(User $creator): AiBusinessRuleVersion
    {
        $rule = $this->seedDraft($creator);
        $rule->loadMissing(['versions.aliases', 'versions.tests', 'activeVersion']);

        $existingV2 = $rule->versions()
            ->with(['aliases', 'tests', 'rule'])
            ->where('version_number', '>=', 2)
            ->orderBy('version_number')
            ->first();

        if ($existingV2 !== null) {
            return $existingV2;
        }

        $baseV1 = $rule->versions()
            ->orderBy('version_number')
            ->first();

        $v2Def = self::revisedDefinitionV2();

        /** @var BusinessKnowledgeRuleService $ruleService */
        $ruleService = app(BusinessKnowledgeRuleService::class);

        return $ruleService->branchNewDraftVersion(
            $creator,
            $rule,
            $baseV1,
            $v2Def,
            (string) $v2Def['change_reason']
        );
    }

    /**
     * Idempotently branch Draft v3 from PRODUCTION_HGT_YIELD v2 (creating Draft v1 & v2 first if missing).
     * Keeps Draft v1, v2, and v3 strictly in `draft` status awaiting separate owner approval — NEVER auto-approves.
     */
    public function seedRevisedDraftV3(User $creator): AiBusinessRuleVersion
    {
        $v2 = $this->seedRevisedDraftV2($creator);
        $rule = $v2->rule ?? AiBusinessRule::withTrashed()
            ->whereRaw('LOWER(code) = ?', [mb_strtolower(self::RULE_CODE, 'UTF-8')])
            ->firstOrFail();

        $rule->loadMissing(['versions.aliases', 'versions.tests', 'activeVersion']);

        $existingV3 = $rule->versions()
            ->with(['aliases', 'tests', 'rule'])
            ->where('version_number', '>=', 3)
            ->orderBy('version_number')
            ->first();

        if ($existingV3 !== null) {
            return $existingV3;
        }

        $baseV2 = $rule->versions()
            ->where('version_number', 2)
            ->first() ?? $v2;

        $v3Def = self::revisedDefinitionV3();

        /** @var BusinessKnowledgeRuleService $ruleService */
        $ruleService = app(BusinessKnowledgeRuleService::class);

        return $ruleService->branchNewDraftVersion(
            $creator,
            $rule,
            $baseV2,
            $v3Def,
            (string) $v3Def['change_reason']
        );
    }

    /**
     * Run the pilot seeder using an active user holding `ai.business_knowledge.create`
     * (or falling back to an active admin / first active user).
     */
    public function run(): void
    {
        $existing = AiBusinessRule::withTrashed()
            ->whereRaw('LOWER(code) = ?', [mb_strtolower(self::RULE_CODE, 'UTF-8')])
            ->first();

        if ($existing !== null) {
            return;
        }

        $creator = $this->resolveSeedCreator();
        if ($creator === null) {
            throw new RuntimeException('No active user found to seed PRODUCTION_HGT_YIELD.');
        }

        $this->seedDraft($creator);
    }

    private function resolveSeedCreator(): ?User
    {
        $activeUsers = User::query()
            ->with('role')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($activeUsers as $user) {
            $role = $user->role;
            if ($role === null || (method_exists($role, 'trashed') && $role->trashed())) {
                continue;
            }
            $perms = is_array($role->permissions) ? $role->permissions : [];
            if (in_array(BusinessKnowledgePermissionGuard::PERM_CREATE, $perms, true)) {
                return $user;
            }
        }

        foreach ($activeUsers as $user) {
            $role = $user->role;
            if ($role !== null && (!method_exists($role, 'trashed') || !$role->trashed()) && (bool) $role->is_super_admin) {
                return $user;
            }
        }

        foreach ($activeUsers as $user) {
            $role = $user->role;
            if ($role !== null && (!method_exists($role, 'trashed') || !$role->trashed())) {
                return $user;
            }
        }

        return null;
    }
}
