<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\Chunk;
use OpenZim\Chunker;
use OpenZim\ZimArchive;
use PHPUnit\Framework\TestCase;

final class ChunkerTest extends TestCase
{
    /**
     * @param list<Chunk> $chunks
     * @return list<array{string, string}> [heading path, text]
     */
    private static function summary(array $chunks): array
    {
        return array_map(fn (Chunk $c) => [$c->headingPath(), $c->text], $chunks);
    }

    public function testSectionsFollowHeadingLevels(): void
    {
        $html = '<p>Intro.</p><h2>History</h2><p>Old.</p><h3>Early</h3><p>Very old.</p>'
            . '<h3>Late</h3><p>Less old.</p><h2>Uses</h2><ul><li>Drinking</li><li>Washing</li></ul>';
        $chunks = Chunker::chunk($html);
        self::assertSame([
            ['', 'Intro.'],
            ['History', 'Old.'],
            ['History › Early', 'Very old.'],
            ['History › Late', 'Less old.'],
            ['Uses', "Drinking\nWashing"],
        ], self::summary($chunks));
        self::assertSame([0, 1, 2, 3, 4], array_map(fn (Chunk $c) => $c->ordinal, $chunks));
    }

    public function testBlocksArePackedWithinASection(): void
    {
        $html = '<h2>A</h2><p>one one</p><p>two two</p><p>three three</p><h2>B</h2><p>four</p>';
        self::assertSame([
            ['A', "one one\n\ntwo two"],
            ['A', 'three three'],
            ['B', 'four'],
        ], self::summary(Chunker::chunk($html, maxChars: 20)));
    }

    public function testOversizedParagraphSplitsAtSentences(): void
    {
        $html = '<p>First sentence here. Second sentence here. Third one is a little longer.</p>';
        self::assertSame(
            ['First sentence here. Second sentence here.', 'Third one is a little longer.'],
            array_map(fn (Chunk $c) => $c->text, Chunker::chunk($html, maxChars: 45)),
        );
        // a single word longer than the budget is cut as a last resort
        $long = Chunker::chunk('<p>' . str_repeat('x', 25) . '</p>', maxChars: 10);
        self::assertSame(['xxxxxxxxxx', 'xxxxxxxxxx', 'xxxxx'], array_map(fn (Chunk $c) => $c->text, $long));
    }

    public function testCodeStaysWholeUnlessTooLong(): void
    {
        $code = "func main() {\n    a := 1\n    b := 2\n}";
        $html = "<p>Intro text.</p><pre>$code</pre>";
        $chunks = Chunker::chunk($html, maxChars: 40);
        self::assertSame(['Intro text.', $code], array_map(fn (Chunk $c) => $c->text, $chunks));

        // too long for one chunk: split on lines, indentation intact
        $chunks = Chunker::chunk("<pre>$code</pre>", maxChars: 25);
        self::assertSame(["func main() {\n    a := 1", "    b := 2\n}"], array_map(fn (Chunk $c) => $c->text, $chunks));
    }

    public function testLayoutTablesAreDescendedIntoAndDataTablesKept(): void
    {
        $layout = '<table><tr><td><p>Docs one.</p></td><td><pre>code()</pre></td></tr>'
            . '<tr><td><h2>Next</h2><p>Docs two.</p></td></tr></table>';
        self::assertSame([
            ['', "Docs one.\n\ncode()"],
            ['Next', 'Docs two.'],
        ], self::summary(Chunker::chunk($layout)));

        $data = '<table><tr><th>Formula</th><td>H2O</td></tr><tr><th>Mass</th><td>18</td></tr></table>';
        self::assertSame([['', "Formula\tH2O\nMass\t18"]], self::summary(Chunker::chunk($data)));
    }

    public function testInlineMarkupKeepsSpacing(): void
    {
        $html = '<div>See <a href="x">the docs</a>, then <b>run</b> it.<br>Done</div>';
        self::assertSame('See the docs, then run it. Done', Chunker::chunk($html)[0]->text);
    }

    public function testOverlapStartsAtSentenceAndRespectsBudget(): void
    {
        $html = '<p>Alpha beta gamma. Delta epsilon zeta. Eta theta iota.</p><p>Kappa lambda mu nu xi omicron.</p>';
        $chunks = Chunker::chunk($html, maxChars: 60, overlapChars: 20);
        self::assertSame([
            'Alpha beta gamma. Delta epsilon zeta. Eta theta iota.',
            "Eta theta iota.\n\nKappa lambda mu nu xi omicron.",
        ], array_map(fn (Chunk $c) => $c->text, $chunks));
        // no overlap across sections
        $sections = Chunker::chunk('<h2>A</h2><p>One two three.</p><h2>B</h2><p>Four.</p>', maxChars: 60, overlapChars: 20);
        self::assertSame('Four.', $sections[1]->text);
    }

