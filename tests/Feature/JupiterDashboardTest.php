<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Production;
use App\Models\ProductionCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
});

it('computes jupiter dashboard chart data and guano process yields across daily, monthly, and yearly periodicities', function () {
    $ptEntier = FishProcessType::create(['name' => 'Entier', 'productivity_color' => '#2563EB']);
    $ptHgt = FishProcessType::create(['name' => 'HGT', 'productivity_color' => '#0891B2']);

    $family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $freshEntier = FishType::create([
        'name_fr' => 'Sardine Fraîche',
        'name_en' => 'Fresh Sardine',
        'name_es' => 'Sardina Fresca',
        'name_in_invoice' => 'SARDINE FRAICHE',
        'type' => 'fresh',
        'process' => 'Entier',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $ptEntier->id,
    ]);

    $frozenEntier = FishType::create([
        'name_fr' => 'Sardine Congelée Entier',
        'name_en' => 'Frozen Whole Sardine',
        'name_es' => 'Sardina Congelada Entera',
        'name_in_invoice' => 'SARDINE CONGELEE ENTIER',
        'type' => 'frozen',
        'process' => 'Entier',
        'fish_family_id' => $family->id,
        'fish_process_type_id' => $ptEntier->id,
    ]);

    $guanoEntier = GuanoType::create([
        'name_fr' => 'Guano Entier',
        'name_en' => 'Guano Whole',
        'name_es' => 'Guano Entero',
        'name_in_invoice' => 'GUANO ENTIER',
        'process' => '  entier ',
    ]);

    $guanoHgt = GuanoType::create([
        'name_fr' => 'Guano HGT',
        'name_en' => 'Guano HGT',
        'name_es' => 'Guano HGT',
        'name_in_invoice' => 'GUANO HGT',
        'process' => 'HGT',
    ]);

    $chargeCat = ChargeCategory::create([
        'name' => 'Réception Poisson',
        'name_fr' => 'Réception Poisson',
        'name_en' => 'Fish Reception',
        'name_es' => 'Recepción Pescado',
        'is_production' => true,
    ]);
    $detailChargeCat = DetailChargeCategory::create([
        'name' => 'Ligne Réception',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'FishType',
    ]);

    $prodCat = ProductionCategory::create([
        'name' => 'Congélation',
        'name_fr' => 'Congélation',
        'name_en' => 'Freezing',
        'name_es' => 'Congelación',
    ]);
    $detailProdCat = DetailProductionCategory::create([
        'name' => 'Sortie Finie',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
    ]);

    $date = '2026-11-15';

    $charge = Charge::create([
        'date' => $date,
        'charge_category_id' => $chargeCat->id,
        'total_weight' => 1000,
        'total_price' => 5000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $detailChargeCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $freshEntier->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);

    $prod = Production::create([
        'date' => $date,
        'production_category_id' => $prodCat->id,
        'total_weight' => 850,
        'total_price' => 8500,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $frozenEntier->id,
        'weight' => 800,
        'unit_price' => 10,
        'total_price' => 8000,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $guanoEntier->id,
        'weight' => 50,
        'unit_price' => 10,
        'total_price' => 500,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detailProdCat->id,
        'stockable_type' => GuanoType::class,
        'stockable_id' => $guanoHgt->id,
        'weight' => 25,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    foreach (['daily', 'monthly', 'yearly'] as $periodicity) {
        $res = $this->getJson("/api/jupiter-dashboard/chart-data?start=2026-11-08&end=2026-12-08&periodicity={$periodicity}");
        $res->assertOk();

        $yields = collect($res->json('yields'));
        $entier = $yields->firstWhere('id', $ptEntier->id);
        $hgt = $yields->firstWhere('id', $ptHgt->id);

        expect($entier)->not->toBeNull()
            ->and((float) $entier['total_guano'])->toBe(50.0)
            ->and((float) $entier['total_frozen'])->toBe(800.0)
            ->and((float) $entier['total_fresh'])->toBe(1000.0)
            ->and((float) $entier['overall_yield'])->toBe(6.25)
            ->and((float) $entier['overall_prod_yield'])->toBe(80.0);

        expect($hgt)->not->toBeNull()
            ->and((float) $hgt['total_guano'])->toBe(25.0);

        expect((float) $res->json('statistics.totals.fresh_reception'))->toBe(1000.0)
            ->and((float) $res->json('statistics.totals.frozen_production'))->toBe(800.0)
            ->and((float) $res->json('statistics.totals.guano_production'))->toBe(75.0);
    }

    $optRes = $this->getJson('/api/jupiter-dashboard/filter-options');
    $optRes->assertOk()
        ->assertJsonStructure([
            'charge_categories',
            'production_categories',
            'shipping_categories',
            'fish_process_types',
        ]);
});
