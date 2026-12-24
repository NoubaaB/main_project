<?php

namespace App\Services\Ai\ImageExtraction;

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\Corporal;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShippingCategory;
use App\Models\Fishery;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Section;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Truck;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\Workforce;

/**
 * Deterministic normalization + exact/fuzzy entity matching against live ERP tables.
 *
 * Guarantees:
 * - Never fabricates or guesses non-existent IDs.
 * - Returns transparent confidence scores, ranked candidates, and explicit warnings
 *   whenever a match is ambiguous or below threshold.
 * - Enforces merchandise-only warehouse filtering (`stock_type != 'spare_parts'`).
 */
class ImageEntityMatcherService
{
    public const AUTO_MATCH_THRESHOLD = 0.78;
    public const AMBIGUITY_GAP = 0.08;
    public const CANDIDATE_MIN_SCORE = 0.35;
    public const MAX_CANDIDATES = 5;

    /**
     * Normalize free text for deterministic multilingual matching (FR/EN/ES/AR).
     */
    public function normalizeText(?string $text): string
    {
        $raw = trim((string) ($text ?? ''));
        if ($raw === '') {
            return '';
        }

        $lower = mb_strtolower($raw, 'UTF-8');

        // Strip Arabic diacritics (harakat + tatweel) and unify common Arabic variants
        $folded = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $lower) ?? $lower;
        $folded = strtr($folded, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي',
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae',
        ]);

        $folded = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $folded) ?? $folded;
        $folded = preg_replace('/\s+/u', ' ', $folded) ?? $folded;

        return trim($folded);
    }

    /**
     * Normalize structured codes (ICE, CNI, matricule, registration plates, tracking/bon numbers).
     */
    public function normalizeCode(?string $code): string
    {
        $raw = trim((string) ($code ?? ''));
        if ($raw === '') {
            return '';
        }

        $upper = mb_strtoupper($raw, 'UTF-8');
        $clean = preg_replace('/[^A-Z0-9]+/', '', $upper) ?? $upper;

        return trim($clean);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchSupplier(?string $name, ?string $ice = null): array
    {
        $rawQuery = trim((string) ($name ?? $ice ?? ''));
        if ($rawQuery === '' && trim((string) ($ice ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $records = Supplier::query()->get(['id', 'name', 'ice', 'phone']);
        $entries = [];
        foreach ($records as $row) {
            $codes = array_values(array_filter([$row->ice, $row->phone]));
            $entries[] = [
                'id' => (int) $row->id,
                'label' => (string) $row->name,
                'aliases' => [(string) $row->name],
                'codes' => $codes,
            ];
        }

        return $this->matchAgainstEntries('supplier', $entries, $name, $ice ? [$ice] : []);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchClient(?string $name, ?string $ice = null): array
    {
        $rawQuery = trim((string) ($name ?? $ice ?? ''));
        if ($rawQuery === '' && trim((string) ($ice ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $records = Client::query()->get(['id', 'name', 'ice', 'phone']);
        $entries = [];
        foreach ($records as $row) {
            $codes = array_values(array_filter([$row->ice, $row->phone]));
            $entries[] = [
                'id' => (int) $row->id,
                'label' => (string) $row->name,
                'aliases' => [(string) $row->name],
                'codes' => $codes,
            ];
        }

        return $this->matchAgainstEntries('client', $entries, $name, $ice ? [$ice] : []);
    }

    /**
     * Match a stockable article across FishType, GuanoType, and PackageType.
     *
     * @return array<string, mixed>
     */
    public function matchStockable(?string $name, ?string $hintType = null): array
    {
        $raw = trim((string) ($name ?? ''));
        if ($raw === '') {
            return array_merge($this->emptyMatch(null), ['stockable_type' => null]);
        }

        $hintNorm = strtolower(trim((string) ($hintType ?? '')));
        $includeFish = $hintNorm === '' || in_array($hintNorm, ['fish', 'fishtype', 'fresh', 'frozen', 'poisson'], true);
        $includeGuano = $hintNorm === '' || in_array($hintNorm, ['guano', 'guanotype', 'farine', 'oil'], true);
        $includePkg = $hintNorm === '' || in_array($hintNorm, ['package', 'packagetype', 'emballage', 'carton', 'box'], true);

        if (!$includeFish && !$includeGuano && !$includePkg) {
            $includeFish = $includeGuano = $includePkg = true;
        }

        $entries = [];
        $metaByKey = [];

        if ($includeFish) {
            foreach (FishType::query()->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'scientific_name']) as $f) {
                $compositeKey = 'FishType:' . $f->id;
                $label = (string) ($f->name_fr ?: ($f->name_en ?: ($f->name_es ?: "Fish #{$f->id}")));
                $metaByKey[$compositeKey] = ['id' => (int) $f->id, 'stockable_type' => 'FishType'];
                $entries[] = [
                    'id' => $compositeKey,
                    'label' => $label,
                    'aliases' => array_values(array_filter([
                        $f->name_fr, $f->name_en, $f->name_es, $f->name_in_invoice, $f->scientific_name,
                    ])),
                    'codes' => [],
                ];
            }
        }

        if ($includeGuano) {
            foreach (GuanoType::query()->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'scientific_name']) as $g) {
                $compositeKey = 'GuanoType:' . $g->id;
                $label = (string) ($g->name_fr ?: ($g->name_en ?: ($g->name_es ?: "Guano #{$g->id}")));
                $metaByKey[$compositeKey] = ['id' => (int) $g->id, 'stockable_type' => 'GuanoType'];
                $entries[] = [
                    'id' => $compositeKey,
                    'label' => $label,
                    'aliases' => array_values(array_filter([
                        $g->name_fr, $g->name_en, $g->name_es, $g->name_in_invoice, $g->scientific_name,
                    ])),
                    'codes' => [],
                ];
            }
        }

        if ($includePkg) {
            foreach (PackageType::query()->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice']) as $p) {
                $compositeKey = 'PackageType:' . $p->id;
                $label = (string) ($p->name_fr ?: ($p->name_en ?: ($p->name_es ?: "Package #{$p->id}")));
                $metaByKey[$compositeKey] = ['id' => (int) $p->id, 'stockable_type' => 'PackageType'];
                $entries[] = [
                    'id' => $compositeKey,
                    'label' => $label,
                    'aliases' => array_values(array_filter([
                        $p->name_fr, $p->name_en, $p->name_es, $p->name_in_invoice,
                    ])),
                    'codes' => [],
                ];
            }
        }

        $res = $this->matchAgainstEntries('article', $entries, $raw, []);
        $matchedComposite = $res['matched_id'];
        $matchedType = null;
        $matchedIntId = null;

        if (is_string($matchedComposite) && isset($metaByKey[$matchedComposite])) {
            $matchedIntId = $metaByKey[$matchedComposite]['id'];
            $matchedType = $metaByKey[$matchedComposite]['stockable_type'];
        }

        $res['matched_id'] = $matchedIntId;
        $res['stockable_type'] = $matchedType;
        $res['candidates'] = array_map(function (array $cand) use ($metaByKey): array {
            $ck = (string) ($cand['id'] ?? '');
            $info = $metaByKey[$ck] ?? null;

            return [
                'id' => $info ? $info['id'] : (int) $cand['id'],
                'stockable_type' => $info ? $info['stockable_type'] : null,
                'label' => $cand['label'],
                'score' => $cand['score'],
            ];
        }, $res['candidates']);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function matchPackageType(?string $name): array
    {
        if (trim((string) ($name ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = PackageType::query()
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'size'])
            ->map(fn (PackageType $p): array => [
                'id' => (int) $p->id,
                'label' => (string) ($p->name_fr ?: ($p->name_en ?: ($p->name_es ?: "Package #{$p->id}"))),
                'aliases' => array_values(array_filter([
                    $p->name_fr, $p->name_en, $p->name_es, $p->name_in_invoice,
                ])),
                'codes' => [],
            ])
            ->all();

        return $this->matchAgainstEntries('package type', $entries, $name);
    }

    /**
     * Match against merchandise warehouses ONLY (`stock_type != 'spare_parts'`).
     *
     * @return array<string, mixed>
     */
    public function matchWarehouse(?string $name): array
    {
        if (trim((string) ($name ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = Warehouse::query()
            ->merchandise()
            ->get(['id', 'name', 'description'])
            ->map(fn (Warehouse $w): array => [
                'id' => (int) $w->id,
                'label' => (string) $w->name,
                'aliases' => [(string) $w->name],
                'codes' => [],
            ])
            ->all();

        return $this->matchAgainstEntries('warehouse', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchChargeCategory(?string $name): array
    {
        $entries = ChargeCategory::query()
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(fn (ChargeCategory $c): array => [
                'id' => (int) $c->id,
                'label' => (string) ($c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}"))),
                'aliases' => array_values(array_filter([$c->name, $c->name_fr, $c->name_en, $c->name_es])),
                'codes' => [],
            ])
            ->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('charge category', $entries);
        }

        return $this->matchAgainstEntries('charge category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchDetailChargeCategory(?string $name, ?int $chargeCategoryId = null): array
    {
        $query = DetailChargeCategory::query();
        if ($chargeCategoryId !== null && $chargeCategoryId > 0) {
            $query->where('charge_category_id', $chargeCategoryId);
        }
        $rows = $query->get(['id', 'name_fr', 'name_en', 'name_es', 'article_type', 'warehouse_operation']);

        $entries = $rows->map(fn (DetailChargeCategory $d): array => [
            'id' => (int) $d->id,
            'label' => (string) ($d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}"))),
            'aliases' => array_values(array_filter([$d->name_fr, $d->name_en, $d->name_es, $d->article_type])),
            'codes' => [],
        ])->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('detail charge category', $entries);
        }

        return $this->matchAgainstEntries('detail charge category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchShippingCategory(?string $name): array
    {
        $entries = ShippingCategory::query()
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(fn (ShippingCategory $c): array => [
                'id' => (int) $c->id,
                'label' => (string) ($c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}"))),
                'aliases' => array_values(array_filter([$c->name, $c->name_fr, $c->name_en, $c->name_es])),
                'codes' => [],
            ])
            ->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('shipping category', $entries);
        }

        return $this->matchAgainstEntries('shipping category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchDetailShippingCategory(?string $name, ?int $shippingCategoryId = null): array
    {
        $query = DetailShippingCategory::query();
        if ($shippingCategoryId !== null && $shippingCategoryId > 0) {
            $query->where('shipping_category_id', $shippingCategoryId);
        }
        $rows = $query->get(['id', 'name_fr', 'name_en', 'name_es', 'article_type', 'warehouse_operation']);

        $entries = $rows->map(fn (DetailShippingCategory $d): array => [
            'id' => (int) $d->id,
            'label' => (string) ($d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}"))),
            'aliases' => array_values(array_filter([$d->name_fr, $d->name_en, $d->name_es, $d->article_type])),
            'codes' => [],
        ])->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('detail shipping category', $entries);
        }

        return $this->matchAgainstEntries('detail shipping category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchProductionCategory(?string $name): array
    {
        $entries = ProductionCategory::query()
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(fn (ProductionCategory $c): array => [
                'id' => (int) $c->id,
                'label' => (string) ($c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}"))),
                'aliases' => array_values(array_filter([$c->name, $c->name_fr, $c->name_en, $c->name_es])),
                'codes' => [],
            ])
            ->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('production category', $entries);
        }

        return $this->matchAgainstEntries('production category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchDetailProductionCategory(?string $name, ?int $productionCategoryId = null): array
    {
        $query = DetailProductionCategory::query();
        if ($productionCategoryId !== null && $productionCategoryId > 0) {
            $query->where('production_category_id', $productionCategoryId);
        }
        $rows = $query->get(['id', 'name_fr', 'name_en', 'name_es', 'article_type', 'warehouse_operation']);

        $entries = $rows->map(fn (DetailProductionCategory $d): array => [
            'id' => (int) $d->id,
            'label' => (string) ($d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}"))),
            'aliases' => array_values(array_filter([$d->name_fr, $d->name_en, $d->name_es, $d->article_type])),
            'codes' => [],
        ])->all();

        if (trim((string) ($name ?? '')) === '') {
            return $this->singleOptionFallback('detail production category', $entries);
        }

        return $this->matchAgainstEntries('detail production category', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchWorkforce(?string $name, ?string $matricule = null, ?string $cni = null): array
    {
        $codes = array_values(array_filter([$matricule, $cni]));
        if (trim((string) ($name ?? '')) === '' && empty($codes)) {
            return $this->emptyMatch(null);
        }

        $entries = Workforce::query()
            ->where(function ($q): void {
                $q->whereNull('status')->orWhere('status', '!=', 'left_company');
            })
            ->get(['id', 'full_name', 'matricule', 'cni', 'cnss_id', 'daily_price', 'fixed_daily_pay'])
            ->map(fn (Workforce $w): array => [
                'id' => (int) $w->id,
                'label' => (string) $w->full_name,
                'aliases' => [(string) $w->full_name],
                'codes' => array_values(array_filter([$w->matricule, $w->cni, $w->cnss_id])),
            ])
            ->all();

        return $this->matchAgainstEntries('workforce member', $entries, $name, $codes);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchCorporal(?string $name, ?string $cni = null): array
    {
        $codes = array_values(array_filter([$cni]));
        if (trim((string) ($name ?? '')) === '' && empty($codes)) {
            return $this->emptyMatch(null);
        }

        $entries = Corporal::query()
            ->get(['id', 'full_name', 'cni'])
            ->map(fn (Corporal $c): array => [
                'id' => (int) $c->id,
                'label' => (string) $c->full_name,
                'aliases' => [(string) $c->full_name],
                'codes' => array_values(array_filter([$c->cni])),
            ])
            ->all();

        return $this->matchAgainstEntries('corporal', $entries, $name, $codes);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchSection(?string $name): array
    {
        if (trim((string) ($name ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = Section::query()
            ->get(['id', 'name'])
            ->map(fn (Section $s): array => [
                'id' => (int) $s->id,
                'label' => (string) $s->name,
                'aliases' => [(string) $s->name],
                'codes' => [],
            ])
            ->all();

        return $this->matchAgainstEntries('section', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchTruck(?string $plate): array
    {
        if (trim((string) ($plate ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = Truck::query()
            ->get(['id', 'registration_plate'])
            ->map(fn (Truck $t): array => [
                'id' => (int) $t->id,
                'label' => (string) $t->registration_plate,
                'aliases' => [(string) $t->registration_plate],
                'codes' => [(string) $t->registration_plate],
            ])
            ->all();

        return $this->matchAgainstEntries('truck', $entries, $plate, [$plate]);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchShip(?string $name, ?string $imo = null): array
    {
        $codes = array_values(array_filter([$imo]));
        if (trim((string) ($name ?? '')) === '' && empty($codes)) {
            return $this->emptyMatch(null);
        }

        $entries = Ship::query()
            ->get(['id', 'name', 'imo_number'])
            ->map(fn (Ship $s): array => [
                'id' => (int) $s->id,
                'label' => (string) $s->name,
                'aliases' => [(string) $s->name],
                'codes' => array_values(array_filter([$s->imo_number])),
            ])
            ->all();

        return $this->matchAgainstEntries('ship', $entries, $name, $codes);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchOrigin(?string $name): array
    {
        if (trim((string) ($name ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = Origin::query()
            ->get(['id', 'name'])
            ->map(fn (Origin $o): array => [
                'id' => (int) $o->id,
                'label' => (string) $o->name,
                'aliases' => [(string) $o->name],
                'codes' => [],
            ])
            ->all();

        return $this->matchAgainstEntries('origin', $entries, $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function matchFishery(?string $name): array
    {
        if (trim((string) ($name ?? '')) === '') {
            return $this->emptyMatch(null);
        }

        $entries = Fishery::query()
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(fn (Fishery $f): array => [
                'id' => (int) $f->id,
                'label' => (string) ($f->name_fr ?: ($f->name ?: ($f->name_en ?: "Fishery #{$f->id}"))),
                'aliases' => array_values(array_filter([$f->name, $f->name_fr, $f->name_en, $f->name_es])),
                'codes' => [],
            ])
            ->all();

        return $this->matchAgainstEntries('fishery', $entries, $name);
    }

    /**
     * Match an existing SupplierInvoice by tracking number (optionally scoped to supplier_id).
     *
     * @return array<string, mixed>
     */
    public function matchSupplierInvoice(?string $trackingNumber, ?int $supplierId = null): array
    {
        $raw = trim((string) ($trackingNumber ?? ''));
        if ($raw === '') {
            return $this->emptyMatch(null);
        }

        $query = SupplierInvoice::query()->orderByDesc('date')->orderByDesc('id')->limit(300);
        if ($supplierId !== null && $supplierId > 0) {
            $query->where('supplier_id', $supplierId);
        }

        $entries = $query->get(['id', 'date', 'tracking_numbers', 'total_ttc', 'total_price'])
            ->map(function (SupplierInvoice $inv): array {
                $tns = is_array($inv->tracking_numbers) ? array_values(array_filter(array_map('strval', $inv->tracking_numbers))) : [];
                $label = !empty($tns) ? implode(', ', $tns) : "Invoice #{$inv->id}";
                $amt = (float) ($inv->total_ttc > 0 ? $inv->total_ttc : $inv->total_price);

                return [
                    'id' => (int) $inv->id,
                    'label' => "{$label} ({$amt} MAD)",
                    'aliases' => $tns,
                    'codes' => $tns,
                ];
            })
            ->all();

        return $this->matchAgainstEntries('supplier invoice', $entries, $raw, [$raw]);
    }

    /**
     * Match an existing ClientInvoice by tracking number (optionally scoped to client_id).
     *
     * @return array<string, mixed>
     */
    public function matchClientInvoice(?string $trackingNumber, ?int $clientId = null): array
    {
        $raw = trim((string) ($trackingNumber ?? ''));
        if ($raw === '') {
            return $this->emptyMatch(null);
        }

        $query = ClientInvoice::query()->orderByDesc('date')->orderByDesc('id')->limit(300);
        if ($clientId !== null && $clientId > 0) {
            $query->where('client_id', $clientId);
        }

        $entries = $query->get(['id', 'date', 'tracking_numbers', 'total_ttc', 'total_price'])
            ->map(function (ClientInvoice $inv): array {
                $tns = is_array($inv->tracking_numbers) ? array_values(array_filter(array_map('strval', $inv->tracking_numbers))) : [];
                $label = !empty($tns) ? implode(', ', $tns) : "Invoice #{$inv->id}";
                $amt = (float) ($inv->total_ttc > 0 ? $inv->total_ttc : $inv->total_price);

                return [
                    'id' => (int) $inv->id,
                    'label' => "{$label} ({$amt} MAD)",
                    'aliases' => $tns,
                    'codes' => $tns,
                ];
            })
            ->all();

        return $this->matchAgainstEntries('client invoice', $entries, $raw, [$raw]);
    }

    /**
     * Match an open Stage 7 stock lot (`WarehouseBalance`) by `entry_bon` / `reception_tracking_number`
     * scoped to merchandise warehouses and optionally `warehouse_id` + `stockable`.
     *
     * @return array<string, mixed>
     */
    public function matchOpenWarehouseBalance(
        ?string $entryBon,
        ?int $warehouseId = null,
        ?string $stockableType = null,
        ?int $stockableId = null
    ): array {
        $raw = trim((string) ($entryBon ?? ''));
        if ($raw === '') {
            return $this->emptyMatch(null);
        }

        $query = WarehouseBalance::query()
            ->whereHas('warehouse', fn ($w) => $w->merchandise())
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->where(function ($q): void {
                $q->where('remaining_weight', '>', 0)->orWhere('package_count', '>', 0);
            });

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('warehouse_id', $warehouseId);
        }

        if ($stockableType !== null && trim($stockableType) !== '' && $stockableId !== null && $stockableId > 0) {
            $short = WarehouseBalance::normalizeStockableType($stockableType);
            $query->whereIn('stockable_type', [$short, 'App\\Models\\' . $short])
                ->where('stockable_id', $stockableId);
        }

        $entries = $query->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(250)
            ->get(['id', 'entry_bon', 'reception_tracking_number', 'remaining_weight', 'package_count', 'warehouse_id'])
            ->map(function (WarehouseBalance $b): array {
                $bon = $b->entry_bon ?: WarehouseBalance::normalizeBon($b->reception_tracking_number);
                $codes = array_values(array_filter([$b->entry_bon, $b->reception_tracking_number, $bon]));
                $label = ($bon ?: "Lot #{$b->id}") . ' (' . round((float) $b->remaining_weight, 2) . ' kg)';

                return [
                    'id' => (int) $b->id,
                    'label' => $label,
                    'aliases' => $codes,
                    'codes' => $codes,
                ];
            })
            ->all();

        return $this->matchAgainstEntries('stock lot (entry bon)', $entries, $raw, [$raw]);
    }

    /**
     * Find exact uninvoiced Charge / Shipping / Production IDs matching extracted tracking numbers.
     *
     * @param array<int, string> $trackingNumbers
     * @return array<int, int>
     */
    public function matchUninvoicedRecordIds(string $recordType, array $trackingNumbers, ?int $partnerId = null): array
    {
        $wantedCodes = [];
        foreach ($trackingNumbers as $tn) {
            $code = $this->normalizeCode((string) $tn);
            if ($code !== '') {
                $wantedCodes[$code] = true;
            }
        }
        if (empty($wantedCodes)) {
            return [];
        }

        $matchedIds = [];

        if ($recordType === 'charges') {
            $query = Charge::query()->where('allow_invoice', true)->whereNull('invoice_id');
            if ($partnerId !== null && $partnerId > 0) {
                $query->where('supplier_id', $partnerId);
            }
            foreach ($query->orderByDesc('id')->limit(300)->get(['id', 'reception_tracking_number', 'tracking_onp_numbers']) as $row) {
                if ($this->anyTrackingMatches($wantedCodes, array_merge(
                    is_array($row->reception_tracking_number) ? $row->reception_tracking_number : [],
                    is_array($row->tracking_onp_numbers) ? $row->tracking_onp_numbers : []
                ))) {
                    $matchedIds[] = (int) $row->id;
                }
            }
        } elseif ($recordType === 'shippings') {
            $query = Shipping::query()->where('allow_invoice', true)->whereNull('invoice_id');
            if ($partnerId !== null && $partnerId > 0) {
                $query->where('client_id', $partnerId);
            }
            foreach ($query->orderByDesc('id')->limit(300)->get(['id', 'shipping_tracking_number', 'tracking_onp_numbers']) as $row) {
                if ($this->anyTrackingMatches($wantedCodes, array_merge(
                    is_array($row->shipping_tracking_number) ? $row->shipping_tracking_number : [],
                    is_array($row->tracking_onp_numbers) ? $row->tracking_onp_numbers : []
                ))) {
                    $matchedIds[] = (int) $row->id;
                }
            }
        } elseif ($recordType === 'supplier_productions' || $recordType === 'client_productions') {
            $isSupplier = $recordType === 'supplier_productions';
            $query = Production::query()
                ->where('allow_invoice', true)
                ->whereNull($isSupplier ? 'supplier_invoice_id' : 'client_invoice_id');
            if ($partnerId !== null && $partnerId > 0) {
                $query->where($isSupplier ? 'supplier_id' : 'client_id', $partnerId);
            }
            foreach ($query->orderByDesc('id')->limit(300)->get(['id', 'production_tracking_number', 'reception_tracking_number']) as $row) {
                if ($this->anyTrackingMatches($wantedCodes, array_merge(
                    is_array($row->production_tracking_number) ? $row->production_tracking_number : [],
                    is_array($row->reception_tracking_number) ? $row->reception_tracking_number : []
                ))) {
                    $matchedIds[] = (int) $row->id;
                }
            }
        }

        return array_values(array_unique($matchedIds));
    }

    /**
     * Core deterministic ranking engine across candidate entries.
     *
     * @param array<int, array{id: int|string, label: string, aliases: array<int, string>, codes: array<int, string>}> $entries
     * @param array<int, string> $queryCodes
     * @return array<string, mixed>
     */
    private function matchAgainstEntries(
        string $entityLabel,
        array $entries,
        ?string $queryName,
        array $queryCodes = []
    ): array {
        $rawText = trim((string) ($queryName ?? ($queryCodes[0] ?? '')));
        $normQuery = $this->normalizeText($queryName);
        $normQueryCodes = [];
        foreach ($queryCodes as $qc) {
            $nc = $this->normalizeCode((string) $qc);
            if ($nc !== '') {
                $normQueryCodes[$nc] = true;
            }
        }

        if ($normQuery === '' && empty($normQueryCodes)) {
            return $this->emptyMatch(null);
        }

        if (empty($entries)) {
            return [
                'matched_id' => null,
                'matched_label' => null,
                'confidence' => 0.0,
                'match_type' => 'unmatched',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => [],
                'warning' => "No {$entityLabel} records exist in ERP to match '{$rawText}'.",
            ];
        }

        $scored = [];
        foreach ($entries as $entry) {
            $bestScore = 0.0;
            $isExact = false;

            // 1. Exact code match (ICE / CNI / matricule / plate / tracking / bon)
            if (!empty($normQueryCodes) && !empty($entry['codes'])) {
                foreach ($entry['codes'] as $entryCode) {
                    $nc = $this->normalizeCode((string) $entryCode);
                    if ($nc !== '' && isset($normQueryCodes[$nc])) {
                        $bestScore = 1.0;
                        $isExact = true;
                        break;
                    }
                    if ($nc !== '' && strlen($nc) >= 4) {
                        foreach (array_keys($normQueryCodes) as $qCode) {
                            if (strlen($qCode) >= 4 && (str_contains($nc, $qCode) || str_contains($qCode, $nc))) {
                                $ratio = min(strlen($nc), strlen($qCode)) / max(strlen($nc), strlen($qCode));
                                $bestScore = max($bestScore, round(0.84 + 0.12 * $ratio, 4));
                            }
                        }
                    }
                }
            }

            // 2. Text similarity against all aliases
            if ($normQuery !== '' && $bestScore < 1.0) {
                $aliases = !empty($entry['aliases']) ? $entry['aliases'] : [$entry['label']];
                foreach ($aliases as $alias) {
                    $normAlias = $this->normalizeText((string) $alias);
                    if ($normAlias === '') {
                        continue;
                    }

                    if ($normAlias === $normQuery) {
                        $bestScore = 1.0;
                        $isExact = true;
                        break;
                    }

                    $simScore = $this->computeStringSimilarity($normQuery, $normAlias);
                    if ($simScore > $bestScore) {
                        $bestScore = $simScore;
                    }
                }
            }

            if ($bestScore >= self::CANDIDATE_MIN_SCORE) {
                $scored[] = [
                    'id' => $entry['id'],
                    'label' => $entry['label'],
                    'score' => round($bestScore, 3),
                    'exact' => $isExact,
                ];
            }
        }

        usort($scored, static function (array $a, array $b): int {
            if ($b['score'] <=> $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            return strcmp((string) $a['label'], (string) $b['label']);
        });

        $topCandidates = array_map(
            static fn (array $c): array => [
                'id' => $c['id'],
                'label' => $c['label'],
                'score' => $c['score'],
            ],
            array_slice($scored, 0, self::MAX_CANDIDATES)
        );

        if (empty($scored)) {
            return [
                'matched_id' => null,
                'matched_label' => null,
                'confidence' => 0.0,
                'match_type' => 'unmatched',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => [],
                'warning' => "Could not match {$entityLabel} '{$rawText}' to an existing ERP record; please select manually.",
            ];
        }

        $top = $scored[0];
        $second = $scored[1] ?? null;

        // Multiple exact ties -> ambiguous (never guess!)
        if ($top['exact'] && $second !== null && $second['exact']) {
            return [
                'matched_id' => null,
                'matched_label' => null,
                'confidence' => $top['score'],
                'match_type' => 'ambiguous',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => $topCandidates,
                'warning' => "Multiple {$entityLabel} records match '{$rawText}'; please select the correct one.",
            ];
        }

        if ($top['exact']) {
            return [
                'matched_id' => $top['id'],
                'matched_label' => $top['label'],
                'confidence' => 1.0,
                'match_type' => 'exact',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => $topCandidates,
                'warning' => null,
            ];
        }

        $gap = $second !== null ? ($top['score'] - $second['score']) : 1.0;

        if ($top['score'] >= self::AUTO_MATCH_THRESHOLD && $gap >= self::AMBIGUITY_GAP) {
            return [
                'matched_id' => $top['id'],
                'matched_label' => $top['label'],
                'confidence' => $top['score'],
                'match_type' => 'fuzzy',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => $topCandidates,
                'warning' => $top['score'] < 0.90
                    ? "Fuzzy-matched {$entityLabel} '{$rawText}' -> '{$top['label']}' (" . (int) round($top['score'] * 100) . '%). Please verify.'
                    : null,
            ];
        }

        if ($top['score'] >= 0.55 && $second !== null && $gap < self::AMBIGUITY_GAP) {
            return [
                'matched_id' => null,
                'matched_label' => null,
                'confidence' => $top['score'],
                'match_type' => 'ambiguous',
                'raw_text' => $rawText !== '' ? $rawText : null,
                'candidates' => $topCandidates,
                'warning' => "Ambiguous {$entityLabel} '{$rawText}'; please choose from the suggested candidates.",
            ];
        }

        return [
            'matched_id' => null,
            'matched_label' => null,
            'confidence' => $top['score'],
            'match_type' => 'unmatched',
            'raw_text' => $rawText !== '' ? $rawText : null,
            'candidates' => $topCandidates,
            'warning' => "Low-confidence {$entityLabel} match for '{$rawText}'; please select from dropdown.",
        ];
    }

    /**
     * When a category table has only ONE option and the image did not name a category explicitly,
     * still return it as a candidate without fabricating an invalid ID.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private function singleOptionFallback(string $entityLabel, array $entries): array
    {
        if (count($entries) === 1) {
            $only = $entries[0];

            return [
                'matched_id' => $only['id'],
                'matched_label' => $only['label'],
                'confidence' => 0.85,
                'match_type' => 'fuzzy',
                'raw_text' => null,
                'candidates' => [[
                    'id' => $only['id'],
                    'label' => $only['label'],
                    'score' => 0.85,
                ]],
                'warning' => null,
            ];
        }

        return [
            'matched_id' => null,
            'matched_label' => null,
            'confidence' => 0.0,
            'match_type' => 'unmatched',
            'raw_text' => null,
            'candidates' => array_map(
                static fn (array $e): array => ['id' => $e['id'], 'label' => $e['label'], 'score' => 0.0],
                array_slice($entries, 0, self::MAX_CANDIDATES)
            ),
            'warning' => empty($entries)
                ? "No {$entityLabel} configured in ERP."
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMatch(?string $rawText): array
    {
        return [
            'matched_id' => null,
            'matched_label' => null,
            'confidence' => 0.0,
            'match_type' => 'unmatched',
            'raw_text' => $rawText,
            'candidates' => [],
            'warning' => null,
        ];
    }

    private function computeStringSimilarity(string $a, string $b): float
    {
        $lenA = mb_strlen($a, 'UTF-8');
        $lenB = mb_strlen($b, 'UTF-8');
        if ($lenA === 0 || $lenB === 0) {
            return 0.0;
        }

        $score = 0.0;

        // Substring containment boost when meaningful length >= 3
        if (min($lenA, $lenB) >= 3 && (str_contains($b, $a) || str_contains($a, $b))) {
            $ratio = min($lenA, $lenB) / max($lenA, $lenB);
            $score = max($score, 0.80 + (0.15 * $ratio));
        }

        // Token overlap (Jaccard)
        $tokensA = array_values(array_unique(array_filter(explode(' ', $a), static fn (string $t): bool => $t !== '')));
        $tokensB = array_values(array_unique(array_filter(explode(' ', $b), static fn (string $t): bool => $t !== '')));
        if (!empty($tokensA) && !empty($tokensB)) {
            $intersect = count(array_intersect($tokensA, $tokensB));
            $union = count(array_unique(array_merge($tokensA, $tokensB)));
            if ($union > 0) {
                $jaccard = $intersect / $union;
                $score = max($score, $jaccard * 0.94);
            }
        }

        // Character similarity via similar_text + Levenshtein (ASCII-safe byte-length guard <= 255)
        $pct = 0.0;
        similar_text($a, $b, $pct);
        $simRatio = $pct / 100.0;

        if (strlen($a) <= 255 && strlen($b) <= 255) {
            $dist = levenshtein($a, $b);
            $maxBytes = max(strlen($a), strlen($b));
            $levRatio = $maxBytes > 0 ? max(0.0, 1.0 - ($dist / $maxBytes)) : 0.0;
            $blended = ($simRatio * 0.6) + ($levRatio * 0.4);
        } else {
            $blended = $simRatio;
        }

        return min(0.98, max($score, $blended));
    }

    /**
     * @param array<string, bool> $wantedCodes
     * @param array<int, mixed> $recordTrackings
     */
    private function anyTrackingMatches(array $wantedCodes, array $recordTrackings): bool
    {
        foreach ($recordTrackings as $tn) {
            $nc = $this->normalizeCode((string) $tn);
            if ($nc !== '' && isset($wantedCodes[$nc])) {
                return true;
            }
        }

        return false;
    }
}
