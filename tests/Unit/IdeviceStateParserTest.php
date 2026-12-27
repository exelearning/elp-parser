<?php

/**
 * Tests for normalized iDevice state parsing.
 *
 * @category Tests
 * @package  ELPParser
 * @author   INTEF <cedec@educacion.gob.es>
 * @license  MIT https://opensource.org/licenses/MIT
 * @link     https://github.com/exelearning/elp-parser
 */

namespace Exelearning\ElpParser\Tests\Unit;

use Exelearning\Asset\AssetReferenceExtractor;
use Exelearning\Parser\IdeviceStateParser;
use Exelearning\Parser\OdeParser;
use SimpleXMLElement;

it(
    'parses all four modern idevice storage patterns',
    function () {
        $xml = <<<'XML'
<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">
  <odeNavStructures>
    <odeNavStructure>
      <odePageId>PAGE</odePageId>
      <odeParentPageId></odeParentPageId>
      <odeNavStructureOrder>1</odeNavStructureOrder>
      <pageName>Page</pageName>
      <odeNavStructureProperties></odeNavStructureProperties>
      <odePagStructures>
        <odePagStructure>
          <odePageId>PAGE</odePageId>
          <odeBlockId>BLOCK</odeBlockId>
          <odePagStructureOrder>1</odePagStructureOrder>
          <blockName>Block</blockName>
          <odeComponents>
            <odeComponent>
              <odePageId>PAGE</odePageId>
              <odeBlockId>BLOCK</odeBlockId>
              <odeIdeviceId>STANDARD</odeIdeviceId>
              <odeIdeviceTypeName>text</odeIdeviceTypeName>
              <odeComponentsOrder>1</odeComponentsOrder>
              <htmlView><![CDATA[<p>Hello</p>]]></htmlView>
              <jsonProperties><![CDATA[{"message":"hello"}]]></jsonProperties>
              <odeComponentsProperties></odeComponentsProperties>
            </odeComponent>
            <odeComponent>
              <odePageId>PAGE</odePageId>
              <odeBlockId>BLOCK</odeBlockId>
              <odeIdeviceId>GAME</odeIdeviceId>
              <odeIdeviceTypeName>flipcards</odeIdeviceTypeName>
              <odeComponentsOrder>2</odeComponentsOrder>
              <htmlView><![CDATA[
                <div class="flipcards-DataGame js-hidden">%7B%22cardsGame%22%3A%5B%7B%22url%22%3A%22%7B%7Bcontext_path%7D%7D%2Fcard.jpg%22%7D%5D%7D</div>
              ]]></htmlView>
              <jsonProperties><![CDATA[{"ideviceId":"GAME"}]]></jsonProperties>
              <odeComponentsProperties></odeComponentsProperties>
            </odeComponent>
            <odeComponent>
              <odePageId>PAGE</odePageId>
              <odeBlockId>BLOCK</odeBlockId>
              <odeIdeviceId>VIDEO</odeIdeviceId>
              <odeIdeviceTypeName>interactive-video</odeIdeviceTypeName>
              <odeComponentsOrder>3</odeComponentsOrder>
              <htmlView><![CDATA[
                <script id="exe-interactive-video-contents" type="application/json">{"slides":[{"type":"text"}]}</script>
              ]]></htmlView>
              <jsonProperties><![CDATA[{"ideviceId":"VIDEO"}]]></jsonProperties>
              <odeComponentsProperties></odeComponentsProperties>
            </odeComponent>
            <odeComponent>
              <odePageId>PAGE</odePageId>
              <odeBlockId>BLOCK</odeBlockId>
              <odeIdeviceId>HTML</odeIdeviceId>
              <odeIdeviceTypeName>rubric</odeIdeviceTypeName>
              <odeComponentsOrder>4</odeComponentsOrder>
              <htmlView><![CDATA[<table><tr><td>Rubric</td></tr></table>]]></htmlView>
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

        $parsed = (new OdeParser())->parse(new SimpleXMLElement($xml));
        $idevices = $parsed['pages'][0]['idevices'];

        expect($idevices[0]['storagePattern'])->toBe(IdeviceStateParser::PATTERN_STANDARD_JSON);
        expect($idevices[0]['data']['message'])->toBe('hello');
        expect($idevices[0]['jsonPropertiesRaw'])->toBe('{"message":"hello"}');

        expect($idevices[1]['storagePattern'])->toBe(IdeviceStateParser::PATTERN_DATA_GAME);
        expect($idevices[1]['data']['cardsGame'][0]['url'])->toBe('{{context_path}}/card.jpg');

        expect($idevices[2]['storagePattern'])->toBe(IdeviceStateParser::PATTERN_EMBEDDED_JSON);
        expect($idevices[2]['data']['slides'][0]['type'])->toBe('text');

        expect($idevices[3]['storagePattern'])->toBe(IdeviceStateParser::PATTERN_HTML_ONLY);
        expect($idevices[3]['data'])->toBe([]);
    }
);

