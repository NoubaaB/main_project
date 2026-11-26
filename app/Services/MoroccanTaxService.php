<?php

namespace App\Services;

use App\Models\CompanySetting;
use Illuminate\Support\Facades\Schema;
use Throwable;

class MoroccanTaxService
{
    public const REGIME_AUTO = 'auto';
    public const REGIME_EXEMPT_ZERO = 'exempt_zero';
    public const REGIME_STANDARD_TVA = 'standard_tva';

    public const DEFAULT_STANDARD_TVA_RATE = 20.0;
    public const DEFAULT_REDUCED_TVA_RATE = 10.0;
    public const DEFAULT_EXPORT_TVA_RATE = 0.0;

    /**
     * Authoritative catalog of Moroccan cities and industrial free zones with CGI TVA regimes.
     *
     * - Southern Provinces (Provinces du Sud) & Free Export Zones (ZAI, Art. 92-I-36° CGI): 0% TVA / Hors Champ
     * - Standard Moroccan Cities (Unified LF 2024-2026 CGI): 20% Normal (Art. 99-A), 10% Reduced (Art. 99-B), 0% Export (Art. 92-I-1°)
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMoroccanCitiesCatalog(): array
    {
        return [
            // ── Non-TVA / 0% Hors Champ Operational Cities (Provinces du Sud & Zones Franches Art. 92-I-36° CGI) ──
            [
                'city' => 'Dakhla',
                'name' => 'Dakhla',
                'aliases' => ['dakhla', 'ad-dakhla', 'ed-dakhla', 'ed dakhla', 'zi essalam dakhla', '441 dakhla'],
                'region' => 'Dakhla-Oued Eddahab',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Dakhla-Oued Eddahab) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Aousserd',
                'name' => 'Aousserd',
                'aliases' => ['aousserd', 'awsard'],
                'region' => 'Dakhla-Oued Eddahab',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Dakhla-Oued Eddahab) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Laâyoune',
                'name' => 'Laâyoune',
                'aliases' => ['laayoune', 'laâyoune', 'el aaiun', 'el-aaiun', 'el aaiún'],
                'region' => 'Laâyoune-Sakia El Hamra',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Laâyoune-Sakia El Hamra) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Boujdour',
                'name' => 'Boujdour',
                'aliases' => ['boujdour', 'bojador'],
                'region' => 'Laâyoune-Sakia El Hamra',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Boujdour) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Es-Semara',
                'name' => 'Es-Semara',
                'aliases' => ['es-semara', 'es semara', 'smara', 'semara'],
                'region' => 'Laâyoune-Sakia El Hamra',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Es-Semara) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Tarfaya',
                'name' => 'Tarfaya',
                'aliases' => ['tarfaya'],
                'region' => 'Laâyoune-Sakia El Hamra',
                'zone_type' => 'southern_province',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'HORS_CHAMP_ZERO_TVA',
                'legal_basis' => 'Provinces du Sud (Tarfaya) — Hors Champ / Exonéré TVA (0%)',
            ],
            [
                'city' => 'Zone Franche Dakhla (ZAI)',
                'name' => 'Zone Franche Dakhla (ZAI)',
                'aliases' => ['zone franche dakhla', 'zai dakhla', 'zone franche dakhla (zai)'],
                'region' => 'Dakhla-Oued Eddahab (ZAI)',
                'zone_type' => 'free_zone',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'ZONE_FRANCHE_ZERO_TVA',
                'legal_basis' => 'Art. 92-I-36° CGI — Zone d\'Accélération Industrielle (ZAI) Exonérée 0% TVA',
            ],
            [
                'city' => 'Zone Franche Laâyoune (ZAI)',
                'name' => 'Zone Franche Laâyoune (ZAI)',
                'aliases' => ['zone franche laayoune', 'zone franche laâyoune', 'zai laayoune', 'zone franche laâyoune (zai)'],
                'region' => 'Laâyoune-Sakia El Hamra (ZAI)',
                'zone_type' => 'free_zone',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'ZONE_FRANCHE_ZERO_TVA',
                'legal_basis' => 'Art. 92-I-36° CGI — Zone d\'Accélération Industrielle (ZAI) Exonérée 0% TVA',
            ],
            [
                'city' => 'Tanger Free Zone (TFZ)',
                'name' => 'Tanger Free Zone (TFZ)',
                'aliases' => ['tanger free zone', 'tanger free zone (tfz)', 'tfz', 'zone franche tanger'],
                'region' => 'Tanger-Tétouan-Al Hoceïma (ZAI)',
                'zone_type' => 'free_zone',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'ZONE_FRANCHE_ZERO_TVA',
                'legal_basis' => 'Art. 92-I-36° CGI — Zone d\'Accélération Industrielle (TFZ) Exonérée 0% TVA',
            ],
            [
                'city' => 'Kenitra Atlantic Free Zone',
                'name' => 'Kenitra Atlantic Free Zone',
                'aliases' => ['kenitra atlantic free zone', 'atlantic free zone', 'afz', 'zone franche kenitra'],
                'region' => 'Rabat-Salé-Kénitra (ZAI)',
                'zone_type' => 'free_zone',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'reduced_tva_rate' => 0.0,
                'export_tva_rate' => 0.0,
                'regime_code' => 'ZONE_FRANCHE_ZERO_TVA',
                'legal_basis' => 'Art. 92-I-36° CGI — Zone d\'Accélération Industrielle (AFZ) Exonérée 0% TVA',
            ],

            // ── TVA-Applied Moroccan Cities (Unified LF 2024-2026 CGI Rates) ──
            ...$this->buildStandardTvaCities([
                ['Casablanca', 'Casablanca-Settat', ['casablanca', 'casa']],
                ['Agadir', 'Souss-Massa', ['agadir']],
                ['Rabat', 'Rabat-Salé-Kénitra', ['rabat']],
                ['Salé', 'Rabat-Salé-Kénitra', ['sale', 'salé']],
                ['Tanger', 'Tanger-Tétouan-Al Hoceïma', ['tanger', 'tangier']],
                ['Marrakech', 'Marrakech-Safi', ['marrakech', 'marrakesh']],
                ['Fès', 'Fès-Meknès', ['fes', 'fès', 'fez']],
                ['Meknès', 'Fès-Meknès', ['meknes', 'meknès']],
                ['Oujda', 'Oriental', ['oujda']],
                ['Kénitra', 'Rabat-Salé-Kénitra', ['kenitra', 'kénitra']],
                ['Tétouan', 'Tanger-Tétouan-Al Hoceïma', ['tetouan', 'tétouan']],
                ['Safi', 'Marrakech-Safi', ['safi']],
                ['El Jadida', 'Casablanca-Settat', ['el jadida', 'el-jadida']],
                ['Mohammedia', 'Casablanca-Settat', ['mohammedia']],
                ['Nador', 'Oriental', ['nador']],
                ['Beni Mellal', 'Béni Mellal-Khénifra', ['beni mellal', 'béni mellal', 'beni-mellal']],
                ['Settat', 'Casablanca-Settat', ['settat']],
                ['Essaouira', 'Marrakech-Safi', ['essaouira']],
                ['Larache', 'Tanger-Tétouan-Al Hoceïma', ['larache']],
                ['Guelmim', 'Guelmim-Oued Noun', ['guelmim']],
                ['Tan-Tan', 'Guelmim-Oued Noun', ['tan-tan', 'tan tan', 'tantan']],
                ['Aït Melloul', 'Souss-Massa', ['ait melloul', 'aït melloul']],
                ['Inzegane', 'Souss-Massa', ['inzegane', 'inezgane']],
                ['Sidi Bibi', 'Souss-Massa', ['sidi bibi']],
                ['Tiznit', 'Souss-Massa', ['tiznit']],
                ['Ouarzazate', 'Drâa-Tafilalet', ['ouarzazate']],
                ['Khouribga', 'Béni Mellal-Khénifra', ['khouribga']],
                ['Berkane', 'Oriental', ['berkane']],
                ['Al Hoceïma', 'Tanger-Tétouan-Al Hoceïma', ['al hoceima', 'al hoceïma', 'hoceima']],
                ['Taza', 'Fès-Meknès', ['taza']],
                ['Errachidia', 'Drâa-Tafilalet', ['errachidia']],
                ['Ksar El Kebir', 'Tanger-Tétouan-Al Hoceïma', ['ksar el kebir', 'ksar el-kebir']],
                ['Taroudant', 'Souss-Massa', ['taroudant']],
            ]),
        ];
    }

    /**
     * Resolve active company localization & Moroccan TVA context from CompanySetting (or override).
     */
    public function getCompanyFiscalContext(?array $settingsOverride = null): array
    {
        $settings = $settingsOverride ?? $this->safeLoadSettings();

        $rawCity = trim((string) ($settings['company_city'] ?? ''));
        $rawOrigin = trim((string) ($settings['company_origin'] ?? ''));
        $rawAddress = trim((string) ($settings['company_address'] ?? ($settings['adress'] ?? '')));
        $rawRc = trim((string) ($settings['rc'] ?? ''));

        $matchedCity = null;
        $displayCity = '';

        foreach ([$rawCity, $rawOrigin, $rawAddress, $rawRc] as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $matched = $this->resolveCityEntry($candidate);
            if ($matched !== null) {
                $matchedCity = $matched;
                $displayCity = $matched['name'];
                break;
            }
        }

        if ($displayCity === '') {
            if ($rawCity !== '') {
                $displayCity = $rawCity;
            } elseif ($rawOrigin !== '') {
                $displayCity = $rawOrigin;
            } else {
                // Backward-compatible default when company_settings is unseeded (e.g., fresh test DB)
                $displayCity = 'Dakhla';
                $matchedCity = $this->resolveCityEntry('Dakhla');
            }
        }

        $cityAppliesTva = $matchedCity ? (bool) $matchedCity['applies_tva'] : true;
        $cityDefaultRate = $matchedCity ? (float) $matchedCity['default_tva_rate'] : self::DEFAULT_STANDARD_TVA_RATE;
        $cityReducedRate = $matchedCity ? (float) $matchedCity['reduced_tva_rate'] : self::DEFAULT_REDUCED_TVA_RATE;
        $region = $matchedCity['region'] ?? 'Maroc';
        $zoneType = $matchedCity['zone_type'] ?? 'standard_tva';
        $cityLegalBasis = $matchedCity['legal_basis'] ?? 'Régime Général CGI Maroc — TVA 20% (Art. 99-A) / Export 0% (Art. 92-I-1°)';

        $regimeModeRaw = strtolower(trim((string) ($settings['company_tva_regime'] ?? self::REGIME_AUTO)));
        $regimeMode = in_array($regimeModeRaw, [self::REGIME_AUTO, self::REGIME_EXEMPT_ZERO, self::REGIME_STANDARD_TVA], true)
            ? $regimeModeRaw
            : self::REGIME_AUTO;

        $rawRateVal = $settings['company_tva_rate'] ?? null;
        $customRate = ($rawRateVal !== null && $rawRateVal !== '' && is_numeric($rawRateVal))
            ? max(0.0, min(100.0, round((float) $rawRateVal, 2)))
            : null;

        if ($regimeMode === self::REGIME_EXEMPT_ZERO) {
            $appliesTva = false;
            $defaultRate = 0.0;
            $reducedRate = 0.0;
            $regimeCode = 'EXEMPT_ZERO_OVERRIDE';
            $legalBasis = 'Régime Exonéré / Hors Champ TVA (0%) forcé dans les paramètres société';
        } elseif ($regimeMode === self::REGIME_STANDARD_TVA) {
            $appliesTva = true;
            $defaultRate = ($customRate !== null && $customRate > 0) ? $customRate : self::DEFAULT_STANDARD_TVA_RATE;
            $reducedRate = self::DEFAULT_REDUCED_TVA_RATE;
            $regimeCode = 'TVA_STANDARD_OVERRIDE';
            $legalBasis = "Régime Standard TVA Maroc ({$this->formatRate($defaultRate)}% CGI Art. 99-A / Export 0% Art. 92-I-1°)";
        } else {
            $appliesTva = $cityAppliesTva;
            if ($appliesTva) {
                $defaultRate = ($customRate !== null && $customRate > 0) ? $customRate : $cityDefaultRate;
                $reducedRate = $cityReducedRate;
                $regimeCode = $matchedCity['regime_code'] ?? 'TVA_STANDARD_CGI';
                $legalBasis = $cityLegalBasis;
            } else {
                $defaultRate = 0.0;
                $reducedRate = 0.0;
                $regimeCode = $matchedCity['regime_code'] ?? 'HORS_CHAMP_ZERO_TVA';
                $legalBasis = $cityLegalBasis;
            }
        }

        $rateFormatted = $this->formatRate($defaultRate);
        $badgeLabel = $appliesTva
            ? "{$displayCity} • TVA {$rateFormatted}%"
            : "{$displayCity} • 0% TVA";

        $explanation = $appliesTva
            ? "La société est localisée à {$displayCity} ({$region}) : la TVA marocaine s'applique au taux normal de {$rateFormatted}% (taux réduit {$this->formatRate($reducedRate)}%, export exonéré 0% selon Art. 92-I-1° CGI)."
            : "La société est localisée à {$displayCity} ({$region}) : zone exonérée / hors champ TVA (0% TVA — HT = Net, aucune TVA de 20% ajoutée).";

        return [
            'company_city' => $displayCity,
            'company_region' => $region,
            'zone_type' => $zoneType,
            'applies_tva' => $appliesTva,
            'dakhla_zero_tva' => !$appliesTva,
            'default_tva_rate' => $defaultRate,
            'reduced_tva_rate' => $reducedRate,
            'export_tva_rate' => self::DEFAULT_EXPORT_TVA_RATE,
            'regime_code' => $regimeCode,
            'regime_mode' => $regimeMode,
            'custom_tva_rate' => $customRate,
            'badge_label' => $badgeLabel,
            'legal_basis' => $legalBasis,
            'explanation' => $explanation,
        ];
    }

