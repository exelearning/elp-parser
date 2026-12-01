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

    $index = json_decode((string) file_get_contents($root . '/index.json'), true);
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
    return getenv('ELPX_TEST_CORPUS') . '/' . $file;
}

/** Corpus codes and the validation codes elp-parser uses for the same finding. */
const CORPUS_CODES = [
    'MISSING_RESOURCE' => ['missing_asset'],
    'ORPHAN_PAGE' => ['missing_parent_page'],
    'DUPLICATE_ID' => ['duplicate_page_id', 'duplicate_idevice_id'],
    'MALFORMED_JSON_PROPERTIES' => ['invalid_idevice_state'],
    'MISSING_NAV_STRUCTURES' => ['missing_nav_structures'],
    'MISSING_PAGE_ID' => ['missing_page_id'],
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
];

/** Where elp-parser's verdict differs from eXeLearning's on purpose: a broken reference or parent is an error. */
const CORPUS_STRICTER = ['edge/missing-resource', 'edge/orphan-parent'];

/** eXeLearning opens these and elp-parser does not yet (#45). */
const CORPUS_NOT_OPENED_YET = ['edge/wrapped-in-folder', 'edge/nested-package'];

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
            if ($expected['fingerprint'] === null || in_array($case['id'], CORPUS_NOT_OPENED_YET, true)) {
                continue;
            }

            $parser = ELPParser::fromFile(corpusFile($case['file']));
            $missing = array_values(array_unique(array_column($parser->getBrokenReferences(), 'reference')));
            sort($missing);

            expect([$case['id'], count($parser->getPages()), count($parser->getIdevices())])
                ->toBe([$case['id'], $expected['pages'], $expected['idevices']]);
            expect([$case['id'], $parser->getOrphanAssets(), $missing])
                ->toBe([$case['id'], $expected['resources']['unused'], $expected['resources']['missing']]);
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

            $unreadable = array_filter(
                $expected['errors'],
                static fn (string $code): bool => preg_match('/^(ZIP_|CONTENT_XML_|XML_|NESTED_|UNSAFE_)/', $code) === 1
            );
            if ($unreadable !== []) {
                expect(static fn () => ELPParser::fromFile(corpusFile($case['file'])))->toThrow(\Exception::class);
                continue;
            }
            if (in_array($case['id'], CORPUS_NOT_OPENED_YET, true)) {
                continue;
            }

            $result = ELPParser::fromFile(corpusFile($case['file']))->validateResult();
            $valid = in_array($case['id'], CORPUS_STRICTER, true) ? false : $expected['valid'];
            expect([$case['id'], $result->isValid()])->toBe([$case['id'], $valid]);

            foreach ($codes as $code) {
                $found = array_filter(CORPUS_CODES[$code] ?? [], static fn (string $ours): bool => $result->has($ours));
                if (isset(CORPUS_CODES[$code])) {
                    expect($found)->not->toBeEmpty("{$case['id']}: $code is not reported");
                }
            }

            if ($case['category'] === 'valid') {
                expect([$case['id'], $result->has('invalid_idevice_state')])->toBe([$case['id'], false]);
            }
        }
    }
);

it(
    'refuses, for now, the packages eXeLearning opens wrapped in a folder or nested in a ZIP (#45)',
    function () {
        if (corpusIndex() === null) {
            $this->markTestSkipped('ELPX_TEST_CORPUS is not set');
        }

        foreach (CORPUS_NOT_OPENED_YET as $id) {
            // When #45 is fixed this fails: move the ids out of CORPUS_NOT_OPENED_YET.
            expect(static fn () => ELPParser::fromFile(corpusFile(str_contains($id, 'nested') ? "$id.zip" : "$id.elpx")))
                ->toThrow(\Exception::class);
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
