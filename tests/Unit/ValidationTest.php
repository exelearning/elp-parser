<?php

/**
 * Tests for package and schema validation.
 *
 * @category Tests
 * @package  ELPParser
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\ElpParser\Tests\Unit;

use Exelearning\ELPParser;
use Exelearning\Exception\InvalidArchiveException;
use Exelearning\Validation\SchemaValidator;
use RuntimeException;
use ZipArchive;

/**
 * Create a deliberately inconsistent modern package.
 *
 * @return string
 */
function createValidationFixture(string $html = '<img src="{{context_path}}/missing.jpg">'): string
{
    $temporaryFile = tempnam(sys_get_temp_dir(), 'elp-validation-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Unable to create temporary file.');
    }

    @unlink($temporaryFile);
    $archivePath = $temporaryFile . '.elpx';

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">
  <odeResources>
    <odeResource><key>odeId</key><value>20260919190000ABCDEF</value></odeResource>
    <odeResource><key>odeVersionId</key><value>20260919190100FEDCBA</value></odeResource>
    <odeResource><key>exe_version</key><value>3.0</value></odeResource>
  </odeResources>
  <odeProperties>
    <odeProperty><key>pp_title</key><value>Validation fixture</value></odeProperty>
  </odeProperties>
  <odeNavStructures>
    <odeNavStructure>
      <odePageId>PAGE-A</odePageId>
      <odeParentPageId>MISSING-PARENT</odeParentPageId>
      <odeNavStructureOrder>1</odeNavStructureOrder>
      <pageName>Page A</pageName>
      <odeNavStructureProperties></odeNavStructureProperties>
      <odePagStructures>
        <odePagStructure>
          <odePageId>PAGE-A</odePageId>
          <odeBlockId>BLOCK-A</odeBlockId>
          <odePagStructureOrder>1</odePagStructureOrder>
          <blockName>Block A</blockName>
          <odeComponents>
            <odeComponent>
              <odePageId>PAGE-A</odePageId>
              <odeBlockId>BLOCK-A</odeBlockId>
              <odeIdeviceId>IDEVICE-A</odeIdeviceId>
              <odeIdeviceTypeName>text</odeIdeviceTypeName>
              <odeComponentsOrder>1</odeComponentsOrder>
              <htmlView><![CDATA[HTML_VIEW]]></htmlView>
              <jsonProperties><![CDATA[{}]]></jsonProperties>
              <odeComponentsProperties></odeComponentsProperties>
            </odeComponent>
          </odeComponents>
          <odePagStructureProperties></odePagStructureProperties>
        </odePagStructure>
      </odePagStructures>
    </odeNavStructure>
  </odeNavStructures>
</ode>
XML;
    $xml = str_replace('HTML_VIEW', $html, $xml);

    $zip = new ZipArchive();
    if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Unable to create temporary archive.');
    }

    $zip->addFromString('content.xml', $xml);
    $zip->addFromString('content.dtd', '<!ELEMENT ode ANY>');
    $zip->close();

    return $archivePath;
}

/**
 * Create a minimal XML-only ODE package for schema tests.
 *
 * @return string
 */
function createSchemaFixture(): string
{
    $temporaryFile = tempnam(sys_get_temp_dir(), 'elp-schema-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Unable to create temporary file.');
    }

    @unlink($temporaryFile);
    $archivePath = $temporaryFile . '.elpx';

    $zip = new ZipArchive();
    if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Unable to create temporary archive.');
    }

    $zip->addFromString(
        'content.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0"></ode>'
    );
    $zip->close();

    return $archivePath;
}

it(
    'reports unresolved asset references instead of silently dropping them',
    function () {
        $archive = createValidationFixture();

        try {
            $parser = ELPParser::fromFile($archive);

            expect($parser->getMissingAssets())->toBe(['missing.jpg']);

            $broken = $parser->getBrokenReferences();
            expect($broken)->toHaveCount(1);
            expect($broken[0]['reference'])->toBe('missing.jpg');
            expect($broken[0]['pageId'])->toBe('PAGE-A');
            expect($broken[0]['ideviceId'])->toBe('IDEVICE-A');
        } finally {
            @unlink($archive);
        }
    }
);

