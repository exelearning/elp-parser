<?php

/**
 * IdeviceStateParser.php
 *
 * PHP Version 8.0
 *
 * @category Parser
 * @package  Exelearning
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\Parser;

/**
 * Normalize the four iDevice state-storage patterns used by modern ELPX files.
 */
class IdeviceStateParser
{
    public const PATTERN_STANDARD_JSON = 'standard-json';
    public const PATTERN_DATA_GAME = 'data-game';
    public const PATTERN_EMBEDDED_JSON = 'embedded-json';
    public const PATTERN_HTML_ONLY = 'html-only';

    private const HEX = '0123456789ABCDEFabcdef';

    /**
     * Parse normalized iDevice state.
     *
     * @param string $html              Rendered iDevice HTML.
     * @param string $jsonPropertiesRaw Raw jsonProperties content.
     *
     * @return array{storagePattern:string,data:mixed,decodeError:?string}
     */
    public function parse(string $html, string $jsonPropertiesRaw): array
    {
        $dataGame = $this->extractDataGame($html);
        if ($dataGame !== null) {
            return $dataGame;
        }

        $embeddedJson = $this->extractEmbeddedJson($html);
        if ($embeddedJson !== null) {
            return $embeddedJson;
        }

        if (trim($jsonPropertiesRaw) !== '') {
            return $this->decodeJson(
                $jsonPropertiesRaw,
                self::PATTERN_STANDARD_JSON
            );
        }

        return [
            'storagePattern' => self::PATTERN_HTML_ONLY,
            'data' => [],
            'decodeError' => null,
        ];
    }