    public function testStackExchangeAnswerHeadingsStayInsideTheAnswer(): void
    {
        $html = '<div id="question"><div class="js-post-body"><p>Why?</p></div></div><div id="answers">'
            . '<div class="answer" data-score="3"><div class="js-post-body"><p>Because.</p><h1>Best fix</h1><p>Do X.</p></div></div>'
            . '<div class="answer" data-score="1"><div class="js-post-body"><p>Other.</p></div></div></div>';
        self::assertSame([
            ['Question', 'Why?'],
            ['Answer (score 3)', 'Because.'],
            ['Answer (score 3) › Best fix', 'Do X.'],
            ['Answer (score 1)', 'Other.'],
        ], self::summary(Chunker::chunk(\OpenZim\HtmlCleaner::clean($html, 'sotoki v3.1.1'))));
    }

    public function testContextPrefix(): void
    {
        $chunk = new Chunk(0, 'Text.', ['History', 'Early']);
        self::assertSame("Water › History › Early\n\nText.", $chunk->withContext('Water'));
        self::assertSame("History › Early\n\nText.", $chunk->withContext());
        // the title is not repeated when it already heads the trail
        self::assertSame("Water › Uses\n\nText.", (new Chunk(0, 'Text.', ['Water', 'Uses']))->withContext('Water'));
        self::assertSame('Text.', (new Chunk(0, 'Text.', []))->withContext());
        self::assertSame("Water\n\nText.", (new Chunk(0, 'Text.', []))->withContext('Water'));
    }

    public function testUuid5MatchesPythonUuidModule(): void
    {
        // python3 -c 'import uuid; print(uuid.uuid5(uuid.UUID("5752589b-5837-41af-877f-e84fe99b395e"), "..."))'
        self::assertSame('c9f7fddf-0542-5bf9-94b2-41ed3360cc2a', Chunker::uuid5("wikiciv_en_all\0Water\0x"));
        self::assertSame('9c484b5d-d52d-51b8-bf8d-907d2185262e', Chunker::uuid5(''));
    }

    public function testChunkIdsAreContentDerived(): void
    {
        $v1 = '<h2>A</h2><p>Alpha text.</p><h2>B</h2><p>Beta text.</p>';
        $v2 = '<h2>A</h2><p>Alpha text, now edited.</p><h2>B</h2><p>Beta text.</p>';
        $first = Chunker::chunk($v1, scope: 'doc');
        foreach ($first as $chunk) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $chunk->id);
        }
        self::assertSame(array_column($first, 'id'), array_column(Chunker::chunk($v1, scope: 'doc'), 'id'));

        // editing section A leaves B's id alone
        $second = Chunker::chunk($v2, scope: 'doc');
        self::assertNotSame($first[0]->id, $second[0]->id);
        self::assertSame($first[1]->id, $second[1]->id);

        // the scope (archive + path) and the heading trail are part of the id
        self::assertNotSame($first[1]->id, Chunker::chunk($v1, scope: 'other')[1]->id);
        self::assertNotSame(
            Chunker::chunk('<h2>A</h2><p>Same.</p>')[0]->id,
            Chunker::chunk('<h2>B</h2><p>Same.</p>')[0]->id,
        );

        // identical chunks within one document still get distinct ids
        $repeated = Chunker::chunk('<p>Same.</p><table><tr><td><p>Same.</p></td></tr></table><p>Same.</p>', maxChars: 6);
        self::assertCount(3, $repeated);
        self::assertCount(3, array_unique(array_column($repeated, 'id')));
    }

    public function testRejectsBadSizes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Chunker::chunk('<p>x</p>', maxChars: 100, overlapChars: 100);
    }

    public function testEveryArticleChunksWithinBudget(): void
    {
        $archives = [
            __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim',
            __DIR__ . '/../installgentoo_en_all_nopic_2019-09.zim',
        ];
        $checked = 0;
        foreach ($archives as $file) {
            if (!is_file($file)) {
                continue;
            }
            $zim = ZimArchive::open($file);
            foreach ($zim->articles() as $index => $entry) {
                foreach ($zim->getChunks($index, maxChars: 800, overlapChars: 100) as $i => $chunk) {
                    self::assertSame($i, $chunk->ordinal);
                    self::assertNotSame('', trim($chunk->text), "{$entry->path} chunk $i is empty");
                    self::assertLessThanOrEqual(800, mb_strlen($chunk->text), "{$entry->path} chunk $i is too long");
                }
                $checked++;
            }
        }
        if ($checked === 0) {
            self::markTestSkipped('No sample archives present');
        }
        self::assertGreaterThan(700, $checked);
    }

    public function testImagesWithInformativeAltTextBecomeText(): void
    {
        $html = '<h2>Wiring</h2><figure><a href="x"><img alt="wiring diagram" width="600" height="400"></a>'
            . '<figcaption>Before</figcaption></figure><p>Text <img alt="Image"> here.</p>';
        $chunks = Chunker::chunk($html);
        self::assertCount(1, $chunks);
        self::assertSame("[Image: wiring diagram]\n\nBefore\n\nText here.", $chunks[0]->text);
        self::assertSame(['Wiring'], $chunks[0]->headings);
        $without = Chunker::chunk($html, images: false);
        self::assertSame("Before\n\nText here.", $without[0]->text);
        self::assertNotSame($chunks[0]->id, $without[0]->id);
    }
}
