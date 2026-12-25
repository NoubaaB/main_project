<?php

namespace App\Services\Ai\Voice;

/**
 * Stateless post-ASR transcript normalizer.
 * Strips control chars, normalizes Unicode whitespace and punctuation spacing cleanly
 * across Latin (FR/EN/ES) and Arabic/RTL scripts, and normalizes standalone ERP acronyms.
 */
class AiVoiceTranscriptNormalizer
{
    /** @var array<string, string> */
    private const ERP_ACRONYMS = [
        'mad' => 'MAD',
        'ht' => 'HT',
        'ttc' => 'TTC',
        'tva' => 'TVA',
        'ice' => 'ICE',
        'onp' => 'ONP',
        'wap' => 'WAP',
        'fifo' => 'FIFO',
        'dakhla' => 'Dakhla',
    ];

    public function normalize(string $rawTranscript): string
    {
        if ($rawTranscript === '') {
            return '';
        }

        // Scrub invalid UTF-8 byte sequences cleanly
        $text = function_exists('mb_scrub')
            ? mb_scrub($rawTranscript, 'UTF-8')
            : $rawTranscript;

        // Strip UTF-8 BOM and NUL / non-printable ASCII control chars (keep \n and \r for line handling)
        $text = str_replace("\xEF\xBB\xBF", '', $text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $text);

        // Normalize line endings and tabs/Unicode horizontal spaces to standard ASCII space
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[\t\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text);

        // Collapse runs of spaces and tidy spaces around newlines
        $text = (string) preg_replace('/[ ]{2,}/', ' ', $text);
        $text = (string) preg_replace('/[ ]*\n[ ]*/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        // Clean punctuation spacing while staying 100% Arabic/RTL and decimal-safe:
        // Remove stray spaces before commas, periods, Arabic punctuation, and closing brackets
        $text = (string) preg_replace('/[ ]+([,\.\)\]\x{060C}\x{061B}\x{061F}])/u', '$1', $text);
        // Remove stray spaces immediately after opening brackets
        $text = (string) preg_replace('/([\(\[])[ ]+/u', '$1', $text);
        // Ensure a single space after comma / Arabic punctuation / exclamation / question marks when followed by a letter
        $text = (string) preg_replace('/([,\x{060C}\x{061B}\x{061F}!\?])(\p{L})/u', '$1 $2', $text);

        // Normalize standalone ERP acronyms ONLY on Latin/Unicode word boundaries (never inside words or Arabic tokens)
        $pattern = '/(?<![\p{L}\p{N}_])(' . implode('|', array_keys(self::ERP_ACRONYMS)) . ')(?![\p{L}\p{N}_])/iu';
        $text = (string) preg_replace_callback(
            $pattern,
            static function (array $matches): string {
                $key = strtolower($matches[1]);

                return self::ERP_ACRONYMS[$key] ?? $matches[1];
            },
            $text
        );

        // Final horizontal space collapse & trim
        $text = (string) preg_replace('/[ ]{2,}/', ' ', $text);

        return trim($text);
    }
}
