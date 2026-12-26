<?php

/**
 * ArchiveReader.php
 *
 * PHP Version 8.0
 *
 * @category Parser
 * @package  Exelearning
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\Archive;

use Exelearning\Exception\InvalidArchiveException;
use Exelearning\Exception\ResourceLimitException;
use Exelearning\Exception\UnsafeArchiveException;
use Exelearning\Exception\UnsupportedFormatException;
use ZipArchive;

/**
 * Read and safely extract ZIP-based eXeLearning project files.
 *
 * @category Parser
 * @package  Exelearning
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */
class ArchiveReader
{
    private const ZIP_OPSYS_UNIX = 3;

    /** Folder every entry lives under (GitHub "Download ZIP", a compressed folder), stripped from names. */
    private string $prefix = '';

    /** Entry names as the package sees them, once the layout is resolved. */
    private ?array $entries = null;

    /** Temporary copy of a package nested in this ZIP, read instead of it. */
    private ?string $nestedFile = null;

    /** Extension of the nested package (elp or elpx), lower case. */
    private ?string $nestedExtension = null;

    /**
     * @param string        $filePath Project archive path.
     * @param ArchiveLimits $limits   Resource limits.
     */
    public function __construct(
        private string $filePath,
        private ArchiveLimits $limits
    ) {
    }

    /**
     * Remove the temporary copy of a nested package.
     */
    public function __destruct()
    {
        if ($this->nestedFile !== null) {
            @unlink($this->nestedFile);
        }
    }

    /**
     * Validate the archive and return its entry names.
     *
     * Packages are found the way eXeLearning finds them: when there is no content.xml or contentv3.xml at
     * the root, a single top-level folder is stripped from every name (macOS __MACOSX/ and ._* entries are
     * ignored), and a ZIP whose only package is one .elp/.elpx at its root is read in its place, one level
     * down at most.
     *
     * @return array<int, string>
     */
    public function inspect(): array
    {
        if ($this->entries === null) {
            // Set first: copying out a nested package reads entries through this reader again.
            $this->entries = [];
            try {
                $this->entries = $this->resolveLayout();
            } catch (\Throwable $exception) {
                $this->entries = null;
                throw $exception;
            }
        }

        return $this->entries;
    }

    /**
     * Find where the package is in the archive: at its root, under one folder or nested in it.
     *
     * @return array<int, string>
     */
    private function resolveLayout(): array
    {
        $names = $this->inspectArchive();
        $hasContent = static fn (array $list): bool => in_array('content.xml', $list, true)
            || in_array('contentv3.xml', $list, true);

        if (!$hasContent($names)) {
            $kept = array_values(array_filter($names, fn (string $name): bool => !self::isOsMetadata($name)));
            $top = strstr($kept[0] ?? '', '/', true);
            if (is_string($top) && $top !== '') {
                $inFolder = array_filter($kept, static fn (string $name): bool => str_starts_with($name, $top . '/'));
                if (count($inFolder) === count($kept)) {
                    $this->prefix = $top . '/';
                }
            }
        }

        $entries = [];
        foreach ($names as $name) {
            if (self::isOsMetadata($name) || !str_starts_with($name, $this->prefix)) {
                continue;
            }
            $entry = substr($name, strlen($this->prefix));
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }

        if ($hasContent($entries) || $this->nestedFile !== null) {
            return $entries;
        }

        $packages = array_values(array_filter(
            $entries,
            static fn (string $entry): bool => preg_match('/^[^\/]+\.elpx?$/i', $entry) === 1
        ));
        if (count($packages) > 1) {
            throw new UnsupportedFormatException(
                'The ZIP holds more than one eXeLearning package: extract the one to open.'
            );
        }
        if ($packages === []) {
            return $entries;
        }

        // One package inside: copy it out under the same limits and safety checks, and read it instead.
        $nested = tempnam(sys_get_temp_dir(), 'elp-nested-');
        if ($nested === false) {
            throw new InvalidArchiveException('Unable to create a temporary file for the nested package.');
        }
        $this->nestedFile = $nested;
        $this->nestedExtension = strtolower(pathinfo($packages[0], PATHINFO_EXTENSION));
        $this->extractEntry($packages[0], $nested);
        $this->filePath = $nested;
        $this->prefix = '';

        return $this->resolveLayout();
    }