it(
    'validates structural errors while keeping v4 baseline checks as warnings',
    function () {
        $archive = createValidationFixture();

        try {
            $parser = ELPParser::fromFile($archive);
            $result = $parser->validate();

            $errorCodes = array_column($result['errors'], 'code');
            $warningCodes = array_column($result['warnings'], 'code');

            expect($result['valid'])->toBeFalse();
            expect($errorCodes)->toContain('missing_asset');
            expect($errorCodes)->toContain('missing_parent_page');
            expect($warningCodes)->toContain('missing_v4_baseline_file');
            expect($warningCodes)->toContain('missing_v4_baseline_directory');
        } finally {
            @unlink($archive);
        }
    }
);

it(
    'validates project xml against a trusted local xsd',
    function () {
        $archive = createSchemaFixture();
        $xsd = tempnam(sys_get_temp_dir(), 'ode-schema-');

        if ($xsd === false) {
            throw new RuntimeException('Unable to create temporary XSD.');
        }

        file_put_contents(
            $xsd,
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema" '
            . 'targetNamespace="http://www.intef.es/xsd/ode" '
            . 'xmlns="http://www.intef.es/xsd/ode" elementFormDefault="qualified">'
            . '<xs:element name="ode"><xs:complexType>'
            . '<xs:attribute name="version" type="xs:string" use="required"/>'
            . '</xs:complexType></xs:element>'
            . '</xs:schema>'
        );

        try {
            $result = ELPParser::fromFile($archive)->validateSchema($xsd);

            expect($result['valid'])->toBeTrue();
            expect($result['errors'])->toBe([]);
        } finally {
            @unlink($archive);
            @unlink($xsd);
        }
    }
);

it(
    'validates project xml against a caller supplied trusted dtd',
    function () {
        $archive = createSchemaFixture();
        $dtd = tempnam(sys_get_temp_dir(), 'ode-dtd-');

        if ($dtd === false) {
            throw new RuntimeException('Unable to create temporary DTD.');
        }

        file_put_contents(
            $dtd,
            '<!ELEMENT ode EMPTY>'
            . '<!ATTLIST ode xmlns CDATA #IMPLIED version CDATA #REQUIRED>'
        );

        try {
            $result = ELPParser::fromFile($archive)->validateSchema(
                $dtd,
                SchemaValidator::TYPE_DTD
            );

            expect($result['valid'])->toBeTrue();
            expect($result['errors'])->toBe([]);
        } finally {
            @unlink($archive);
            @unlink($dtd);
        }
    }
);

