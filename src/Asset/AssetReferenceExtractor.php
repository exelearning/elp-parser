<?php

/**
 * AssetReferenceExtractor.php
 *
 * PHP Version 8.0
 *
 * @category Parser
 * @package  Exelearning
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\Asset;

/**
 * Extract asset references from HTML and structured iDevice properties.
 *
 * @category Parser
 * @package  Exelearning
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */
class AssetReferenceExtractor
{
    private const EXTENSION = '\.(?:png|jpe?g|gif|svg|webp|bmp|mp3|wav|ogg|m4a|mp4|webm|ogv|'
        . 'pdf|docx?|xlsx?|pptx?|odt|ods|odp|zip)';

    /** The extension and the end of the name: not the .doc of a MIME type nor the .jpg of a.jpg.avif. */
    private const NAME_END = self::EXTENSION . '(?!\w|[.-]\w)';

    private const PATH_START = '(?:/?\{\{context_path\}\}/|(?:\.{0,2}/)*+(?:content|resources)/(?=\S))';

    /** The end of a name in a list of files, also of other types. */
    private const LIST_ITEM = '(?:' . self::EXTENSION . '|\.(?:avif|apng|ico|html?|css|js|json|txt|vtt|srt|woff2?|ttf|otf))[\s,]';

    /** What comes before the value of an attribute that holds a URL, also in HTML inside JSON. */
    private const URL_ATTRIBUTE = '/(?:\s|xlink:)(?:(?:src|href|poster)\s*=\s*|data=)\\\\*["\']\s*$/i';

    /** Another site, a file of the editor (/v4.0.6/files/...), or a page with a name in its query, but not a path. */
    private const NOT_OF_PACKAGE = '#^[a-z][a-z0-9+.-]*:|^//|^/v\d[\w.-]*/files/'
        . '|^[^?\#]*\.html?[?\#](?!.*(?:\{\{context_path\}\}|content|resources)/)#is';

    /** @var array<string, string> */
    private array $archiveLookup = [];

    /** @var array<string, string|null> */
    private array $resolutionCache = [];

    /**
     * @param array<int, string> $archiveEntries Archive entry names.
     */
    public function __construct(array $archiveEntries)
    {
        foreach ($archiveEntries as $entry) {
            $normalized = $this->normalizePath($entry);
            if ($normalized !== null) {
                $this->archiveLookup[$normalized] = $entry;
            }
        }
    }

    /**
     * Extract unique referenced assets with their page/iDevice origins.
     *
     * @param array<int, array<string, mixed>> $pages Parsed pages.
     *
     * @return array<int, array<string, mixed>>
     */
    public function extract(array $pages): array
    {
        $assets = [];

        foreach ($pages as $page) {
            foreach (($page['idevices'] ?? []) as $idevice) {
                if (!is_array($idevice)) {
                    continue;
                }

                $sources = [];
                $html = (string) ($idevice['html'] ?? '');
                if ($html !== '') {
                    $sources[] = $html;
                }

                $this->collectStringValues($idevice['jsonProperties'] ?? [], $sources);

                if (($idevice['storagePattern'] ?? '') !== 'standard-json') {
                    $this->collectStringValues($idevice['data'] ?? [], $sources);
                }

                foreach ($sources as $source) {
                    foreach ($this->extractPathsFromString($source) as $path) {
                        $assets[$path] ??= [
                            'path' => $path,
                            'type' => $this->detectAssetType($path),
                            'extension' => strtolower((string) pathinfo($path, PATHINFO_EXTENSION)),
                            'pages' => [],
                            'idevices' => [],
                            'occurrences' => 0,
                        ];

                        $pageKey = (string) (($page['id'] ?? '') ?: ($page['title'] ?? ''));
                        $ideviceKey = (string) (($idevice['id'] ?? '') ?: ($pageKey . ':' . ($idevice['type'] ?? '')));

                        $assets[$path]['pages'][$pageKey] = [
                            'id' => $page['id'] ?? '',
                            'title' => $page['title'] ?? '',
                        ];
                        $assets[$path]['idevices'][$ideviceKey] = [
                            'id' => $idevice['id'] ?? '',
                            'type' => $idevice['type'] ?? '',
                            'pageId' => $page['id'] ?? '',
                            'pageTitle' => $page['title'] ?? '',
                        ];
                        $assets[$path]['occurrences']++;
                    }
                }
            }
        }

        foreach ($assets as &$asset) {
            $asset['pages'] = array_values($asset['pages']);
            $asset['idevices'] = array_values($asset['idevices']);
        }
        unset($asset);

        ksort($assets);

        return array_values($assets);
    }