    /**
     * Compute HT, TVA rate, TVA amount, and TTC from a base HT amount and operation/invoice context.
     */
    public function calculateTaxForAmount(
        float $ht,
        string $operationType = 'general',
        ?string $invoiceType = 'local',
        ?float $explicitRate = null,
        ?array $settingsOverride = null
    ): array {
        $htClean = round($ht, 2);
        $context = $this->getCompanyFiscalContext($settingsOverride);
        $normalizedInvoiceType = strtolower(trim((string) ($invoiceType ?: 'local')));

        if ($explicitRate !== null) {
            $rate = max(0.0, min(100.0, round($explicitRate, 2)));
        } elseif (!$context['applies_tva']) {
            $rate = 0.0;
        } elseif ($normalizedInvoiceType === 'export') {
            $rate = self::DEFAULT_EXPORT_TVA_RATE;
        } else {
            $rate = (float) $context['default_tva_rate'];
        }

        $tvaAmount = round($htClean * ($rate / 100.0), 2);
        $totalTtc = round($htClean + $tvaAmount, 2);

        return [
            'subtotal_ht' => $htClean,
            'tva_rate' => $rate,
            'tva_amount' => $tvaAmount,
            'total_ttc' => $totalTtc,
            'applies_tva' => $rate > 0,
            'operation_type' => $operationType,
            'invoice_type' => $normalizedInvoiceType,
            'fiscal_context' => $context,
        ];
    }