it(
    'tells the files that are missing from the texts that look like one',
    function (string $html, array $missing, array $doubtful = []) {
        $archive = createValidationFixture($html);

        try {
            $parser = ELPParser::fromFile($archive);
            expect($parser->getMissingAssets())->toBe($missing);
            $warned = array_filter($parser->getBrokenReferences(), static fn (array $r): bool => !$r['certain']);
            expect(array_column($warned, 'reference'))->toBe($doubtful);
            // The fixture has another error: only the ones of the files count here.
            expect($parser->validateResult()->has('missing_asset'))->toBe($missing !== []);
            expect($parser->validateResult()->has('possible_missing_asset'))->toBe($doubtful !== []);
        } finally {
            @unlink($archive);
        }
    }
)->with(
    [
        'MIME type' => ['<p>application/vnd.openxmlformats-officedocument.wordprocessingml.document</p>', []],
        'line of code' => ['<script>window.parent.document.title</script>', []],
        'download name' => ['<a href="https://example.com/a" download="Worksheet.pdf">PDF</a>', [], ['Worksheet.pdf']],
        'file name in a text' => ['<p>Download plugin-1.0.zip</p>', [], ['plugin-1.0.zip']],
        'file of the editor' => ['<img src="/v4.0.6/files/perm/hood.jpg">', []],
        'name with spaces' => ['<img src="{{context_path}}/my photos/a b (1).png">', ['my photos/a b (1).png']],
        'link to a file' => ["<a href='resources/a.pdf?x=1'>a</a>", ['resources/a.pdf?x=1']],
        'style' => ['<p style="background:url({{context_path}}/a b.png)">x</p>', ['a b.png']],
        'other extension before' => [
            '<img srcset="{{context_path}}/a.avif 1x, {{context_path}}/b.png 2x">',
            ['b.png'],
        ],
        'two urls in a line' => ['<style>p{src:url({{context_path}}/f.woff2)}b{c:url({{context_path}}/b.png)}</style>', ['b.png']],
        'srcset without prefix' => ['<img srcset="content/a.avif 1x, content/b.png 2x">', ['content/b.png']],
        'two extensions' => ['<p style="background:url({{context_path}}/foto.jpg.avif)">x</p>', []],
        'extension inside the name' => ['<p style="background:url({{context_path}}/a.png-2.png)">x</p>', ['a.png-2.png']],
        'two paths in a value' => ['{{context_path}}/a.jpg,{{context_path}}/b.jpg', ['a.jpg', 'b.jpg']],
        'path and text in a value' => ['{{context_path}}/gone.png 2x', ['gone.png']],
        'value with a slash' => ['/content/gone.png', ['/content/gone.png']],
        'style without prefix' => ['<p style="background:url(content/gone.png)">x</p>', ['content/gone.png']],
        'script link' => ["<a href=\"javascript:open('{{context_path}}/gone.pdf')\">x</a>", ['gone.pdf']],
        'file name in a query' => ['<a href="{{context_path}}/a.html?f=b.png">x</a>', []],
        'srcset without size' => ['<img srcset="content/a.avif, content/b.png 2x">', ['content/b.png']],
        'script that joins strings' => [
            "<script>e.innerHTML = '<img src=\"{{context_path}}/' + n + '.png\">';</script>",
            [],
        ],
        'path of the editor kept by a game' => ['files/tmp/2025/a.jpg', [], ['files/tmp/2025/a.jpg']],
        'value with a name' => ['foto.png', [], ['foto.png']],
        'apostrophe' => ['<p style=\'background:url("content/resources/l’aigua.png")\'>x</p>', ['content/resources/l’aigua.png']],
        'escaped slashes' => ['<p>{"img":"content\\/gone.png"}</p>', ['content/gone.png']],
        'percent-encoded HTML' => ['%3Cimg%20src%3D%22content/gone.png%22%3E', ['content/gone.png']],
        'attribute without quotes' => ['<img src=content/gone.png>', ['content/gone.png']],
        'address with commas' => ['<a href="https://example.com/a,_b/_c.jpg">x</a>', [], ['_b/_c.jpg']],
        'map' => ['<script>L.tileLayer("https://{s}.tile.example.org/{z}/{x}/{y}.png")</script>', []],
        'spaces without prefix' => ['<img src="content/resources/my photo.png">', ['content/resources/my photo.png']],
        'spaces and query' => ['<img src="{{context_path}}/a b.png?v=1">', ['a b.png?v=1']],
        'spaces around' => ['<p style="background:url( {{context_path}}/a b.png )">x</p>', ['a b.png']],
        'HTML inside JSON' => ['<p>{"t":"<img src=\\"{{context_path}}/my photo.png\\">"}</p>', ['my photo.png']],
        'comma' => ['<img src="{{context_path}}/a,b.png">', ['a,b.png']],
        'srcset of names' => ['<img srcset="a.png, b.png 2x">', [], ['a.png', 'b.png']],
        'comma and space' => ['<img src="{{context_path}}/Hello, world.png">', ['Hello, world.png']],
        'folder named resources' => ['<img src="{{context_path}}/Unit 1 resources/a.png">', ['Unit 1 resources/a.png']],
        'HTML in the address of another site' => [
            '<a href="https://example.com/?html=%3Cimg%20src%3D%22foto.png%22%3E">x</a>',
            [],
        ],
        'names in a sentence' => [
            '<p>Save "work.odt" (plugin.zip), copy resources/a.jpg</p>',
            [],
            ['work.odt', 'plugin.zip', 'resources/a.jpg'],
        ],
        'spaces in CSS without folder' => ["<p style=\"background:url('my photo.png')\">x</p>", [], ['photo.png']],
        'no-break space' => ["<img src=\"{{context_path}}/a\u{202F}b.png\">", ["a\u{202F}b.png"]],
        'date in a name' => ['<a href="{{context_path}}/Acta 12.05.2024 final.pdf">x</a>', ['Acta 12.05.2024 final.pdf']],
        'version in a value' => ['{{context_path}}/Acta v1.10 final.pdf', ['Acta v1.10 final.pdf']],
        'SVG image' => ['<svg><image xlink:href="gone.png"/></svg>', ['gone.png']],
        'spaces around the equals sign' => ['<img src = "gone.png">', ['gone.png']],
        'HTML escaped twice' => ['<p>{"a":"{\\"b\\":\\"<img src=\\\\\\"gone.png\\\\\\">\\"}"}</p>', ['gone.png']],
        'template of a script' => ['<script>const u = `{{context_path}}/gone.png`;</script>', ['gone.png']],
        'CSS variable' => ['<p style="--bg:{{context_path}}/gone.png">x</p>', ['gone.png']],
        'HTML in an address in parentheses' => ['<p>(https://x.org/?h=%3Cimg%20src%3D%22foto.png%22%3E)</p>', []],
        'encoded apostrophe' => ["<img src='{{context_path}}/l&#39;aigua.png'>", ["l'aigua.png"]],
        'escaped apostrophe' => ["<p style=\"background:url('{{context_path}}/l\\'aigua.png')\">x</p>", ["l'aigua.png"]],
        'dots in a value' => ['{{context_path}}/Dr.Juan Perez.pdf', ['Dr.Juan Perez.pdf']],
        'fragment with a comma' => ['<video src="{{context_path}}/my v.mp4#t=10,20">', ['my v.mp4#t=10,20']],
        'spaces inside the quotes' => ["<img src=\"\n   gone.png\">", ['gone.png']],
        'long indentation' => [
            "<img srcset=\"content/a.avif 1x,\n" . str_repeat(' ', 60) . 'content/b.png 2x">',
            ['content/b.png'],
        ],
        'relative folder' => ['<p style="background:url(./content/gone.png)">x</p>', ['./content/gone.png']],
        'relative value' => ['../content/gone.png', ['../content/gone.png']],
        'viewer' => [
            '<iframe src="/libs/viewer.html?file={{context_path}}/gone.pdf"></iframe>',
            ['/libs/viewer.html?file={{context_path}}/gone.pdf'],
        ],
        'paths in a sentence' => [
            '<p>Files: resources/a.jpg, resources/b.jpg (resources/c.jpg)</p>',
            [],
            ['resources/a.jpg', 'resources/b.jpg', 'resources/c.jpg'],
        ],
        'sentence that starts like a path' => ['<p title="resources/ of the unit, with logo.png">x</p>', [], ['logo.png']],
        'address without scheme' => ['<img src="//example.com/a.png">', []],
        'text of an image' => ['<img src="a.png" alt="My photo.png">', ['a.png'], ['photo.png']],
        'embedded image' => ['<img src="data:image/png;base64,AAAA/b.png"><img src="c.png">', ['c.png']],
    ]
);