    /**
     * The extension of the package nested in the ZIP and read in its place (elp or elpx), or null when the
     * archive is the package itself.
     *
     * @return string|null
     */
    public function nestedExtension(): ?string
    {
        $this->inspect();

        return $this->nestedExtension;
    }

    /**
     * Files operating systems add when they compress a folder: macOS's __MACOSX/ and ._ AppleDouble files.
     *
     * @param string $name Entry name.
     *
     * @return bool
     */
    private static function isOsMetadata(string $name): bool
    {
        return str_starts_with($name, '__MACOSX/') || str_starts_with(basename($name), '._');
    }

    /**
     * The name of a package entry in the archive.
     *
     * @param string $entryName Entry name as the package sees it.
     *
     * @return string
     */
    private function archiveName(string $entryName): string
    {
        $this->inspect();

        return $this->prefix . $entryName;
    }

    /**
     * Validate the archive itself and return its raw entry names.
     *
     * @return array<int, string>
     */
    private function inspectArchive(): array
    {
        $zip = $this->openArchive();

        try {
            if ($zip->numFiles > $this->limits->maxEntries) {
                throw new ResourceLimitException('ZIP archive contains too many entries.');
            }

            $entries = [];
            $seen = [];
            $totalBytes = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat) || !isset($stat['name'])) {
                    throw new InvalidArchiveException('Unable to inspect ZIP entry.');
                }

                $entryName = (string) $stat['name'];
                $this->assertSafeEntryName($entryName);
                $this->assertNotSymlink($zip, $index, $entryName);

                if (isset($seen[$entryName])) {
                    throw new InvalidArchiveException('Duplicate ZIP entry detected: ' . $entryName);
                }

                $seen[$entryName] = true;
                $entries[] = $entryName;

                if (str_ends_with($entryName, '/')) {
                    continue;
                }

                $size = max(0, (int) ($stat['size'] ?? 0));
                $compressedSize = max(0, (int) ($stat['comp_size'] ?? 0));

                if ($size > $this->limits->maxEntryBytes) {
                    throw new ResourceLimitException('ZIP entry exceeds the configured size limit: ' . $entryName);
                }

                $totalBytes += $size;
                if ($totalBytes > $this->limits->maxTotalBytes) {
                    throw new ResourceLimitException('ZIP archive exceeds the configured total size limit.');
                }