    /**
     * Find asset references that cannot be resolved to archive entries.
     *
     * @param array<int, array<string, mixed>> $pages Parsed pages.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findBrokenReferences(array $pages): array
    {
        $broken = [];

        foreach ($pages as $page) {
            foreach (($page['idevices'] ?? []) as $idevice) {
                if (!is_array($idevice)) {
                    continue;
                }

                $sources = [];
                $html = (string) ($idevice['html'] ?? '');
                if ($html !== '') {
                    $sources[] = $html;
                }

                $this->collectStringValues($idevice['jsonProperties'] ?? [], $sources);

                if (($idevice['storagePattern'] ?? '') !== 'standard-json') {
                    $this->collectStringValues($idevice['data'] ?? [], $sources);
                }

                foreach ($sources as $source) {
                    foreach ($this->extractBrokenFromString($source) as $candidate => $certain) {
                        $key = (string) ($page['id'] ?? '')
                            . '|'
                            . (string) ($idevice['id'] ?? '')
                            . '|'
                            . $candidate;

                        $broken[$key] = [
                            'reference' => $candidate,
                            'certain' => $certain || ($broken[$key]['certain'] ?? false),
                            'type' => $this->detectAssetType($candidate),
                            'pageId' => $page['id'] ?? '',
                            'pageTitle' => $page['title'] ?? '',
                            'ideviceId' => $idevice['id'] ?? '',
                            'ideviceType' => $idevice['type'] ?? '',
                        ];
                    }
                }
            }
        }

        return array_values($broken);
    }

    /**
     * Return the logical asset type for a path.
     *
     * @param string $path Asset path.
     *
     * @return string
     */
    public function detectAssetType(string $path): string
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp' => 'image',
            'mp3', 'wav', 'ogg', 'm4a' => 'audio',
            'mp4', 'webm', 'ogv' => 'video',
            'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp' => 'document',
            'zip' => 'archive',
            default => 'other',
        };
    }

    /**
     * Extract canonical package paths from a string.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return array<int, string>
     */
    private function extractPathsFromString(string $source): array
    {
        $text = $this->decodeText($source);
        $paths = [];
        $this->replaceWholeNames($text, $paths);

        $this->eachWord(strtr($text, "\x01", "'"), function (string $word) use (&$paths): void {
            $pattern = '/^(?:\/?[^\/]*?\{\{context_path\}\}\/)?(.+' . self::EXTENSION . '(?:[?#].*)?)/isu';
            if (preg_match($pattern, $word, $match) === 1) {
                $paths[] = $this->resolveArchivePath($match[1]);
            }
        });

        return array_values(array_unique(array_filter($paths)));
    }

    /**
     * Extract the references of a string to files that are not in the package.
     *
     * A reference is certain when it is a path of the package or the value of an attribute that holds a URL.
     * Any other text that looks like a file name may be one, or just a name in a sentence.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return array<string, bool> The references, and whether they are certain.
     */
    private function extractBrokenFromString(string $source): array
    {
        $paths = [];
        $broken = [];
        $text = $this->replaceWholeNames($this->decodeText($source), $paths, $broken);
        $whole = trim($text);

        $this->eachWord($text, function (string $word, int $offset) use (&$broken, $text, $whole): void {
            $pattern = '#^(/?[^/]*?\{\{context_path\}\}/|(?:src|href|poster|data)=)?(.+' . self::NAME_END . '(?:[?\#].*)?)#isu';
            if (
                preg_match($pattern, $word, $match) !== 1
                || preg_match(self::NOT_OF_PACKAGE, $match[2]) === 1
                || $this->resolveArchivePath($match[2]) !== null
            ) {
                return;
            }

            [, $prefix, $name] = $match;
            $before = $this->textBefore($text, $offset);
            $broken[$name] = ($broken[$name] ?? false)
                || $prefix !== ''
                || preg_match(self::URL_ATTRIBUTE, $before) === 1
                || (preg_match('#^' . self::PATH_START . '#', $name) === 1
                    && ($word === $whole || preg_match('/(?:["\'=]|url\()\s*$/i', $before) === 1
                        // A comma or a parenthesis, but not in a sentence.
                        || (preg_match('/[(,]\s*$/', $before) === 1 && preg_match('/>[^<]*$/', $before) !== 1)));
        });

        return $broken;
    }

    /**
     * Find the names with spaces, quotes or parentheses, which fill a value, an attribute or a url().
     *
     * @param string                  $text   Decoded text.
     * @param array<int, string|null> $paths  Collected archive paths.
     * @param array<string, bool>     $broken Collected references to files that are not in the package.
     *
     * @return string The text without them.
     */
    private function replaceWholeNames(string $text, array &$paths, array &$broken = []): string
    {
        foreach (['/[^"]++/', "/[^']++/", '/[^()]++/'] as $pattern) {
            $source = $text;
            $replace = function (array $match) use (&$paths, &$broken, $source): string {
                [$value, $offset] = $match[0];
                $name = trim(strtr(strlen($value) < 4096 ? $value : '', "\x01", "'"), " \t\n\r\\");
                if (
                    preg_match('/[\s"\'<>(),]/u', $name) !== 1
                    || preg_match('/' . self::NAME_END . '(?:[?#].*)?$/is', $name) !== 1
                ) {
                    return $value;
                }

                $before = $this->textBefore($source, $offset);
                $isUrl = preg_match(self::URL_ATTRIBUTE, $before) === 1;
                // In a list, what follows a query is another name.
                if (!$isUrl && preg_match('/^[^?#]*+[?#][^\s,]*+[\s,]/', $name) === 1) {
                    return $value;
                }

                $path = $this->resolveArchivePath($name);
                if ($path !== null) {
                    $paths[] = $path;
                    return ' ';
                }

                // Not a name: several in a list, HTML, or strings joined by a script.
                $several = '#.\{\{context_path\}\}|' . ($isUrl ? '' : self::LIST_ITEM . '|') . '[<>\r\n]|["\']\s*\+|\+\s*["\']#is';
                if (
                    preg_match($several, $name) === 1
                    || preg_match(self::NOT_OF_PACKAGE, $name) === 1
                    || (preg_match('#^' . self::PATH_START . '#', $name) !== 1
                        && !$isUrl)
                ) {
                    return $value;
                }

                $broken[str_replace('{{context_path}}/', '', $name)] = true;
                return ' ';
            };
            $text = (string) preg_replace_callback($pattern, $replace, $text, -1, $count, PREG_OFFSET_CAPTURE);
        }

        return strtr($text, "\x01", "'");
    }

    /**
     * Get the end of the text before an offset, without the indentation.
     *
     * @param string $text   Decoded text.
     * @param int    $offset Offset in the text.
     *
     * @return string
     */
    private function textBefore(string $text, int $offset): string
    {
        $start = max(0, $offset - 200);

        return rtrim(substr($text, $start, $offset - $start));
    }

    /**
     * Visit the words of a text that have a dot.
     *
     * One pattern for the whole text takes quadratic time over a long word, such as an embedded image, and
     * the callback saves the memory of storing the words.
     *
     * @param string   $text  Decoded text.
     * @param callable $visit Receives the word and its offset.
     *
     * @return void
     */
    private function eachWord(string $text, callable $visit): void
    {
        $callback = static function (array $match) use ($visit): string {
            if (str_contains($match[0][0], '.')) {
                $visit($match[0][0], $match[0][1]);
            }

            return '';
        };
        preg_replace_callback('/[^\s"\'<>(),]++/u', $callback, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * Decode the entities, the escaped slashes and the percent-encoded HTML of some games, without embedded files.
     *
     * An escaped apostrophe between letters does not end a value: it becomes \x01.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return string
     */
    private function decodeText(string $source): string
    {
        $text = preg_replace('#\bdata:[\w/+.;=-]{0,100};base64,[\w+/=%\\\\]*+#i', 'data:', $source) ?? $source;
        $text = preg_replace('/(?<=\pL)(?:\\\\\'|&\#0*39;|&\#x0*27;|&apos;)(?=\pL)/iu', "\x01", $text) ?? $text;
        $text = str_replace('\\/', '/', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if (stripos($text, '%3C') === false) {
            return $text;
        }

        return preg_replace_callback(
            '#[^\s"\'<>]++#',
            static function (array $match): string {
                // Not in the address of another site.
                $address = stristr($match[0], '%3C', true);
                if ($address === false || str_contains($address, '//')) {
                    return $match[0];
                }

                $decoded = rawurldecode($match[0]);
                if (preg_match('//u', $decoded) === 1 && preg_match('/%u[0-9a-f]{4}/i', $decoded) !== 1) {
                    return html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }

                // As escape() of JavaScript writes it: %F3 and %u2019.
                $entities = preg_replace(['/%u([0-9a-f]{4})/i', '/%([89a-f][0-9a-f])/i'], '&#x$1;', $match[0]);
                return html_entity_decode(rawurldecode((string) $entities), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            },
            $text
        ) ?? $text;
    }

    /**
     * Recursively collect string values from decoded JSON properties.
     *
     * @param mixed              $value   Value to inspect.
     * @param array<int, string> $strings Collected strings.
     *
     * @return void
     */
    private function collectStringValues(mixed $value, array &$strings): void
    {
        if (is_string($value)) {
            $strings[] = $value;
            return;
        }

        if (!is_array($value)) {
            return;
        }

        foreach ($value as $nested) {
            $this->collectStringValues($nested, $strings);
        }
    }

    /**
     * Resolve a reference to the canonical path stored in the archive.
     *
     * @param string $candidate Raw asset reference.
     *
     * @return string|null
     */
    private function resolveArchivePath(string $candidate): ?string
    {
        if (array_key_exists($candidate, $this->resolutionCache)) {
            return $this->resolutionCache[$candidate];
        }

        $resolved = $this->resolveArchivePathUncached($candidate);
        $this->resolutionCache[$candidate] = $resolved;

        return $resolved;
    }

    /**
     * Resolve an uncached asset reference against archive entries.
     *
     * @param string $candidate Raw asset reference.
     *
     * @return string|null
     */
    private function resolveArchivePathUncached(string $candidate): ?string
    {
        $candidate = trim($candidate, " \t\n\r\0\x0B\"'");
        $candidate = str_replace('{{context_path}}/', '', $candidate);

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $candidate) === 1) {
            return null;
        }

        $candidate = preg_split('/[?#]/', $candidate, 2)[0] ?? '';
        $candidate = rawurldecode($candidate);
        $normalized = $this->normalizePath($candidate);

        if ($normalized === null) {
            return null;
        }

        $variants = [$normalized];

        if (str_starts_with($normalized, 'resources/')) {
            $variants[] = 'content/' . $normalized;
        } elseif (!str_starts_with($normalized, 'content/')) {
            // eXeLearning 4 uses {{context_path}}/<exportPath>, while v3
            // commonly stored the full content/resources path in references.
            $variants[] = 'content/resources/' . $normalized;
            $variants[] = 'content/' . $normalized;
        }

        foreach (array_unique(array_filter($variants)) as $variant) {
            if (isset($this->archiveLookup[$variant])) {
                return $this->archiveLookup[$variant];
            }
        }

        return null;
    }

    /**
     * Normalize a package path without allowing it to move above the archive root.
     *
     * @param string $path Raw path.
     *
     * @return string|null
     */
    private function normalizePath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = ltrim($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);
                continue;
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            return null;
        }

        return implode('/', $segments);
    }
}
