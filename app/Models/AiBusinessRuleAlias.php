<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiBusinessRuleAlias extends Model
{
    use HasFactory;

    public const LOCALE_EN = 'en';
    public const LOCALE_FR = 'fr';
    public const LOCALE_ES = 'es';
    public const LOCALE_AR = 'ar';
    public const LOCALE_DARIJA = 'darija';
    public const LOCALE_ANY = 'any';

    public const LOCALES = [
        self::LOCALE_EN,
        self::LOCALE_FR,
        self::LOCALE_ES,
        self::LOCALE_AR,
        self::LOCALE_DARIJA,
        self::LOCALE_ANY,
    ];

    protected $table = 'ai_business_rule_aliases';

    protected $fillable = [
        'rule_id',
        'rule_version_id',
        'locale',
        'alias',
        'normalized_alias',
        'is_primary',
    ];

    protected $attributes = [
        'is_primary' => false,
    ];

    protected function casts(): array
    {
        return [
            'rule_id' => 'integer',
            'rule_version_id' => 'integer',
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $alias): void {
            if ($alias->isDirty('alias') || trim((string) $alias->normalized_alias) === '') {
                $alias->normalized_alias = self::normalizeAlias((string) $alias->alias);
            }
        });
    }

    public static function normalizeAlias(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            return '';
        }

        $clean = mb_strtolower($clean, 'UTF-8');

        // Strip Arabic tashkeel / harakat and tatweel
        $clean = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $clean);

        // Normalize common Arabic letter variants (alef forms, ta marbuta, alef maksura)
        $clean = str_replace(
            ['أ', 'إ', 'آ', 'ٱ', 'ة', 'ى'],
            ['ا', 'ا', 'ا', 'ا', 'ه', 'ي'],
            $clean
        );

        // Strip Latin combining accents/diacritics
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($clean, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $clean = (string) preg_replace('/\p{Mn}/u', '', $decomposed);
            }
        } else {
            $clean = strtr($clean, [
                'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
                'ç' => 'c',
                'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
                'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
                'ñ' => 'n',
                'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
                'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
                'ý' => 'y', 'ÿ' => 'y',
            ]);
        }

        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        return trim($clean);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRule::class, 'rule_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRuleVersion::class, 'rule_version_id');
    }
}