it(
    'looks for references in a long text in a short time and with little memory',
    function (string $html) {
        $archive = createValidationFixture($html);

        try {
            $start = microtime(true);
            // Without it (PHP 8.0 and 8.1), the peak is that of the earlier tests.
            $canMeasure = function_exists('memory_reset_peak_usage');
            if ($canMeasure) {
                memory_reset_peak_usage();
            }
            $before = memory_get_usage();
            expect(ELPParser::fromFile($archive)->getMissingAssets())->toBe([]);
            expect(microtime(true) - $start)->toBeLessThan(10.0);
            if ($canMeasure) {
                expect(memory_get_peak_usage() - $before)->toBeLessThan(12 * strlen($html) + 10000000);
            }
        } finally {
            @unlink($archive);
        }
    }
)->with(
    [
        'word' => ['<p>' . str_repeat('A', 300000) . '.x</p>'],
        'prefixes' => ['<p>' . str_repeat('{{context_path}}/a ', 50000) . '.x</p>'],
        'coordinates' => ['<svg><path d="' . str_repeat('1.5 2.5 ', 40000) . '"/></svg>'],
        'embedded image' => ['<img src="data:image/png;base64,' . str_repeat('AAAA', 1000000) . '">'],
    ]
);

it(
    'refuses an empty file and leaves it where it was',
    function () {
        $file = (string) tempnam(sys_get_temp_dir(), 'elp-empty-');

        try {
            expect(static fn () => ELPParser::fromFile($file))->toThrow(InvalidArchiveException::class);
            clearstatcache();
            expect(is_file($file))->toBeTrue();
        } finally {
            @unlink($file);
        }
    }
);

