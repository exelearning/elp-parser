<?php

/**
 * The shared corpus of .elpx packages (https://github.com/ateeducacion/elpx-test-corpus), with the
 * results each package is expected to give. CI checks it out at a fixed tag and sets ELPX_TEST_CORPUS
 * to its corpus/ folder; without it these tests are skipped.
 *
 * @category Tests
 * @package  ELPParser
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\ElpParser\Tests\Unit;

use Exelearning\Diff\ProjectDiffer;
use Exelearning\ELPParser;
use Exelearning\Exception\InvalidArchiveException;
use Exelearning\Exception\InvalidXmlException;
use Exelearning\Exception\UnsafeArchiveException;
use Exelearning\Exception\UnsupportedFormatException;

/**
 * The corpus index, or null when ELPX_TEST_CORPUS is not set.
 *
 * @return array<string, mixed>|null
 */
function corpusIndex(): ?array
{
    $root = getenv('ELPX_TEST_CORPUS');
    if ($root === false || $root === '') {
        return null;
    }

    $file = $root . '/index.json';
    if (!is_file($file)) {
        throw new \RuntimeException("ELPX_TEST_CORPUS=$root: no index.json there; point it at the corpus/ folder");
    }
    $index = json_decode((string) file_get_contents($file), true);
    expect($index)->toBeArray();
    expect($index['schemaVersion'])->toBe(1);

    return $index;
}

/**
 * Path of a corpus file.
 *
 * @param string $file Path under corpus/.
 *
 * @return string
 */
function corpusFile(string $file): string
{
    $path = getenv('ELPX_TEST_CORPUS') . '/' . $file;
    expect(is_file($path))->toBeTrue("$path does not exist");

    return $path;
}

/**
 * The case with this id, which must exist.
 *
 * @param array<string, mixed> $index Corpus index.
 * @param string               $id    Case id.
 *
 * @return array<string, mixed>
 */
function corpusCase(array $index, string $id): array
{
    foreach ($index['cases'] as $case) {
        if ($case['id'] === $id) {
            return $case;
        }
    }
    throw new \RuntimeException("$id is not in the corpus");
}

/** Corpus codes and the validation codes elp-parser uses for the same finding. */
const CORPUS_CODES = [
    'MISSING_RESOURCE' => ['missing_asset'],
    'ORPHAN_PAGE' => ['missing_parent_page'],
    'DUPLICATE_ID' => ['duplicate_page_id', 'duplicate_idevice_id'],
    'MALFORMED_JSON_PROPERTIES' => ['invalid_idevice_state'],
    'MISSING_NAV_STRUCTURES' => ['missing_nav_structures'],
    'MISSING_PAGE_ID' => ['missing_page_id'],
    'BROKEN_INTERNAL_LINK' => ['broken_internal_link'],
    'MISSING_ROOT' => ['missing_nav_structures'],
    'PAGE_CYCLE' => ['page_hierarchy_cycle'],
];

/** Corpus codes elp-parser does not report, and why. A code in neither list fails the test. */
const CORPUS_CODES_IGNORED = [
    'UNUSED_RESOURCE' => 'exposed as getOrphanAssets(), checked against the expected list instead',
    'DUPLICATE_RESOURCE' => 'not checked by validate()',
    'CASE_COLLISION' => 'not checked by validate()',
    'NO_PAGES' => 'an empty project is valid',
    'MISSING_BLOCK_PAGE_ID' => 'reported as missing_page_id for the page',
    'MISSING_COMP_PAGE_ID' => 'reported as missing_page_id for the page',
    'ZIP_INVALID' => 'the parser throws',
    'CONTENT_XML_MISSING' => 'the parser throws',
    'XML_MALFORMED' => 'the parser throws',
    'NESTED_PACKAGE_AMBIGUOUS' => 'the parser throws',
    'UNSAFE_PATH' => 'the parser throws',
    'ZIP_ENCRYPTED' => 'the parser throws',
    'DUPLICATE_ENTRY' => 'the parser throws',
    'ENCODING_MISMATCH' => 'the parser throws',
    'EMPTY_RESOURCE' => 'not checked by validate()',
    'EXTERNAL_ENTITY' => 'not checked by validate()',
    'INSECURE_REMOTE' => 'not checked by validate()',
    'LOCAL_FILE_REFERENCE' => 'not checked by validate()',
    'MISSING_BLOCK_ID' => 'not checked by validate()',
    'MISSING_COMP_BLOCK_ID' => 'not checked by validate()',
    'MISSING_IDEVICE_ID' => 'not checked by validate()',
    'MISSING_IDEVICE_TYPE' => 'not checked by validate()',
    'RESOURCE_CORRUPTED' => 'not checked by validate()',
    'RESOURCE_TYPE_MISMATCH' => 'not checked by validate()',
];