    /**
     * Resolve a city catalog entry from a city name or free-text address/RC string.
     */
    public function resolveCityEntry(?string $rawInput): ?array
    {
        $needle = $this->normalizeText((string) $rawInput);
        if ($needle === '') {
            return null;
        }

        $catalog = $this->getMoroccanCitiesCatalog();

        // Pass 1: exact normalized match against city name or aliases
        foreach ($catalog as $entry) {
            if ($this->normalizeText($entry['name']) === $needle) {
                return $entry;
            }
            foreach ($entry['aliases'] as $alias) {
                if ($this->normalizeText($alias) === $needle) {
                    return $entry;
                }
            }
        }

        // Pass 2: boundary-aware substring extraction (longest aliases first, e.g. "zone franche dakhla" before "dakhla")
        $candidates = [];
        foreach ($catalog as $entry) {
            $candidates[] = ['term' => $this->normalizeText($entry['name']), 'entry' => $entry];
            foreach ($entry['aliases'] as $alias) {
                $candidates[] = ['term' => $this->normalizeText($alias), 'entry' => $entry];
            }
        }
        usort($candidates, fn ($a, $b) => strlen($b['term']) <=> strlen($a['term']));

        foreach ($candidates as $cand) {
            $term = $cand['term'];
            if ($term === '') {
                continue;
            }
            if (preg_match('/(?<![a-z0-9])' . preg_quote($term, '/') . '(?![a-z0-9])/i', $needle)) {
                return $cand['entry'];
            }
        }

        return null;
    }

