<?php

/**
 * Packages wrapped in one folder or nested in a ZIP, opened as eXeLearning opens them (#45).
 *
 * @category Tests
 * @package  ELPParser
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\ElpParser\Tests\Unit;

use Exelearning\Archive\ArchiveLimits;
use Exelearning\ELPParser;
use Exelearning\Exception\ResourceLimitException;
use Exelearning\Exception\UnsupportedFormatException;
use Exelearning\ParserOptions;
use ZipArchive;

/**
 * Write a ZIP with these entries and return its path.
 *
 * @param array<string, string> $entries Entry name => contents.
 *
 * @return string
 */
function wrappedZip(array $entries, string $extension = 'elpx'): string
{
    $path = sys_get_temp_dir() . '/' . uniqid('elp-45-', true) . '.' . $extension;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();

    return $path;
}

/**
 * A minimal one-page project.
 *
 * @return array<string, string>
 */
function wrappedProject(): array
{
    return [
        'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">'
            . '<odeProperties><odeProperty><key>pp_title</key><value>Wrapped</value></odeProperty></odeProperties>'
            . '<odeNavStructures><odeNavStructure><odePageId>p1</odePageId><odeParentPageId></odeParentPageId>'
            . '<pageName>Home</pageName><odeNavStructureOrder>0</odeNavStructureOrder>'
            . '<odePagStructures><odePagStructure><odePageId>p1</odePageId><odeBlockId>b1</odeBlockId>'
            . '<blockName>B</blockName><odePagStructureOrder>0</odePagStructureOrder><odeComponents>'
            . '<odeComponent><odePageId>p1</odePageId><odeBlockId>b1</odeBlockId><odeIdeviceId>i1</odeIdeviceId>'
            . '<odeIdeviceTypeName>text</odeIdeviceTypeName>'
            . '<htmlView><![CDATA[<p><img src="{{context_path}}/content/resources/pic.png" alt="" /></p>]]></htmlView>'
            . '<odeComponentsOrder>0</odeComponentsOrder></odeComponent></odeComponents></odePagStructure>'
            . '</odePagStructures></odeNavStructure></odeNavStructures></ode>',
        'content/resources/pic.png' => 'PNG',
    ];
}

/**
 * The project inside one folder, plus what macOS Finder adds when it compresses a folder.
 *
 * @return array<string, string>
 */
function wrappedInFolder(string $folder = 'my-course-main'): array
{
    $entries = [];
    foreach (wrappedProject() as $name => $contents) {
        $entries["$folder/$name"] = $contents;
    }
    $entries["__MACOSX/$folder/._content.xml"] = 'resource fork';

    return $entries;
}

it(
    'opens a package whose entries all live under one folder',
    function () {
        $path = wrappedZip(wrappedInFolder());

        $parser = ELPParser::fromFile($path);
        expect($parser->getTitle())->toBe('Wrapped');
        expect($parser->getArchiveEntries())->toBe(['content.xml', 'content/resources/pic.png']);
        expect($parser->getMissingAssets())->toBe([]);
        expect($parser->hasEntry('content/resources/pic.png'))->toBeTrue();
        expect($parser->getEntryContents('content/resources/pic.png'))->toBe('PNG');
        expect(ELPParser::inspect($path)['title'])->toBe('Wrapped');

        $out = sys_get_temp_dir() . '/' . uniqid('elp-45-out-', true);
        $parser->extract($out);
        expect(file_get_contents("$out/content/resources/pic.png"))->toBe('PNG');
        expect(is_dir("$out/my-course-main"))->toBeFalse();
        expect(is_dir("$out/__MACOSX"))->toBeFalse();

        unlink($path);
    }
);

it(
    'opens a ZIP whose only package is one .elpx at its root, wrapped or not',
    function () {
        $inner = wrappedZip(wrappedProject());
        $outer = wrappedZip(['course.elpx' => file_get_contents($inner), 'README.txt' => 'Open course.elpx'], 'zip');
        $innerWrapped = wrappedZip(wrappedInFolder());
        $outerWrapped = wrappedZip(['my-course/' . 'course.ELP' => file_get_contents($innerWrapped)], 'zip');

        foreach ([$outer, $outerWrapped] as $path) {
            $parser = ELPParser::fromFile($path);
            expect($parser->getTitle())->toBe('Wrapped');
            expect($parser->getArchiveEntries())->toContain('content.xml');
            expect(ELPParser::inspect($path)['title'])->toBe('Wrapped');
        }

        expect(ELPParser::fromContents((string) file_get_contents($outer), 'zip')->getTitle())->toBe('Wrapped');

        // The nested package's own extension drives the format heuristics, not the ZIP's.
        expect(ELPParser::fromFile($outer)->getSourceExtension())->toBe('elpx');
        expect(ELPParser::inspect($outer)['sourceExtension'])->toBe('elpx');
        expect(ELPParser::fromFile($outerWrapped)->getSourceExtension())->toBe('elp');

        foreach ([$inner, $outer, $innerWrapped, $outerWrapped] as $path) {
            unlink($path);
        }
    }
);

it(
    'refuses a ZIP with several packages, a package nested two levels down, and a nested package over the limits',
    function () {
        $inner = (string) file_get_contents(wrappedZip(wrappedProject()));

        $several = wrappedZip(['a.elpx' => $inner, 'b.elpx' => $inner], 'zip');
        expect(fn () => ELPParser::fromFile($several))
            ->toThrow(UnsupportedFormatException::class, 'more than one eXeLearning package');

        $twoLevels = wrappedZip(['outer.elpx' => (string) file_get_contents(wrappedZip(['inner.elpx' => $inner], 'zip'))], 'zip');
        expect(fn () => ELPParser::fromFile($twoLevels))->toThrow(UnsupportedFormatException::class);

        $limits = new ArchiveLimits(maxEntryBytes: 64);
        $nested = wrappedZip(['course.elpx' => $inner], 'zip');
        expect(fn () => ELPParser::fromFile($nested, new ParserOptions($limits)))->toThrow(ResourceLimitException::class);
    }
);

it(
    'leaves a regular package alone, even when it holds a single folder of resources',
    function () {
        $path = wrappedZip(wrappedProject());
        expect(ELPParser::fromFile($path)->getArchiveEntries())->toBe(['content.xml', 'content/resources/pic.png']);
        unlink($path);
    }
);