/** The exception each kind of unreadable file must raise. */
const CORPUS_EXCEPTIONS = [
    'ZIP_INVALID' => InvalidArchiveException::class,
    'CONTENT_XML_MISSING' => UnsupportedFormatException::class,
    'XML_MALFORMED' => InvalidXmlException::class,
    'NESTED_PACKAGE_AMBIGUOUS' => UnsupportedFormatException::class,
    'UNSAFE_PATH' => UnsafeArchiveException::class,
    'ZIP_ENCRYPTED' => InvalidArchiveException::class,
    'DUPLICATE_ENTRY' => InvalidArchiveException::class,
    'ENCODING_MISMATCH' => InvalidXmlException::class,
];

/**
 * Findings elp-parser reports on its own, about how complete a package is rather than about the corpus's
 * defects: the corpus packages carry content.xml and resources but no theme, libraries or runtimes.
 */
const CORPUS_OWN_FINDINGS = [
    'possible_missing_asset','missing_idevice_runtime', 'missing_v4_baseline_file', 'missing_v4_baseline_directory'];

/** Where elp-parser's verdict differs from eXeLearning's on purpose: a broken reference, parent or link is an error. */
const CORPUS_STRICTER = ['edge/missing-resource', 'edge/orphan-parent', 'edge/broken-internal-link'];

/** Correct packages with a game whose state elp-parser cannot decode yet: it warns with invalid_idevice_state. */
const CORPUS_UNDECODED = ['valid/all-idevices', 'valid/oa-con-evaluacion', 'valid/game-trivial-video'];

/** Invalid packages validate() accepts: it does not check what is wrong in them. */
const CORPUS_LAXER = [
    'invalid/corrupted-resource',
    'invalid/external-entity',
    'invalid/missing-block-and-idevice-ids',
    'invalid/missing-idevice-type',
];


it(
    'opens every package eXeLearning opens, and agrees on its structure and resources',
    function () {
        $index = corpusIndex();
        if ($index === null) {
            $this->markTestSkipped('ELPX_TEST_CORPUS is not set');
        }

        $checked = 0;
        foreach ($index['cases'] as $case) {
            $expected = $case['expected'];
            $refused = array_intersect(array_keys(CORPUS_EXCEPTIONS), $expected['errors']);
            if ($expected['fingerprint'] === null || $refused !== []) {
                continue;
            }

            $parser = ELPParser::fromFile(corpusFile($case['file']));
            $missing = $parser->getMissingAssets();

            expect([$case['id'], count($parser->getPages()), count($parser->getIdevices())])
                ->toBe([$case['id'], $expected['pages'], $expected['idevices']]);
            // getOrphanAssets() lists media files only, and also those of the theme and the iDevices.
            $orphans = array_filter(
                $parser->getOrphanAssets(),
                static fn (string $path): bool => str_starts_with($path, 'content/resources/')
            );
            $unused = array_filter(
                $expected['resources']['unused'],
                static fn (string $path): bool => preg_match('/\.(css|js|html)$/', $path) !== 1
            );
            expect([$case['id'], array_values($orphans), $missing])
                ->toBe([$case['id'], array_values($unused), $expected['resources']['missing']]);
            $checked++;
        }

        expect($checked)->toBeGreaterThan(25);
    }
);