                if ($size > 0) {
                    $ratio = $size / max(1, $compressedSize);
                    if ($ratio > $this->limits->maxCompressionRatio) {
                        throw new ResourceLimitException(
                            'ZIP entry exceeds the configured compression ratio limit: ' . $entryName
                        );
                    }
                }
            }

            return $entries;
        } finally {
            $zip->close();
        }
    }

    /**
     * Read one archive entry with a hard byte limit.
     *
     * @param string   $entryName Entry name.
     * @param int|null $maxBytes  Optional byte limit.
     *
     * @return string
     */
    public function readEntry(string $entryName, ?int $maxBytes = null): string
    {
        $limit = $maxBytes ?? $this->limits->maxEntryBytes;
        $archiveName = $this->archiveName($entryName);
        $zip = $this->openArchive();

        try {
            $index = $zip->locateName($archiveName);
            if ($index === false) {
                throw new InvalidArchiveException('ZIP entry not found: ' . $entryName);
            }

            $stat = $zip->statIndex($index);
            if (is_array($stat) && (int) ($stat['size'] ?? 0) > $limit) {
                throw new ResourceLimitException('ZIP entry exceeds the configured read limit: ' . $entryName);
            }

            $stream = $zip->getStream($archiveName);
            if ($stream === false) {
                throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
            }

            try {
                return $this->readStreamWithLimit($stream, $limit, $entryName);
            } finally {
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Hash the complete archive file.
     *
     * @param string $algorithm Hash algorithm.
     *
     * @return string
     */
    public function hashArchive(string $algorithm = 'sha256'): string
    {
        $this->assertHashAlgorithm($algorithm);
        $this->inspect(); // a nested package is hashed, not the ZIP around it

        $hash = hash_file($algorithm, $this->filePath);
        if ($hash === false) {
            throw new InvalidArchiveException('Unable to hash project archive.');
        }

        return $hash;
    }

    /**
     * Hash one ZIP entry without loading it entirely into memory.
     *
     * @param string $entryName Entry name.
     * @param string $algorithm Hash algorithm.
     *
     * @return string
     */
    public function hashEntry(
        string $entryName,
        string $algorithm = 'sha256'
    ): string {
        $this->assertHashAlgorithm($algorithm);
        $archiveName = $this->archiveName($entryName);
        $zip = $this->openArchive();

        try {
            $index = $zip->locateName($archiveName);
            if ($index === false) {
                throw new InvalidArchiveException('ZIP entry not found: ' . $entryName);
            }

            $stat = $zip->statIndex($index);
            if (
                is_array($stat)
                && (int) ($stat['size'] ?? 0) > $this->limits->maxEntryBytes
            ) {
                throw new ResourceLimitException(
                    'ZIP entry exceeds the configured read limit: ' . $entryName
                );
            }

            $stream = $zip->getStream($archiveName);
            if ($stream === false) {
                throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
            }

            $context = hash_init($algorithm);
            $read = 0;

            try {
                while (!feof($stream)) {
                    $chunk = fread($stream, 1048576);
                    if ($chunk === false) {
                        throw new InvalidArchiveException(
                            'Unable to read ZIP entry: ' . $entryName
                        );
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    $read += strlen($chunk);
                    if ($read > $this->limits->maxEntryBytes) {
                        throw new ResourceLimitException(
                            'ZIP entry exceeds the configured read limit: ' . $entryName
                        );
                    }

                    hash_update($context, $chunk);
                }
            } finally {
                fclose($stream);
            }

            return hash_final($context);
        } finally {
            $zip->close();
        }
    }

    /**
     * Determine whether an archive entry exists.
     *
     * @param string $entryName Entry name.
     *
     * @return bool
     */
    public function hasEntry(string $entryName): bool
    {
        $archiveName = $this->archiveName($entryName);
        $zip = $this->openArchive();

        try {
            return $zip->locateName($archiveName) !== false;
        } finally {
            $zip->close();
        }
    }

    /**
     * Copy one archive entry to a writable PHP stream.
     *
     * @param string        $entryName Entry name.
     * @param resource      $output    Writable stream.
     * @param int|null      $maxBytes  Optional byte limit.
     *
     * @return int Number of bytes written.
     */
    public function copyEntryToStream(
        string $entryName,
        $output,
        ?int $maxBytes = null
    ): int {
        if (!is_resource($output)) {
            throw new InvalidArchiveException('Output must be a writable stream resource.');
        }

        $limit = $maxBytes ?? $this->limits->maxEntryBytes;
        $archiveName = $this->archiveName($entryName);
        $zip = $this->openArchive();

        try {
            $index = $zip->locateName($archiveName);
            if ($index === false) {
                throw new InvalidArchiveException('ZIP entry not found: ' . $entryName);
            }

            $this->assertSafeEntryName($archiveName);
            $this->assertNotSymlink($zip, $index, $archiveName);

            $stat = $zip->statIndex($index);
            if (is_array($stat) && (int) ($stat['size'] ?? 0) > $limit) {
                throw new ResourceLimitException(
                    'ZIP entry exceeds the configured read limit: ' . $entryName
                );
            }

            $stream = $zip->getStream($archiveName);
            if ($stream === false) {
                throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
            }

            $written = 0;

            try {
                while (!feof($stream)) {
                    $remaining = $limit - $written + 1;
                    if ($remaining <= 0) {
                        break;
                    }

                    $chunk = fread($stream, min(1048576, $remaining));
                    if ($chunk === false) {
                        throw new InvalidArchiveException(
                            'Unable to read ZIP entry: ' . $entryName
                        );
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    $written += strlen($chunk);
                    if ($written > $limit) {
                        throw new ResourceLimitException(
                            'ZIP entry exceeds the configured read limit: ' . $entryName
                        );
                    }

                    $this->writeAll($output, $chunk, $entryName);
                }
            } finally {
                fclose($stream);
            }

            return $written;
        } finally {
            $zip->close();
        }
    }

    /**
     * Extract one archive entry to an explicit filesystem path.
     *
     * @param string $entryName       Entry name.
     * @param string $destinationPath Destination file path.
     * @param int|null $maxBytes      Optional byte limit.
     *
     * @return void
     */
    public function extractEntry(
        string $entryName,
        string $destinationPath,
        ?int $maxBytes = null
    ): void {
        $directory = dirname($destinationPath);

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new InvalidArchiveException('Unable to create destination directory.');
        }

        if (is_link($destinationPath)) {
            throw new UnsafeArchiveException('Unsafe extraction target detected: ' . $destinationPath);
        }

        $output = fopen($destinationPath, 'wb');
        if ($output === false) {
            throw new InvalidArchiveException('Unable to open destination file.');
        }

        try {
            $this->copyEntryToStream($entryName, $output, $maxBytes);
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($destinationPath);
            throw $exception;
        }

        fclose($output);
    }

    /**
     * Extract all entries while preserving configured resource limits.
     *
     * @param string $destinationPath Destination directory.
     *
     * @return void
     */
    public function extract(string $destinationPath): void
    {
        $this->inspect();

        if (!file_exists($destinationPath) && !mkdir($destinationPath, 0755, true) && !is_dir($destinationPath)) {
            throw new InvalidArchiveException('Unable to create destination directory.');
        }

        $destinationRoot = realpath($destinationPath);
        if ($destinationRoot === false) {
            throw new InvalidArchiveException('Unable to resolve destination directory.');
        }

        $zip = $this->openArchive();
        $totalWritten = 0;

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $archiveName = $zip->getNameIndex($index);
                if ($archiveName === false) {
                    continue;
                }

                $this->assertSafeEntryName($archiveName);
                $this->assertNotSymlink($zip, $index, $archiveName);

                // Only the package: not the folder around it, nor what the OS added when compressing.
                if (self::isOsMetadata($archiveName) || !str_starts_with($archiveName, $this->prefix)) {
                    continue;
                }
                $entryName = substr($archiveName, strlen($this->prefix));
                if ($entryName === '') {
                    continue;
                }

                $targetPath = $destinationRoot
                    . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $entryName);

                if (str_ends_with($entryName, '/')) {
                    $this->createSafeDirectory($targetPath, $destinationRoot);
                    continue;
                }

                $targetDir = dirname($targetPath);
                $this->createSafeDirectory($targetDir, $destinationRoot);

                if (is_link($targetPath)) {
                    throw new UnsafeArchiveException('Unsafe extraction target detected: ' . $entryName);
                }

                $stream = $zip->getStream($archiveName);
                if ($stream === false) {
                    throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
                }

                $output = fopen($targetPath, 'wb');
                if ($output === false) {
                    fclose($stream);
                    throw new InvalidArchiveException('Unable to extract ZIP entry: ' . $entryName);
                }

                $entryWritten = 0;

                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 1048576);
                        if ($chunk === false) {
                            throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
                        }

                        if ($chunk === '') {
                            continue;
                        }

                        $entryWritten += strlen($chunk);
                        $totalWritten += strlen($chunk);

                        if ($entryWritten > $this->limits->maxEntryBytes) {
                            throw new ResourceLimitException(
                                'ZIP entry exceeds the configured size limit: ' . $entryName
                            );
                        }

                        if ($totalWritten > $this->limits->maxTotalBytes) {
                            throw new ResourceLimitException(
                                'ZIP archive exceeds the configured total size limit.'
                            );
                        }

                        if (fwrite($output, $chunk) === false) {
                            throw new InvalidArchiveException('Unable to extract ZIP entry: ' . $entryName);
                        }
                    }
                } finally {
                    fclose($stream);
                    fclose($output);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Validate a requested hash algorithm.
     *
     * @param string $algorithm Hash algorithm.
     *
     * @return void
     */
    private function assertHashAlgorithm(string $algorithm): void
    {
        if (!in_array($algorithm, hash_algos(), true)) {
            throw new InvalidArchiveException(
                'Unsupported hash algorithm: ' . $algorithm
            );
        }
    }

    /**
     * Open the configured ZIP archive.
     *
     * @return ZipArchive
     */
    private function openArchive(): ZipArchive
    {
        if (!file_exists($this->filePath)) {
            throw new InvalidArchiveException('File does not exist.');
        }

        $zip = new ZipArchive();
        clearstatcache(true, $this->filePath);
        // ZipArchive takes an empty file for an empty ZIP, and deletes it when closing.
        if (filesize($this->filePath) === 0 || $zip->open($this->filePath, ZipArchive::RDONLY) !== true) {
            throw new InvalidArchiveException('The file is not a valid ZIP file.');
        }

        return $zip;
    }

    /**
     * Validate an archive path before any filesystem operation.
     *
     * @param string $entryName ZIP entry name.
     *
     * @return void
     */
    private function assertSafeEntryName(string $entryName): void
    {
        if (
            $entryName === ''
            || str_contains($entryName, "\0")
            || str_starts_with($entryName, '/')
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $entryName) === 1
        ) {
            throw new UnsafeArchiveException('Unsafe ZIP entry detected: ' . $entryName);
        }

        foreach (preg_split('#[\/\\\\]+#', $entryName) ?: [] as $segment) {
            if ($segment === '..') {
                throw new UnsafeArchiveException('Unsafe ZIP entry detected: ' . $entryName);
            }
        }
    }

    /**
     * Reject Unix symlink entries stored in ZIP metadata.
     *
     * @param ZipArchive $zip       ZIP archive.
     * @param int        $index     Entry index.
     * @param string     $entryName Entry name.
     *
     * @return void
     */
    private function assertNotSymlink(ZipArchive $zip, int $index, string $entryName): void
    {
        if (!method_exists($zip, 'getExternalAttributesIndex')) {
            return;
        }

        $opsys = 0;
        $attributes = 0;

        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
            return;
        }

        $fileType = ($attributes >> 16) & 0170000;
        if ($opsys === self::ZIP_OPSYS_UNIX && $fileType === 0120000) {
            throw new UnsafeArchiveException('Unsafe ZIP symlink detected: ' . $entryName);
        }
    }

    /**
     * Read a stream without allowing it to exceed a byte limit.
     *
     * @param resource $stream    Input stream.
     * @param int      $limit     Maximum bytes.
     * @param string   $entryName Entry name for diagnostics.
     *
     * @return string
     */
    private function readStreamWithLimit($stream, int $limit, string $entryName): string
    {
        $contents = '';

        while (!feof($stream)) {
            $remaining = $limit - strlen($contents) + 1;
            if ($remaining <= 0) {
                break;
            }

            $chunk = fread($stream, min(1048576, $remaining));
            if ($chunk === false) {
                throw new InvalidArchiveException('Unable to read ZIP entry: ' . $entryName);
            }

            $contents .= $chunk;

            if (strlen($contents) > $limit) {
                throw new ResourceLimitException('ZIP entry exceeds the configured read limit: ' . $entryName);
            }
        }

        return $contents;
    }

    /**
     * Create or validate a directory inside the extraction root.
     *
     * @param string $directory       Directory to create or validate.
     * @param string $destinationRoot Canonical extraction root.
     *
     * @return void
     */
    private function createSafeDirectory(string $directory, string $destinationRoot): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new InvalidArchiveException('Unable to create directory during extraction.');
        }

        $resolved = realpath($directory);
        if ($resolved === false || !$this->isPathWithinRoot($resolved, $destinationRoot)) {
            throw new UnsafeArchiveException('Unsafe extraction directory detected.');
        }
    }

    /**
     * Check whether a canonical path is located inside the destination root.
     *
     * @param string $path Path to check.
     * @param string $root Extraction root.
     *
     * @return bool
     */
    private function isPathWithinRoot(string $path, string $root): bool
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        $root = rtrim($root, DIRECTORY_SEPARATOR);

        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $root = strtolower($root);
        }

        return $path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * Write the complete buffer to a stream.
     *
     * @param resource $stream    Output stream
     * @param string   $contents  Buffer to write
     * @param string   $entryName Archive entry name for error reporting
     *
     * @return void
     */
    private function writeAll($stream, string $contents, string $entryName): void
    {
        $length = strlen($contents);
        $written = 0;

        while ($written < $length) {
            $result = fwrite($stream, substr($contents, $written));
            if ($result === false || $result === 0) {
                throw new InvalidArchiveException('Unable to extract ZIP entry: ' . $entryName);
            }

            $written += $result;
        }
    }
}
