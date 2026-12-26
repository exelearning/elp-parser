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

    private const URL_ATTRIBUTE = '/\b(?:src|href|poster|data)\s*=\s*(?:"([^"]*+)"|\'([^\']*+)\')/iu';

    /** Where a path starts: the prefix, or content/ and resources/ at the start of a value, url() or srcset item. */
    private const PATH_START = '#\{\{context_path\}\}/|(?:^|["\'(]|[wx],)\s*+(?=/?(?:content|resources)/)#iu';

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
                    foreach ($this->extractReferencesFromString($source) as $candidate) {
                        if ($this->resolveArchivePath($candidate) !== null) {
                            continue;
                        }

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
        $paths = [];

        $candidates = array_merge(
            $this->extractCandidatesFromString($source),
            $this->extractReferencesFromString($source)
        );
        foreach ($candidates as $candidate) {
            $path = $this->resolveArchivePath($candidate);
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Extract package-like asset reference candidates from arbitrary text.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return array<int, string>
     */
    private function extractCandidatesFromString(string $source): array
    {
        if ($source === '') {
            return [];
        }

        // Word by word: a single pattern takes quadratic time over a long one. The callback avoids storing them all.
        $candidates = [];
        $pattern = '/^(?:\{\{context_path\}\}\/)?(.+' . self::EXTENSION . '(?:[?#].*)?)/isu';
        $collect = static function (array $word) use (&$candidates, $pattern): string {
            if (!str_contains($word[0], '.') || preg_match($pattern, $word[0], $match) !== 1) {
                return '';
            }

            $candidate = trim($match[1], " \t\n\r\0\x0B\"'");
            if ($candidate === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $candidate) === 1) {
                return '';
            }

            $candidates[] = $candidate;
            return '';
        };
        preg_replace_callback('/[^\s"\'<>(),]++/u', $collect, $this->decodeText($source));

        return array_values(array_unique($candidates));
    }

    /**
     * Extract the texts that can only be a reference to a package file.
     *
     * extractCandidatesFromString() takes any text that looks like a file name, which is right to find the
     * files in use, but a MIME type, a download name or a line of code is not a missing file.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return array<int, string>
     */
    private function extractReferencesFromString(string $source): array
    {
        $source = $this->decodeText($source);
        $isFile = static function (string $path): bool {
            // Another site, or a file of the editor (/v4.0.6/files/...), is not a file of the package.
            return preg_match('#^(?:[a-z][a-z0-9+.-]*:|/(?!(?:content|resources)/))#i', $path) !== 1
                && preg_match('#^[^?\#]+' . self::EXTENSION . '(?:[?\#].*)?$#isu', $path) === 1;
        };
        $found = [];

        // A JSON value that is one path as a whole: the name may have any character.
        $path = trim(str_replace('{{context_path}}/', '', $source));
        if (
            preg_match('#^\s*(?:\{\{context_path\}\}/|/?(?:content|resources)/)[^<>"\r\n]+$#', $source) === 1
            && preg_match_all('#\{\{context_path\}\}/|(?:^|,)\s*/?(?:content|resources)/#', $source) === 1
            && $isFile($path)
        ) {
            return [$path];
        }

        // The attributes that hold a URL: the whole value is the name. The others stay for the next search.
        $source = (string) preg_replace_callback(
            self::URL_ATTRIBUTE,
            static function (array $match) use (&$found, $isFile): string {
                $path = trim(str_replace('{{context_path}}/', '', $match[2] ?? $match[1]));
                if (!$isFile($path)) {
                    return $match[0];
                }
                $found[] = $path;

                return ' ';
            },
            $source
        );

        // Anywhere else (CSS, srcset, scripts), from the start of a path to the first extension that ends a name.
        foreach (array_slice((array) preg_split(self::PATH_START, $source), 1) as $text) {
            $text = substr((string) $text, 0, strcspn((string) $text, "\"'<>)\\\r\n"));
            $text = (string) preg_replace('/\s[\d.]+[wx]\s*(?:,.*)?$/isu', '', $text);
            if (preg_match('#^[^?\#]*?' . self::EXTENSION . '(?!\w|[.-]\w)#iu', $text, $match) === 1) {
                $found[] = $match[0];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Decode the HTML entities of a text, without its embedded files: they can be very large.
     *
     * @param string $source HTML, CSS, JSON value, or other text.
     *
     * @return string
     */
    private function decodeText(string $source): string
    {
        $source = preg_replace('#\bdata:[\w/+.;=-]{0,100};base64,[\w+/=%]*+#i', 'data:', $source) ?? $source;

        return html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