    /**
     * Extract DataGame state from htmlView: plain, XOR-obfuscated or escaped JSON (see decodeDataGame).
     *
     * @param string $html Rendered HTML.
     *
     * @return array{storagePattern:string,data:mixed,decodeError:?string}|null
     */
    private function extractDataGame(string $html): ?array
    {
        if (
            preg_match(
                '/<[^>]*class=("|\')[^"\']*DataGame[^"\']*\1[^>]*>/i',
                $html,
                $matches,
                PREG_OFFSET_CAPTURE
            ) !== 1
        ) {
            return null;
        }

        $start = $matches[0][1] + strlen($matches[0][0]);
        if (preg_match('/<\/[^>]+>/', $html, $closing, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return null;
        }

        // Plain JSON has the HTML of its texts as it is, so it goes to its own end, not to the first closing tag.
        $json = $this->jsonAt($html, $start);
        if ($json !== null) {
            $state = $this->decodeJson($json, self::PATTERN_DATA_GAME);
            if ($state['decodeError'] === null) {
                $tag = '~</?[a-z][a-z0-9]*+(?:\s++[a-z-]++\s*+=[^<>]*+|\s*+/?)>~i'; // not "x<y & z>2"
                array_walk_recursive($state['data'], static function (&$value) use ($tag): void {
                    // Entities are of the HTML of a text, or of the element when the text has none.
                    if (is_string($value) && preg_match($tag, $value) !== 1) {
                        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                });

                return $state;
            }
        }

        $payload = strip_tags(substr($html, $start, $closing[0][1] - $start));

        return $this->decodeDataGame(trim(html_entity_decode($payload, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * The JSON object or array that starts there, when only a tag comes after it.
     *
     * @param string $html  Rendered HTML.
     * @param int    $start Where the content of the element starts.
     *
     * @return string|null
     */
    private function jsonAt(string $html, int $start): ?string
    {
        $start += strspn($html, " \t\r\n", $start);
        if (strspn($html, '{[', $start, 1) === 0) {
            return null;
        }

        $length = strlen($html);
        $at = $start;
        $depth = 0;
        do {
            $at += strcspn($html, '"{}[]', $at);
            if ($at >= $length) {
                return null;
            }
            $char = $html[$at++];
            if ($char === '"') {
                // To the quote that ends the string.
                while (($at += strcspn($html, '"\\', $at)) < $length && $html[$at] === '\\') {
                    $at += 2;
                }
                $at++;
            } else {
                $depth += $char === '{' || $char === '[' ? 1 : -1;
            }
        } while ($depth > 0);

        return preg_match('/\G\s*</', $html, $next, 0, $at) === 1 ? substr($html, $start, $at - $start) : null;
    }

    /**
     * Decode a DataGame payload in the forms eXeLearning writes, most specific first.
     *
     * - Plain JSON (flipcards, dragdrop, relate, map…), parsed as it is: decoding it as a URI would
     *   change its strings ("%22" inside a value, percent-encoded file names).
     * - XOR-obfuscated JSON (quick-questions, guess, crossword, sort…): legacy unescape(), then XOR 146
     *   per UTF-16 code unit, as eXeLearning's helpers.decrypt does.
     * - JSON only escaped (rubric): legacy escape(), where an accent is %E1 and not UTF-8.
     * - URI-encoded JSON, accepted for compatibility.
     *
     * @param string $payload Text content of the DataGame element.
     *
     * @return array{storagePattern:string,data:mixed,decodeError:?string}
     */
    private function decodeDataGame(string $payload): array
    {
        if (str_starts_with($payload, '{') || str_starts_with($payload, '[')) {
            $state = $this->decodeJson($payload, self::PATTERN_DATA_GAME);
            if ($state['decodeError'] === null) {
                return $state;
            }

            // JSON with percent-encoded quotes ({%22a%22:1}) is still URI-encoded JSON.
            $decoded = $this->decodeJson(rawurldecode($payload), self::PATTERN_DATA_GAME);

            return $decoded['decodeError'] === null ? $decoded : $state;
        }

        // Its start says if it is obfuscated, without decoding it all.
        $obfuscated = preg_match('/^\s*[\[{]/', self::unescape(substr($payload, 0, 60), 146) ?? '') === 1;
        $decrypted = $obfuscated ? self::unescape($payload, 146) : null;
        if ($decrypted !== null) {
            // It is an obfuscated game: report its own error (truncated, damaged), not a URI-decoding one.
            return $this->decodeJson($decrypted, self::PATTERN_DATA_GAME);
        }

        $state = $this->decodeJson(rawurldecode($payload), self::PATTERN_DATA_GAME);
        if ($state['decodeError'] === null && preg_match('/%u[0-9A-F]{4}/i', $payload) !== 1) {
            return $state;
        }
        $escaped = $this->decodeJson(self::unescape($payload) ?? '', self::PATTERN_DATA_GAME);

        return $escaped['decodeError'] === null ? $escaped : $state;
    }

    /**
     * Legacy JavaScript unescape() (%XX and %uXXXX), then XOR on every UTF-16 code unit: with 146 it undoes
     * eXeLearning's DataGame obfuscation.
     *
     * @param string $payload Escaped payload.
     * @param int    $key     Number the code units are XOR-ed with.
     *
     * @return string|null The UTF-8 text, or null when it is not such a payload.
     */
    private static function unescape(string $payload, int $key = 0): ?string
    {
        $text = '';
        $high = null; // first half of a surrogate pair
        $length = strlen($payload);
        for ($i = 0; $i < $length; $i++) {
            $char = $payload[$i];
            if ($char === '%' && $i + 5 < $length && $payload[$i + 1] === 'u' && strspn($payload, self::HEX, $i + 2, 4) === 4) {
                $unit = hexdec(substr($payload, $i + 2, 4));
                $i += 5;
            } elseif ($char === '%' && $i + 2 < $length && strspn($payload, self::HEX, $i + 1, 2) === 2) {
                $unit = hexdec(substr($payload, $i + 1, 2));
                $i += 2;
            } elseif (ord($char) < 0x80) {
                $unit = ord($char);
            } else {
                return null; // escape() output is ASCII only
            }

            // UTF-16 code units to UTF-8, pairing surrogates (no mbstring needed). A lone one (text cut through
            // an emoji) is U+FFFD: JavaScript keeps going too.
            $unit ^= $key;
            if ($high !== null) {
                $pair = $unit >= 0xDC00 && $unit <= 0xDFFF;
                $text .= self::utf8($pair ? 0x10000 + (($high - 0xD800) << 10) + ($unit - 0xDC00) : 0xFFFD);
                $high = null;
                if ($pair) {
                    continue;
                }
            }
            if ($unit >= 0xD800 && $unit <= 0xDBFF) {
                $high = $unit;
            } else {
                $text .= self::utf8($unit >= 0xDC00 && $unit <= 0xDFFF ? 0xFFFD : $unit);
            }
        }
        if ($high !== null) {
            $text .= self::utf8(0xFFFD);
        }

        return $text;
    }

    /**
     * Encode one Unicode code point as UTF-8.
     *
     * @param int $codePoint Code point (not a surrogate).
     *
     * @return string
     */
    private static function utf8(int $codePoint): string
    {
        if ($codePoint < 0x80) {
            return chr($codePoint);
        }
        if ($codePoint < 0x800) {
            return chr(0xC0 | ($codePoint >> 6)) . chr(0x80 | ($codePoint & 0x3F));
        }
        if ($codePoint < 0x10000) {
            return chr(0xE0 | ($codePoint >> 12)) . chr(0x80 | (($codePoint >> 6) & 0x3F)) . chr(0x80 | ($codePoint & 0x3F));
        }

        return chr(0xF0 | ($codePoint >> 18)) . chr(0x80 | (($codePoint >> 12) & 0x3F))
            . chr(0x80 | (($codePoint >> 6) & 0x3F)) . chr(0x80 | ($codePoint & 0x3F));
    }

    /**
     * Extract JSON embedded in the interactive-video HTML payload.
     *
     * @param string $html Rendered HTML.
     *
     * @return array{storagePattern:string,data:mixed,decodeError:?string}|null
     */
    private function extractEmbeddedJson(string $html): ?array
    {
        if (
            preg_match(
                '/<(?:script|div)\b[^>]*id=("|\')exe-interactive-video-contents\1[^>]*>'
                    . '(.*?)<\/(?:script|div)>/is',
                $html,
                $matches
            ) !== 1
        ) {
            return null;
        }

        $payload = trim(
            html_entity_decode(
                (string) ($matches[2] ?? ''),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            )
        );

        return $this->decodeJson(
            $payload,
            self::PATTERN_EMBEDDED_JSON
        );
    }

    /**
     * Decode JSON while preserving a stable pattern and error description.
     *
     * @param string $json    JSON payload.
     * @param string $pattern Storage-pattern identifier.
     *
     * @return array{storagePattern:string,data:mixed,decodeError:?string}
     */
    private function decodeJson(string $json, string $pattern): array
    {
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                'storagePattern' => $pattern,
                'data' => [],
                'decodeError' => json_last_error_msg(),
            ];
        }

        return [
            'storagePattern' => $pattern,
            'data' => $data,
            'decodeError' => null,
        ];
    }
}