it(
    'does not take a file for another whose name starts the same',
    function () {
        $archive = createValidationFixture('<a href="{{context_path}}/my report.docx">x</a>');
        $zip = new ZipArchive();
        $zip->open($archive);
        $zip->addFromString('content/resources/my report.doc', 'x');
        $zip->close();

        try {
            expect(ELPParser::fromFile($archive)->getMissingAssets())->toBe(['my report.docx']);
        } finally {
            @unlink($archive);
        }
    }
);

it(
    'finds the missing file that follows one with a query',
    function (string $html) {
        $archive = createValidationFixture($html);
        $zip = new ZipArchive();
        $zip->open($archive);
        $zip->addFromString('content/resources/a.png', 'x');
        $zip->close();

        try {
            $parser = ELPParser::fromFile($archive);
            expect($parser->getAssets())->toBe(['content/resources/a.png']);
            expect($parser->getMissingAssets())->toHaveCount(1);
            expect($parser->getMissingAssets()[0])->toStartWith('gone.png');
        } finally {
            @unlink($archive);
        }
    }
)->with(
    [
        'srcset' => ['<img srcset="{{context_path}}/a.png?v=1 1x, {{context_path}}/gone.png">'],
        'fragments' => ['<p data-i="{{context_path}}/a.png#1 {{context_path}}/gone.png#2">x</p>'],
        'value' => ['{{context_path}}/a.png?v=1,{{context_path}}/gone.png'],
    ]
);

it(
    'finds the files in use whatever their name',
    function (string $html, string $name) {
        $archive = createValidationFixture($html);
        $zip = new ZipArchive();
        $zip->open($archive);
        $zip->addFromString("content/resources/$name", 'x');
        $zip->close();

        try {
            $parser = ELPParser::fromFile($archive);
            expect($parser->getAssets())->toBe(["content/resources/$name"]);
            expect($parser->getMissingAssets())->toBe([]);
        } finally {
            @unlink($archive);
        }
    }
)->with(
    [
        'spaces' => ['<img src="{{context_path}}/content/resources/my photos/a b.png">', 'my photos/a b.png'],
        'parentheses in JSON' => ['<p>{"url":"{{context_path}}/a (1).png"}</p>', 'a (1).png'],
        'apostrophe in CSS' => ['<style>p{background:url("{{context_path}}/l\'a.png")}</style>', "l'a.png"],
        'name alone' => ['<img src="a b.png">', 'a b.png'],
        'percent-encoded HTML' => ['%3Cimg%20src%3D%22content/resources/a.png%22%3E', 'a.png'],
        'HTML encoded by escape()' => [
            '%3Cp%3Eatenci%F3n %u2019%3C/p%3E%3Cimg%20src%3D%22content/resources/%F3.png%22%3E',
            'ó.png',
        ],
        'template of a script' => ['<script>const u = `{{context_path}}/a.png`;</script>', 'a.png'],
        'encoded apostrophe' => ["<img src='{{context_path}}/l&#39;aigua.png'>", "l'aigua.png"],
        'fragment with a comma' => ['<video src="{{context_path}}/my v.mp4#t=10,20">', 'my v.mp4'],
        'entity in percent-encoded HTML' => ['%3Cimg%20src%3D%22content/resources/a%20%26amp%3B%20b.png%22%3E', 'a & b.png'],
        'two paths' => ['content/resources/a.png content/resources/a.png', 'a.png'],
        'after another site' => [
            '<p style="background:url(https://x.org/a.png),url(content/resources/b.png)">x</p>',
            'b.png',
        ],
        'in a srcset after another site' => ['<img srcset="https://x.org/a.png,content/resources/b.png">', 'b.png'],
        'data-download' => ['<button data-download="{{context_path}}/a.pdf">x</button>', 'a.pdf'],
        'variable called download' => ['<script>var download = "content/resources/a.pdf";</script>', 'a.pdf'],
        'list of paths' => ['<p data-images="{{context_path}}/a.png content/resources/a.png">x</p>', 'a.png'],
        'joined strings' => ["<script>x = '<img src=\"' + base + 'a.png\">';</script>", 'a.png'],
    ]
);