it(
    'reports malformed normalized state without failing the whole project parse',
    function () {
        $state = (new IdeviceStateParser())->parse(
            '<div class="flipcards-DataGame js-hidden">%7Bbroken</div>',
            ''
        );

        expect($state['storagePattern'])->toBe(IdeviceStateParser::PATTERN_DATA_GAME);
        expect($state['data'])->toBe([]);
        expect($state['decodeError'])->toBeString();
    }
);

it(
    'discovers assets from decoded game state',
    function () {
        $extractor = new AssetReferenceExtractor(
            ['content/resources/card.jpg']
        );

        $assets = $extractor->extract(
            [
                [
                    'id' => 'PAGE',
                    'title' => 'Page',
                    'idevices' => [
                        [
                            'id' => 'GAME',
                            'type' => 'flipcards',
                            'html' => '',
                            'jsonProperties' => [],
                            'data' => [
                                'cardsGame' => [
                                    ['url' => '{{context_path}}/card.jpg'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]
        );

        expect(array_column($assets, 'path'))->toBe([
            'content/resources/card.jpg',
        ]);
    }
);

it(
    'decodes XOR-obfuscated DataGame payloads as eXeLearning writes them (#43)',
    function () {
        // escape() of the JSON XOR-ed with 146 per UTF-16 code unit, as eXeLearning's helpers.encrypt
        // writes it; the emoji is a surrogate pair.
        $payload = '%E9%B0%E6%EB%E2%F7%D5%F3%FF%F7%B0%A8%B0%C3%E7%D7%EA%E6%B0%BE%B0%E3%E7%F7%E1%E6%FB%FD%FC%E1%D5%F3%FF%F7%B0%A8%C9%E9%B0%E3%E7%F7%EA%E6%FB%FD%FC%B0%A8%B0-%D1%F3%E2%FB%E6%F3%FE%B2%F6%F7%B2%D7%E1%E2%F3c%F3%AD%B2c%B2%u203E%B2%uD8AE%uDF99%B0%BE%B0%FD%E2%E6%FB%FD%FC%E1%B0%A8%C9%B0%DF%F3%F6%E0%FB%F6%B0%BE%B0%C0%FD%FF%F3%B0%CF%BE%B0%E1%FD%FE%E7%E6%FB%FD%FC%B0%A8%A2%EF%CF%EF';
        $state = (new IdeviceStateParser())->parse(
            '<div class="quext-IDevice"><div class="quext-version js-hidden">2</div>'
                . '<div class="quext-DataGame js-hidden">' . $payload . '</div></div>',
            ''
        );

        expect($state['decodeError'])->toBeNull();
        expect($state['storagePattern'])->toBe(IdeviceStateParser::PATTERN_DATA_GAME);
        expect($state['data']['typeGame'])->toBe('QuExt');
        expect($state['data']['questionsGame'][0]['quextion'])->toBe('¿Capital de España? ñ € 🌋');
        expect($state['data']['questionsGame'][0]['options'])->toBe(['Madrid', 'Roma']);
    }
);

it(
    'parses plain-JSON DataGame payloads without URI-decoding their strings (#43)',
    function () {
        $json = '{"cardsGame":[{"url":"{{context_path}}/content/resources/mapa%20de.png","eText":"50%22 off"}]}';
        $state = (new IdeviceStateParser())->parse('<div class="flipcards-DataGame js-hidden">' . $json . '</div>', '');

        expect($state['decodeError'])->toBeNull();
        expect($state['data']['cardsGame'][0]['url'])->toBe('{{context_path}}/content/resources/mapa%20de.png');
        expect($state['data']['cardsGame'][0]['eText'])->toBe('50%22 off');
    }
);

it(
    'does not take an arbitrary payload for an obfuscated one',
    function () {
        $parser = new IdeviceStateParser();
        // Not escape() output, and not JSON in any form.
        expect($parser->parse("<div class=\"x-DataGame\">caf\xC3\xA9</div>", '')['decodeError'])->toBeString();
        expect($parser->parse('<div class="x-DataGame">%%%</div>', '')['decodeError'])->toBeString();
    }
);

it(
    'keeps reading JSON with percent-encoded quotes, JSON arrays and obfuscated text cut through an emoji',
    function () {
        $parser = new IdeviceStateParser();
        expect($parser->parse('<div class="x-DataGame">{%22a%22:1}</div>', '')['data'])->toBe(['a' => 1]);
        expect($parser->parse('<div class="x-DataGame">[{"url":"a%20b.png"}]</div>', '')['data'])
            ->toBe([['url' => 'a%20b.png']]);

        // {"q":"<lone high surrogate>"}, obfuscated: decoded, with U+FFFD in its place.
        $obfuscate = static fn (array $units): string => implode('', array_map(
            static fn (int $u): string => sprintf(($u ^ 146) > 0xFF ? '%%u%04X' : '%%%02X', $u ^ 146),
            $units
        ));
        $units = array_merge(array_map('ord', str_split('{"q":"')), [0xD83C], array_map('ord', str_split('"}')));
        $state = $parser->parse('<div class="x-DataGame">' . $obfuscate($units) . '</div>', '');
        expect($state['decodeError'])->toBeNull();
        expect($state['data']['q'])->toBe("\u{FFFD}");

        // A truncated obfuscated game reports a JSON error, not a URI-decoding one.
        $cut = $parser->parse('<div class="x-DataGame">' . $obfuscate(array_map('ord', str_split('{"q":"ab'))) . '</div>', '');
        expect($cut['decodeError'])->not->toContain('UTF-8');
    }
);

it(
    'reads plain games to the end of their element, whatever HTML their texts have',
    function () {
        $parser = new IdeviceStateParser();
        $game = '{"instructions":"<div class=\"a\"><p>Une <strong>cada</strong> nube</p></div>","isScorm":1}';
        $html = '<div class="x-IDevice"><div class="x-DataGame js-hidden">' . $game . '</div><p>{"after":1}</p></div>';
        expect($parser->parse($html, ''))->toBe(
            ['storagePattern' => 'data-game', 'data' => ['instructions' => '<div class="a"><p>Une <strong>cada</strong> nube</p></div>', 'isScorm' => 1], 'decodeError' => null]
        );
        expect($parser->parse('<div class="x-DataGame">{"a":1}', '{"b":2}')['data'])->toBe(['b' => 2]);

        // A text with a tag that is not closed, and an element closed with another tag: up to the first closing tag.
        expect($parser->parse('<div><div class="x-DataGame">{"a":"<div>x"}</div><p>z</p></div>', '')['data'])->toBe(['a' => 'x']);
        expect($parser->parse('<div class="x-DataGame">{"a":1}</p>', '')['data'])->toBe(['a' => 1]);
        // The entities of a text with tags are of its HTML; those of any other text are of the element.
        $game = '{"a":"<p>di &quot;hola&quot; y usa &lt;b&gt;</p>","b":{"url":"?a=1&amp;b=2"},"c":"di &quot;hola&quot;","d":1}';
        expect($parser->parse('<div class="x-DataGame">' . $game . '</div>', '')['data'])->toBe(
            ['a' => '<p>di &quot;hola&quot; y usa &lt;b&gt;</p>', 'b' => ['url' => '?a=1&b=2'], 'c' => 'di "hola"', 'd' => 1]
        );
        expect($parser->parse('<div class="x-DataGame">{&quot;a&quot;:&quot;&lt;b&gt;&quot;}</div>', '')['data'])->toBe(['a' => '<b>']);
        // Data inside other tags, or followed by one.
        expect($parser->parse('<div class="x-DataGame"><p>{"a":"<b>x</b>"}</p></div>', '')['data'])->toBe(['a' => 'x']);
        expect($parser->parse('<div class="x-DataGame">{"a":1}<br></div>', '')['data'])->toBe(['a' => 1]);
        $damaged = $parser->parse('<div class="x-DataGame">{"a":</p>', '');
        expect($damaged['storagePattern'])->toBe('data-game');
        expect($damaged['decodeError'])->toStartWith('Syntax error');
    }
);

it(
    'reads rubrics, which are escaped as JavaScript does but not obfuscated',
    function () {
        $parser = new IdeviceStateParser();
        // escape('{"t":"Evaluación… 😀 100%"}')
        $payload = '%7B%22t%22%3A%22Evaluaci%F3n%u2026%20%uD83D%uDE00%20100%25%22%7D';
        expect($parser->parse('<div class="exe-rubrics-DataGame js-hidden" data-id="r">' . $payload . '</div>', '')['data'])
            ->toBe(['t' => 'Evaluación… 😀 100%']);
        // The same text in UTF-8, as encodeURIComponent() writes it.
        expect($parser->parse('<div class="x-DataGame">%7B%22t%22%3A%22Evaluaci%C3%B3n%22%7D</div>', '')['data'])
            ->toBe(['t' => 'Evaluación']);
    }
);

it(
    'does not join the words of two paragraphs into the name of a file',
    function () {
        $texts = [
            '<p>Mira la foto</p><p>gato.jpg</p>',
            '<p>content/resources/a.png</p><p>content/resources/b.png</p>',
            'content/resources/a.png<br>content/resources/b.png',
            '<strong>Mira la foto<br></strong>gato.jpg',
            '<blockquote>foto</blockquote>gato.jpg',
        ];
        $html = '<div class="x-DataGame">' . json_encode(['cards' => $texts], JSON_UNESCAPED_SLASHES) . '</div>';
        $state = (new IdeviceStateParser())->parse($html, '');
        expect($state['data']['cards'])->toBe($texts);

        $pages = [['id' => 'p', 'idevices' => [['id' => 'i', 'html' => $html] + $state]]];
        $extractor = new AssetReferenceExtractor(['content/resources/a.png', 'content/resources/b.png']);
        $references = array_column($extractor->findBrokenReferences($pages), 'reference');
        expect(array_diff($references, ['gato.jpg', 'content/resources/a.png', 'content/resources/b.png']))->toBe([]);
        expect(array_column($extractor->extract($pages), 'path'))
            ->toBe(['content/resources/a.png', 'content/resources/b.png']);
    }
);

it(
    'reads a page with a very long tag name in linear time',
    function () {
        $html = '<' . str_repeat('a', 200000) . '><div class="x-DataGame">{"a":1}</div>';
        $start = microtime(true);
        expect((new IdeviceStateParser())->parse($html, '')['data'])->toBe(['a' => 1]);
        expect(microtime(true) - $start)->toBeLessThan(2.0);
    }
);

it(
    'reads a rubric with a large embedded image without storing each character',
    function () {
        $image = str_repeat('A', 3000000);
        $html = '<div class="exe-rubrics-DataGame">%7B%22a%22%3A%22' . $image . '%F3%22%7D</div>';
        $before = memory_get_usage();
        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + 40000000));
        $state = (new IdeviceStateParser())->parse($html, '');
        ini_set('memory_limit', (string) $limit);
        expect($state['data'] === ['a' => $image . 'ó'])->toBeTrue();
        expect(memory_get_usage() - $before)->toBeLessThan(10000000);
    }
);
