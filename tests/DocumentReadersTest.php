<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\Document;
use OpenZim\Languages;
use OpenZim\Reader\Markdown;
use OpenZim\Vtt;
use OpenZim\ZimArchive;
use PHPUnit\Framework\TestCase;

/**
 * ZimArchive::documents() and the per-scraper readers, on synthetic
 * archives shaped like each scraper's output, plus their helpers.
 */
final class DocumentReadersTest extends TestCase
{
    private const WIKICIV = __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim';

    private const VTT_EN = "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHello <c>and</c> welcome.\n\n"
        . "00:00:02.000 --> 00:00:04.000\nHello <c>and</c> welcome.\n\n"
        . "00:01:05.000 --> 00:01:07.500\nSecond &amp; last part.\n";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function archive(ArchiveBuilder $builder): ZimArchive
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'zimdocs');
        $this->files[] = $file;
        $builder->write($file);
        return ZimArchive::open($file);
    }

    /** @return array<string, Document> path => document */
    private static function documents(ZimArchive $zim, ?string $language = null): array
    {
        $documents = [];
        foreach ($zim->documents(language: $language) as $index => $document) {
            self::assertSame($index, $document->index);
            $documents[$document->path] = $document;
        }
        return $documents;
    }

    public function testVttCues(): void
    {
        $cues = Vtt::cues("WEBVTT\r\n\r\nNOTE a comment\r\n\r\n1\r\n01:02:03.500 --> 01:02:04.000 align:start\r\n<v Ann>Two</v>\r\nlines &lt;3\r\n\r\n00:05.000 --> 00:06.000\r\n<00:05.500>Short form\r\n");
        self::assertSame([
            ['start' => 3723.5, 'end' => 3724.0, 'text' => 'Two lines <3'],
            ['start' => 5.0, 'end' => 6.0, 'text' => 'Short form'],
        ], $cues);
    }

    public function testVttParagraphsDropRepeatsAndBreakAtSentences(): void
    {
        $cue = static fn (string $text): array => ['start' => 0.0, 'end' => 0.0, 'text' => $text];
        self::assertSame(['Hello and welcome. Second.'], Vtt::paragraphs(array_map($cue, ['Hello and welcome.', 'Hello and welcome.', 'Second.'])));
        self::assertSame(
            ['One two three.', 'Four five.', 'Six.'],
            Vtt::paragraphs(array_map($cue, ['One two three.', 'Four', 'five.', 'Six.']), 10),
        );
    }

    public function testLanguages(): void
    {
        self::assertSame('en', Languages::base('eng'));
        self::assertSame('pt', Languages::base('pt-BR'));
        self::assertSame('zh', Languages::base('zh_Hans'));
        self::assertSame('xyz', Languages::base('xyz'));

        $available = ['de', 'fr', 'en', 'pt-BR', 'pt'];
        self::assertSame('pt-BR', Languages::pick($available, 'pt-BR', 'eng'), 'exact match first');
        self::assertSame('pt', Languages::pick($available, 'por', 'eng'), 'exact base match before a variant');
        self::assertSame('fr', Languages::pick($available, null, 'fra,eng'), 'archive languages in order');
        self::assertSame('fr', Languages::pick($available, 'kor', 'fra'), 'unavailable preference falls through');
        self::assertSame('en', Languages::pick($available, null, 'kor'), 'then English');
        self::assertSame('de', Languages::pick(['de', 'it'], null, ''), 'then the first');
        self::assertNull(Languages::pick([], 'en', 'eng'));
    }

    public function testMarkdown(): void
    {
        $html = Markdown::toHtml(<<<'MD'
            # Title

            Some *emphasis*, **strong**, _under_, `a*b*c < d` and a [link](https://example.org) ![img](x.png); 2 * 3 * 4, snake_case_name.
            Same paragraph.

            - one
            - two

            1. first
            2. second

            > quoted

            ```js
            if (a < b) {
              return;
            }
            ```

            Inline <kbd>html</kbd> stays.
            MD);
        self::assertSame(
            "<h2>Title</h2>\n"
            . "<p>Some emphasis, strong, under, <code>a*b*c &lt; d</code> and a link img; 2 * 3 * 4, snake_case_name. Same paragraph.</p>\n"
            . "<ul>\n<li>one</li>\n<li>two</li>\n</ul>\n"
            . "<ol>\n<li>first</li>\n<li>second</li>\n</ol>\n"
            . "<blockquote><p>quoted</p></blockquote>\n"
            . "<pre>if (a &lt; b) {\n  return;\n}</pre>\n"
            . "<p>Inline <kbd>html</kbd> stays.</p>\n",
            $html,
        );
    }

    public function testFreeCodeCampLessons(): void
    {
        $lesson = "---\nid: 587d\ntitle: 'Implement Selection Sort'\nchallengeType: 1\n---\n\n"
            . "# --description--\n\nSelection sort works by **selecting** the minimum.\n\n"
            . "# --instructions--\n\nWrite `selectionSort`.\n\n"
            . "# --hints--\n\n`selectionSort` should be a function.\n\n```js\nassert(true);\n```\n\n"
            . "# --seed--\n\n## --seed-contents--\n\n```js\nfunction selectionSort(array) {}\n```\n\n"
            . "# --solutions--\n\n```js\n// solution\n```\n";
        $zim = $this->archive((new ArchiveBuilder())
            ->metadata(['Scraper' => 'fcc2zim 1.0.0', 'Name' => 'freecodecamp_en_test', 'Language' => 'eng'])
            ->content('content/curriculum/algorithms/587d.md', $lesson, 'text/markdown')
            ->content('content/curriculum/algorithms/only-seed.md', "---\ntitle: Seed only\n---\n# --seed--\n\nx\n", 'text/markdown')
            ->content('fcc/algorithms/587d', '<meta http-equiv="refresh" content="0;url=../../index.html">', title: 'Implement Selection Sort'));

        $documents = self::documents($zim);
        self::assertSame(['content/curriculum/algorithms/587d.md'], array_keys($documents));
        $document = $documents['content/curriculum/algorithms/587d.md'];
        self::assertSame('Implement Selection Sort', $document->title);
        self::assertNull($document->url);
        self::assertSame(
            "<h2>Description</h2>\n<p>Selection sort works by selecting the minimum.</p>\n"
            . "<h2>Instructions</h2>\n<p>Write <code>selectionSort</code>.</p>\n",
            $document->html,
        );
        $chunks = $zim->getDocumentChunks($document);
        self::assertSame(['Description'], $chunks[0]->headings);
        self::assertStringContainsString('selecting the minimum', $chunks[0]->text);
    }

    private function youTube(): ArchiveBuilder
    {
        $video = [
            'id' => 'abc-123', 'title' => 'Learning SQL', 'description' => "First line\nsecond line.\n\nSubscribe!",
            'subtitlePath' => 'videos/abc-123', 'subtitleList' => [['code' => 'en', 'name' => 'English'], ['code' => 'fr', 'name' => 'Français']],
            'chapterList' => [['startTime' => 60, 'endTime' => 120, 'title' => 'Part two'], ['startTime' => 0, 'endTime' => 60, 'title' => 'Intro']],
        ];
        $silent = ['id' => 'zzz', 'title' => 'No subtitles', 'description' => '', 'subtitleList' => [],
            'chapterList' => [['startTime' => 0, 'title' => 'Start'], ['startTime' => 3725, 'title' => 'Much later']]];
        return (new ArchiveBuilder())
            ->metadata(['Scraper' => 'youtube2zim 3.4.0', 'Name' => 'youtube_test', 'Language' => 'fra,eng'])
            ->content('videos/learning-sql.json', (string) json_encode($video), 'application/json')
            ->content('videos/abc-123/video.en.vtt', self::VTT_EN, 'text/vtt')
            ->content('videos/abc-123/video.fr.vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nBonjour.\n", 'text/vtt')
            ->content('videos/no-subtitles.json', (string) json_encode($silent), 'application/json')
            ->content('videos/empty.json', (string) json_encode(['id' => 'e', 'title' => 'Empty']), 'application/json')
            ->content('index.html', '<p>player</p>');
    }

    public function testYouTubeVideos(): void
    {
        $zim = $this->archive($this->youTube());
        $documents = self::documents($zim, 'en');
        self::assertSame(['videos/learning-sql.json', 'videos/no-subtitles.json'], array_keys($documents));

        $video = $documents['videos/learning-sql.json'];
        self::assertSame('Learning SQL', $video->title);
        self::assertSame('https://www.youtube.com/watch?v=abc-123', $video->url);
        self::assertSame('en', $video->language);
        self::assertSame(
            "<p>First line<br>\nsecond line.</p>\n<p>Subscribe!</p>\n"
            . "<h2>Intro</h2>\n<p>Hello and welcome.</p>\n<h2>Part two</h2>\n<p>Second &amp; last part.</p>\n",
            $video->html,
        );

        $silent = $documents['videos/no-subtitles.json'];
        self::assertNull($silent->language);
        self::assertSame("<h2>Chapters</h2>\n<ul>\n<li>0:00 Start</li>\n<li>1:02:05 Much later</li>\n</ul>\n", $silent->html);

        // without a preference, the archive's first language wins
        $french = self::documents($zim)['videos/learning-sql.json'];
        self::assertSame('fr', $french->language);
        self::assertStringContainsString("<h2>Intro</h2>\n<p>Bonjour.</p>", $french->html);
    }

    public function testTedTalks(): void
    {
        $talk = '<html><body><p class="title lang-default">Art &amp; beauty</p><p class="title lang-fr">Art et beauté</p>'
            . '<div id="speaker"> Lily  Yeh </div><p class="description lang-default">A barefoot artist.</p>'
            . '<video><track kind="subtitles" srclang="en" src="videos/talk/subs/subs_en.vtt">'
            . '<track kind="subtitles" srclang="fr" src="./videos/talk/subs/subs_fr.vtt"></video></body></html>';
        $zim = $this->archive((new ArchiveBuilder())
            ->metadata(['Scraper' => 'ted2zim 3.0.0', 'Name' => 'ted_test', 'Language' => 'eng,fra'])
            ->content('art-and-beauty', $talk, title: 'Art & beauty')
            ->content('index', '<html><body><p class="title lang-default">All talks</p></body></html>')
            ->content('videos/talk/subs/subs_en.vtt', self::VTT_EN, 'text/vtt')
            ->content('videos/talk/subs/subs_fr.vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nBonjour.\n", 'text/vtt'));

        $documents = self::documents($zim);
        self::assertSame(['art-and-beauty'], array_keys($documents));
        $talk = $documents['art-and-beauty'];
        self::assertSame('Art & beauty', $talk->title);
        self::assertSame('en', $talk->language);
        self::assertSame(
            "<p>Speaker: Lily Yeh</p>\n<p>A barefoot artist.</p>\n<h2>Transcript</h2>\n<p>Hello and welcome. Second &amp; last part.</p>\n",
            $talk->html,
        );
        $french = self::documents($zim, 'fra')['art-and-beauty'];
        self::assertSame('fr', $french->language);
        self::assertStringEndsWith("<h2>Transcript</h2>\n<p>Bonjour.</p>\n", $french->html);
    }

    public function testGutenbergBooks(): void
    {
        $book = '<html><head><title>x</title></head><body><section id="pg-header">The Project Gutenberg eBook</section>'
            . '<h1>A Tribute</h1><p>Michael Hart founded the project.</p>'
            . '<section id="pg-footer">*** END OF THE PROJECT GUTENBERG EBOOK ***</section></body></html>';
        $zim = $this->archive((new ArchiveBuilder())
            ->metadata(['Scraper' => 'papers2zim 0.1', 'Name' => 'gutenberg_test', 'Language' => 'ara'])
            ->content('A Tribute.43007', $book)
            ->content('books/43007.json', (string) json_encode(['title' => 'A Tribute to Michael Hart', 'author' => ['displayName' => 'Majid & Co']]), 'application/json')
            ->content('Untitled.12', '<html><body><p>No metadata.</p></body></html>')
            ->content('index.html', '<html><body><p>Library</p></body></html>')
            ->content('assets/notes.5', '<p>asset</p>'));

        $documents = self::documents($zim);
        self::assertSame(['A Tribute.43007', 'Untitled.12'], array_keys($documents));
        $tribute = $documents['A Tribute.43007'];
        self::assertSame('A Tribute to Michael Hart', $tribute->title);
        self::assertSame('https://www.gutenberg.org/ebooks/43007', $tribute->url);
        self::assertStringStartsWith("<p>By Majid &amp; Co</p>\n", $tribute->html);
        self::assertStringContainsString('founded the project', $tribute->html);
        self::assertStringNotContainsString('Project Gutenberg', $tribute->html);
        self::assertSame('Untitled', $documents['Untitled.12']->title);
    }

    public function testFiltersResumeAndShardsApplyToReaders(): void
    {
        $builder = $this->youTube();
        foreach (range(1, 5) as $n) {
            $builder->content("videos/v$n.json", (string) json_encode(['id' => "v$n", 'title' => "Video $n", 'description' => "About $n."]), 'application/json');
        }
        $zim = $this->archive($builder);
        $all = array_keys(iterator_to_array($zim->documents(), true));
        self::assertCount(7, $all);
        foreach ([false, true] as $clusterOrder) {
            $ordered = array_keys(iterator_to_array($zim->documents(clusterOrder: $clusterOrder), true));
            foreach ($ordered as $k => $index) {
                $rest = array_keys(iterator_to_array($zim->documents(clusterOrder: $clusterOrder, resumeAfter: $index), true));
                self::assertSame(array_slice($ordered, $k + 1), $rest);
            }
        }
        $paths = array_map(
            static fn (Document $d): string => $d->path,
            iterator_to_array($zim->documents(include: '~/v\d~', exclude: '~v3~'), false),
        );
        self::assertSame(['videos/v1.json', 'videos/v2.json', 'videos/v4.json', 'videos/v5.json'], $paths);
        // a single cluster: shard 0 holds everything
        self::assertCount(7, iterator_to_array($zim->documents(shard: 0, shards: 2), false));
        self::assertCount(0, iterator_to_array($zim->documents(shard: 1, shards: 2), false));
    }

    public function testEntriesWithPrefix(): void
    {
        $zim = $this->archive($this->youTube());
        $paths = array_map(static fn ($e): string => $e->path, iterator_to_array($zim->entriesWithPrefix('videos/abc-123/'), false));
        self::assertSame(['videos/abc-123/video.en.vtt', 'videos/abc-123/video.fr.vtt'], $paths);
        self::assertSame([], iterator_to_array($zim->entriesWithPrefix('nothing/')));
        $metadata = array_map(static fn ($e): string => $e->path, iterator_to_array($zim->entriesWithPrefix('', 'M'), false));
        self::assertSame(['Language', 'Name', 'Scraper'], $metadata);
    }

    public function testHtmlArchivesGetArticlesWithTheSameChunks(): void
    {
        if (!is_file(self::WIKICIV)) {
            self::markTestSkipped('Sample ZIM file not present');
        }
        $zim = ZimArchive::open(self::WIKICIV);
        $articles = array_keys(iterator_to_array($zim->articles(frontOnly: true, contentOnly: true), true));
        $documents = iterator_to_array($zim->documents(), true);
        self::assertSame($articles, array_keys($documents));
        foreach (array_slice($documents, 0, 40, true) as $index => $document) {
            self::assertSame($zim->getSourceUrl($index), $document->url);
            self::assertNull($document->language);
            self::assertEquals($zim->getChunks($index), $zim->getDocumentChunks($document));
        }
        $everything = iterator_to_array($zim->documents(all: true), true);
        self::assertGreaterThanOrEqual(count($documents), count($everything));
    }
}
