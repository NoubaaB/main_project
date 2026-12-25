<?php

namespace App\Services\Ai;

/**
 * Defense-in-depth sanitizer and optional parser for leaked model tool-call XML/control markup
 * (e.g. Qwen/Hermes `<tool_call>`, `<|tool_call|>`, `<function=...>`, `<parameter=...>` tags).
 */
class AiContentSanitizer
{
    /**
     * Exact opening tag prefixes used for streaming holdback detection (all lowercase).
     *
     * @var array<int, string>
     */
    public const STREAM_XML_TAG_PREFIXES = [
        '<tool_call',
        '</tool_call',
        '<|tool_call|>',
        '<|/tool_call|>',
        '<function=',
        '</function',
        '<parameter=',
        '</parameter',
    ];

    /**
     * Strip any leaked `<tool_call>`, `<|tool_call|>`, `<function=...>`, or `<parameter=...>`
     * markup (complete, nested, unclosed, or orphan closing tags) while preserving normal markdown,
     * math expressions (`x < 100`), HTML entities, and SQL code blocks.
     */
    public static function stripLeakedToolCallXml(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (!self::hasLeakedToolCallXml($text)) {
            return $text;
        }

        $clean = $text;

        // 1. Full or unclosed <tool_call ...>...</tool_call> blocks
        $clean = preg_replace('/<tool_call\b[^>]*>[\s\S]*?(?:<\/tool_call>|$)/i', '', $clean) ?? $clean;
        // 2. Orphan </tool_call>
        $clean = preg_replace('/<\/\s*tool_call\s*>/i', '', $clean) ?? $clean;

        // 3. Special token <|tool_call|>...<|/tool_call|> blocks & orphan closing token
        $clean = preg_replace('/<\|tool_call\|>[\s\S]*?(?:<\|\/tool_call\|>|$)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/<\|\/tool_call\|>/i', '', $clean) ?? $clean;

        // 4. Full or unclosed <function=...>...</function> blocks & orphan </function>
        $clean = preg_replace('/<function\s*=[^>]*>[\s\S]*?(?:<\/function>|$)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/<\/\s*function\s*>/i', '', $clean) ?? $clean;

        // 5. Full or unclosed <parameter=...>...</parameter> blocks & orphan </parameter>
        $clean = preg_replace('/<parameter\s*=[^>]*>[\s\S]*?(?:<\/parameter>|$)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/<\/\s*parameter\s*>/i', '', $clean) ?? $clean;

        // Collapse excessive blank lines introduced by removal without altering intended markdown structure
        $clean = preg_replace('/[ \t]+(\r?\n)/', '$1', $clean) ?? $clean;
        $clean = preg_replace('/(?:\r?\n){3,}/', "\n\n", $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Quick check for whether text contains any leaked tool-call XML/control markup.
     */
    public static function hasLeakedToolCallXml(string $text): bool
    {
        if ($text === '' || !str_contains($text, '<')) {
            return false;
        }

        return (bool) preg_match(
            '/(?:<\/?\s*tool_call\b|<\|\/?tool_call\|>|<function\s*=|<\/\s*function\s*>|<parameter\s*=|<\/\s*parameter\s*>)/i',
            $text
        );
    }

    /**
     * Extract complete, well-formed XML/JSON tool calls from leaked `<tool_call>...</tool_call>` blocks
     * (only when the caller explicitly sent OpenAI `tools` and structured `tool_calls` was empty).
     *
     * Supports:
     *  - Qwen3/Qwen4 XML: `<tool_call><function=name><parameter=k>v</parameter></function></tool_call>`
     *  - Hermes/Qwen2.5 JSON: `<tool_call>{"name":"...","arguments":{...}}</tool_call>`
     *
     * @return array<int, array{type: string, function: array{name: string, arguments: string}}>
     */
    public static function extractXmlToolCalls(string $text): array
    {
        if ($text === '' || !str_contains($text, '<')) {
            return [];
        }

        $extracted = [];

        if (!preg_match_all('/(?:<tool_call\b[^>]*>|<\|tool_call\|>)([\s\S]*?)(?:<\/tool_call>|<\|\/tool_call\|>)/i', $text, $blocks)) {
            return [];
        }

        foreach ($blocks[1] as $innerRaw) {
            $inner = trim((string) $innerRaw);
            if ($inner === '') {
                continue;
            }

            // Format A: Qwen XML <function=tool_name><parameter=key>value</parameter></function>
            if (preg_match_all('/<function\s*=\s*([a-zA-Z0-9_\-]+)\s*>([\s\S]*?)<\/\s*function\s*>/i', $inner, $fnMatches, PREG_SET_ORDER)) {
                foreach ($fnMatches as $fnMatch) {
                    $fnName = trim((string) $fnMatch[1]);
                    $fnBody = (string) $fnMatch[2];
                    if ($fnName === '') {
                        continue;
                    }

                    $args = [];
                    if (preg_match_all('/<parameter\s*=\s*([a-zA-Z0-9_\-]+)\s*>([\s\S]*?)<\/\s*parameter\s*>/i', $fnBody, $paramMatches, PREG_SET_ORDER)) {
                        foreach ($paramMatches as $pm) {
                            $pKey = trim((string) $pm[1]);
                            $pRaw = trim((string) $pm[2]);
                            if ($pKey === '') {
                                continue;
                            }
                            $args[$pKey] = self::decodeXmlParameterValue($pRaw);
                        }
                    }

                    $encodedArgs = json_encode(
                        empty($args) ? (object) [] : $args,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ) ?: '{}';

                    $extracted[] = [
                        'type' => 'function',
                        'function' => [
                            'name' => $fnName,
                            'arguments' => $encodedArgs,
                        ],
                    ];
                }
                continue;
            }

            // Format B: JSON object inside <tool_call>...</tool_call>
            $decoded = json_decode($inner, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $fnName = trim((string) ($decoded['name'] ?? ($decoded['function']['name'] ?? '')));
                $rawArgs = $decoded['arguments'] ?? ($decoded['function']['arguments'] ?? []);
                if ($fnName !== '') {
                    if (is_array($rawArgs)) {
                        $encodedArgs = json_encode(
                            empty($rawArgs) ? (object) [] : $rawArgs,
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        ) ?: '{}';
                    } elseif (is_string($rawArgs) && trim($rawArgs) !== '') {
                        $encodedArgs = trim($rawArgs);
                    } else {
                        $encodedArgs = '{}';
                    }

                    $extracted[] = [
                        'type' => 'function',
                        'function' => [
                            'name' => $fnName,
                            'arguments' => $encodedArgs,
                        ],
                    ];
                }
            }
        }

        return $extracted;
    }

    /**
     * Check whether a short trailing buffer starting with `<` could still complete
     * into one of the leaked tool-call XML tags during streaming.
     */
    public static function isPotentialLeakedXmlPrefix(string $fragment): bool
    {
        if ($fragment === '' || $fragment[0] !== '<') {
            return false;
        }

        $lower = strtolower($fragment);

        foreach (self::STREAM_XML_TAG_PREFIXES as $prefix) {
            if (str_starts_with($prefix, $lower)) {
                return true;
            }
            // Already has full prefix like "<tool_call " or "<function=query" waiting for ">"
            if (str_starts_with($lower, $prefix) && !str_contains($lower, '>')) {
                // Ensure "<tool_call" is followed by whitespace, ">", or end (not "<tool_calling_guide>")
                if (in_array($prefix, ['<tool_call', '</tool_call', '</function', '</parameter'], true)) {
                    $rest = substr($lower, strlen($prefix));
                    if ($rest === '' || preg_match('/^[\s\/]/', $rest)) {
                        return true;
                    }
                } else {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Create a reusable stateful streaming filter that holds back partial `<tool_call>`,
     * `<|tool_call|>`, `<function=...>`, and `<parameter=...>` tags so raw tool XML never
     * reaches live SSE answer deltas, while passing normal prose, markdown, and math (`x < 100`)
     * through untouched.
     *
     * @param callable(string): void $onCleanDelta
     * @return array{
     *   push: callable(string): void,
     *   flush: callable(): void,
     *   reset: callable(): void
     * }
     */
    public static function createStreamXmlFilter(callable $onCleanDelta): array
    {
        $pending = '';
        $closingPattern = null;

        $drain = static function (bool $eof) use (&$pending, &$closingPattern, $onCleanDelta): void {
            $guard = 0;
            while ($pending !== '' && $guard++ < 128) {
                if ($closingPattern !== null) {
                    if (preg_match($closingPattern, $pending, $closeMatch, PREG_OFFSET_CAPTURE)) {
                        $endOffset = (int) $closeMatch[0][1] + strlen($closeMatch[0][0]);
                        $pending = substr($pending, $endOffset);
                        $closingPattern = null;
                        continue;
                    }

                    if ($eof) {
                        $pending = '';
                        $closingPattern = null;
                    } elseif (strlen($pending) > 24) {
                        $pending = substr($pending, -24);
                    }
                    break;
                }

                $ltPos = strpos($pending, '<');
                if ($ltPos === false) {
                    $onCleanDelta($pending);
                    $pending = '';
                    break;
                }

                if ($ltPos > 0) {
                    $onCleanDelta(substr($pending, 0, $ltPos));
                    $pending = substr($pending, $ltPos);
                }

                // 1. Complete opening leaked XML tag -> enter suppression until matching closing tag
                if (preg_match('/^<tool_call\b[^>]*>/i', $pending, $m)) {
                    $pending = substr($pending, strlen($m[0]));
                    $closingPattern = '/<\/\s*tool_call\s*>/i';
                    continue;
                }
                if (preg_match('/^<\|tool_call\|>/i', $pending, $m)) {
                    $pending = substr($pending, strlen($m[0]));
                    $closingPattern = '/<\|\/tool_call\|>/i';
                    continue;
                }
                if (preg_match('/^<function\s*=[^>]*>/i', $pending, $m)) {
                    $pending = substr($pending, strlen($m[0]));
                    $closingPattern = '/<\/\s*function\s*>/i';
                    continue;
                }
                if (preg_match('/^<parameter\s*=[^>]*>/i', $pending, $m)) {
                    $pending = substr($pending, strlen($m[0]));
                    $closingPattern = '/<\/\s*parameter\s*>/i';
                    continue;
                }

                // 2. Orphan closing tag -> strip immediately
                if (preg_match('/^(?:<\/\s*(?:tool_call|function|parameter)\s*>|<\|\/tool_call\|>)/i', $pending, $m)) {
                    $pending = substr($pending, strlen($m[0]));
                    continue;
                }

                // 3. Partial prefix of a leaked XML tag: hold back while streaming; drop truncated prefix (>=3 chars) at EOF
                if (self::isPotentialLeakedXmlPrefix($pending)) {
                    if (!$eof) {
                        break;
                    }
                    if (strlen($pending) >= 3) {
                        $pending = '';
                        break;
                    }
                }

                // 4. Not a leaked XML tag (e.g. `x < 100`, `<strong>`) -> emit '<' and continue scanning
                $onCleanDelta('<');
                $pending = substr($pending, 1);
            }
        };

        return [
            'push' => static function (string $chunk) use (&$pending, $drain): void {
                if ($chunk === '') {
                    return;
                }
                $pending .= $chunk;
                $drain(false);
            },
            'flush' => static function () use ($drain): void {
                $drain(true);
            },
            'reset' => static function () use (&$pending, &$closingPattern): void {
                $pending = '';
                $closingPattern = null;
            },
        ];
    }

    /**
     * Decode an XML parameter text payload into JSON value if it is structured JSON/bool/null/number,
     * otherwise preserve it as a clean string.
     */
    private static function decodeXmlParameterValue(string $raw): mixed
    {
        if ($raw === '') {
            return '';
        }

        $first = $raw[0];
        if (
            $first === '['
            || $first === '{'
            || $raw === 'true'
            || $raw === 'false'
            || $raw === 'null'
            || preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $raw)
        ) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $raw;
    }
}