it(
    'gives the expected verdict and findings',
    function () {
        $index = corpusIndex();
        if ($index === null) {
            $this->markTestSkipped('ELPX_TEST_CORPUS is not set');
        }

        foreach ($index['cases'] as $case) {
            $expected = $case['expected'];
            $codes = array_merge($expected['errors'], $expected['warnings']);
            foreach ($codes as $code) {
                expect(array_key_exists($code, CORPUS_CODES) || array_key_exists($code, CORPUS_CODES_IGNORED))
                    ->toBeTrue("{$case['id']}: corpus code $code is neither mapped nor ignored");
            }

            $unreadable = array_values(array_intersect(array_keys(CORPUS_EXCEPTIONS), $expected['errors']));
            if ($unreadable !== []) {
                $path = corpusFile($case['file']);
                expect(static fn () => ELPParser::fromFile($path))->toThrow(CORPUS_EXCEPTIONS[$unreadable[0]]);
                continue;
            }

            $result = ELPParser::fromFile(corpusFile($case['file']))->validateResult();
            $valid = match (true) {
                in_array($case['id'], CORPUS_STRICTER, true) => false,
                in_array($case['id'], CORPUS_LAXER, true) => true,
                default => $expected['valid'],
            };
            expect([$case['id'], $result->isValid()])->toBe([$case['id'], $valid]);

            foreach ($codes as $code) {
                $found = array_filter(CORPUS_CODES[$code] ?? [], static fn (string $ours): bool => $result->has($ours));
                if (isset(CORPUS_CODES[$code])) {
                    expect($found)->not->toBeEmpty("{$case['id']}: $code is not reported");
                }
            }

            // Nothing beyond what the corpus expects, apart from elp-parser's own completeness findings.
            $allowed = array_merge(CORPUS_OWN_FINDINGS, ...array_map(static fn (string $code): array => CORPUS_CODES[$code] ?? [], $codes));
            if (in_array($case['id'], CORPUS_UNDECODED, true)) {
                $allowed[] = 'invalid_idevice_state';
            }
            $reported = array_map(
                static fn ($diagnostic): string => $diagnostic->getCode(),
                array_merge($result->errors(), $result->warnings())
            );
            expect([$case['id'], array_values(array_unique(array_diff($reported, $allowed)))])->toBe([$case['id'], []]);
        }
    }
);

it(
    'opens the packages eXeLearning opens wrapped in a folder or nested in a ZIP (#45)',
    function () {
        $index = corpusIndex();
        if ($index === null) {
            $this->markTestSkipped('ELPX_TEST_CORPUS is not set');
        }

        // Every id this suite names exists, so a renamed case cannot drop out of these lists unseen.
        foreach ([...CORPUS_STRICTER, ...CORPUS_LAXER, ...CORPUS_UNDECODED] as $id) {
            corpusCase($index, $id);
        }
        foreach (['edge/wrapped-in-folder', 'edge/nested-package'] as $id) {
            $case = corpusCase($index, $id);
            $parser = ELPParser::fromFile(corpusFile($case['file']));
            expect([$id, count($parser->getPages()), $parser->getOrphanAssets()])
                ->toBe([$id, $case['expected']['pages'], $case['expected']['resources']['unused']]);
        }
    }
);

it(
    'reports a change in every pair whose content differs, and none when only the ZIP differs',
    function () {
        $index = corpusIndex();
        if ($index === null) {
            $this->markTestSkipped('ELPX_TEST_CORPUS is not set');
        }

        $differ = new ProjectDiffer();
        foreach ($index['pairs'] as $pair) {
            $diff = $differ->diff(
                ELPParser::fromFile(corpusFile($pair['base'])),
                ELPParser::fromFile(corpusFile($pair['file']))
            );
            // The content fingerprint includes the bytes of the resources: a recompressed file is a change.
            $changed = !$pair['expected']['equal'] || $pair['expected']['filesChanged'] !== [];
            expect([$pair['id'], $diff['changed']])->toBe([$pair['id'], $changed]);
        }
    }
);
