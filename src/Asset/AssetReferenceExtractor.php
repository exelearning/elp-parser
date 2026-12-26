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

    private const PATH_START = '(?:\{\{context_path\}\}/|/?(?:content|resources)/)';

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
                    foreach ($this->extractBrokenFromString($source) as $candidate) {
                        $key = (string) ($page['id'] ?? '')
                            . '|'
                            . (string) ($idevice['id'] ?? '')
                            . '|'
                            . $candidate;

                        $broken[$key] = [
                            'reference' => $candidate,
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

        $this->eachWord($text, function (string $word) use (&$paths): void {
            $pattern = '/^(?:\{\{context_path\}\}\/)?(.+' . self::EXTENSION . '(?:[?#].*)?)/isu';
            if (preg_match($pattern, $word, $match) === 1) {
                $paths[] = $this->resolveArchivePath($match[1]);
            }
        });

        return array_values(array_unique(array_filter($paths)));
    }

    /**
     * Extract the references of a string to files that are not in the package.
     *
     * Any text that looks like a file name may be a file in use, but a MIME type, a download name, a line of code
     * or a file name in a sentence is not a missing file.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return array<int, string>
     */
    private function extractBrokenFromString(string $source): array
    {
        $paths = [];
        $broken = [];
        $text = $this->replaceWholeNames($this->decodeText($source), $paths, $broken);
        $whole = trim($text);

        $this->eachWord($text, function (string $word, int $offset) use (&$broken, $text, $whole): void {
            $pattern = '#^((?:(?:src|href|poster|data)=)?(?:\{\{context_path\}\}/)?)(.+' . self::NAME_END . '(?:[?\#].*)?)#isu';
            if (preg_match($pattern, $word, $match) !== 1) {
                return;
            }

            [, $prefix, $name] = $match;
            $start = max(0, $offset - 300);
            $before = substr($text, $start, $offset - $start);
            $near = substr($before, -20);
            $isPath = $prefix !== '' || preg_match('#^' . self::PATH_START . '#', $name) === 1;
            if (
                // Another site, a file of the editor (/v4.0.6/files/...), or a page with a file name in its query.
                preg_match('#^[a-z][a-z0-9+.-]*:|^/v\d[\w.-]*/files/|^[^?\#]*\.html?[?\#]#i', $name) === 1
                // The rest of an address of another site that has commas.
                || (!$isPath && str_ends_with($before, ',') && preg_match('#https?://[^\s"\'<>()]*,$#i', $before) === 1)
                // A name alone counts as a value, in an attribute that is not a text, in url() or in srcset.
                || (!$isPath && !str_contains($name, '/') && $word !== $whole && (
                    preg_match('/(?:["\'(=]|(?:\s[\d.]+[wx]|' . self::EXTENSION . '),)\s*$/i', $near) !== 1
                    || preg_match('/\s(?:download|alt|title)\s*=\s*\\\\?["\']$/i', $near) === 1
                ))
            ) {
                return;
            }

            if ($this->resolveArchivePath($name) === null) {
                $broken[] = $name;
            }
        });

        return array_values(array_unique($broken));
    }

    /**
     * Find the names with spaces, quotes or parentheses, which fill a value, an attribute or a url().
     *
     * @param string                  $text   Decoded text.
     * @param array<int, string|null> $paths  Collected archive paths.
     * @param array<int, string>      $broken Collected references to files that are not in the package.
     *
     * @return string The text without them.
     */
    private function replaceWholeNames(string $text, array &$paths, array &$broken = []): string
    {
        foreach (['/[^"]++/', "/[^']++/", '/[^()]++/'] as $pattern) {
            $source = $text;
            $replace = function (array $match) use (&$paths, &$broken, $source): string {
                [$value, $offset] = $match[0];
                $name = trim(strlen($value) < 4096 ? $value : '', " \t\n\r\\");
                if (
                    preg_match('/[\s"\'<>(),]/', $name) !== 1
                    || preg_match('/' . self::NAME_END . '(?:[?#].*)?$/is', $name) !== 1
                ) {
                    return $value;
                }

                $path = $this->resolveArchivePath($name);
                if ($path !== null) {
                    $paths[] = $path;
                    return ' ';
                }

                // Not a name: several in a list, HTML, or strings joined by a script.
                $several = '#.\{\{context_path\}\}|[\s,]' . self::PATH_START . '|' . self::EXTENSION . '[\s,]|,\s|[<>\r\n]|["\']\s*\+|\+\s*["\']#is';
                $before = substr($source, max(0, $offset - 20), min(20, $offset));
                if (
                    preg_match($several, $name) === 1
                    || (preg_match('#^' . self::PATH_START . '#', $name) !== 1
                        && preg_match('/\s(?:src|href|poster|data)\s*=\s*\\\\?["\']$/i', $before) !== 1)
                    || preg_match('#^[a-z][a-z0-9+.-]*:|^/v\d[\w.-]*/files/|^[^?\#]*\.html?[?\#]#i', $name) === 1
                ) {
                    return $value;
                }

                $broken[] = str_replace('{{context_path}}/', '', $name);
                return ' ';
            };
            $text = (string) preg_replace_callback($pattern, $replace, $text, -1, $count, PREG_OFFSET_CAPTURE);
        }

        return $text;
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
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return string
     */
    private function decodeText(string $source): string
    {
        $text = preg_replace('#\bdata:[\w/+.;=-]{0,100};base64,[\w+/=%\\\\]*+#i', 'data:', $source) ?? $source;
        $text = str_replace('\\/', '/', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_replace_callback(
            '#%3C[^\s"\'<>]*+#i',
            static function (array $match): string {
                $decoded = rawurldecode($match[0]);

                return preg_match('//u', $decoded) === 1 ? $decoded : $match[0];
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