    public function getSupportedCityNames(): array
    {
        return array_map(fn (array $city) => $city['name'], $this->getMoroccanCitiesCatalog());
    }

    public function formatRate(float $rate): string
    {
        return fmod($rate, 1.0) === 0.0
            ? (string) (int) $rate
            : rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    private function buildStandardTvaCities(array $specs): array
    {
        return array_map(function (array $item) {
            [$name, $region, $aliases] = $item;
            return [
                'city' => $name,
                'name' => $name,
                'aliases' => $aliases,
                'region' => $region,
                'zone_type' => 'standard',
                'applies_tva' => true,
                'default_tva_rate' => self::DEFAULT_STANDARD_TVA_RATE,
                'reduced_tva_rate' => self::DEFAULT_REDUCED_TVA_RATE,
                'export_tva_rate' => self::DEFAULT_EXPORT_TVA_RATE,
                'regime_code' => 'TVA_STANDARD_CGI',
                'legal_basis' => 'LF 2024-2026 CGI Maroc — 20% Normal (Art. 99-A), 10% Réduit (Art. 99-B), 0% Export (Art. 92-I-1°)',
            ];
        }, $specs);
    }

    private function safeLoadSettings(): array
    {
        try {
            if (!Schema::hasTable('company_settings')) {
                return [];
            }
            return CompanySetting::getAllSettings();
        } catch (Throwable) {
            return [];
        }
    }

    private function normalizeText(string $value): string
    {
        $lower = mb_strtolower(trim($value), 'UTF-8');
        $folded = strtr($lower, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);
        return trim(preg_replace('/\s+/', ' ', $folded) ?? $folded);
    }
}
