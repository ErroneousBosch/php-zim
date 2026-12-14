<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\SourceUrl;
use PHPUnit\Framework\TestCase;

final class SourceUrlTest extends TestCase
{
    public function testCanonicalLinkWins(): void
    {
        $html = '<html><head><title>W</title><link href="https://wikiciv.org/index.php/Water?a=1&amp;b=2" rel="canonical"></head>'
            . '<body><link rel="canonical" href="https://example.com/not-in-head"></body></html>';
        self::assertSame(
            'https://wikiciv.org/index.php/Water?a=1&b=2',
            SourceUrl::guess('Water', $html, ['Scraper' => 'mwoffliner 1.17.2']),
        );
        self::assertSame('https://example.org/p', SourceUrl::canonical("<head><meta property='og:url' content='https://example.org/p'></head>"));
        // relative or missing canonicals do not count
        self::assertNull(SourceUrl::canonical('<head><link rel="canonical" href="/wiki/Water"></head>'));
        self::assertNull(SourceUrl::guess('Water', '<head></head>', ['Scraper' => 'mwoffliner 1.17.2']));
    }

    public function testStackExchangeUsesTheSiteFromName(): void
    {
        $meta = ['Scraper' => 'sotoki v3.1.1', 'Name' => 'diy.stackexchange.com_en_all'];
        self::assertSame(
            'https://diy.stackexchange.com/questions/1/how-do-i-install-a-wall',
            SourceUrl::guess('questions/1/how-do-i-install-a-wall', '<p>q</p>', $meta),
        );
        self::assertSame('https://diy.stackexchange.com/questions/tagged/c%23', SourceUrl::guess('questions/tagged/c#', null, $meta));
        self::assertNull(SourceUrl::guess('about', null, ['Scraper' => 'sotoki v3.1.1', 'Name' => 'nodots_en_all']));
    }

    public function testZimitPathsStartWithTheHost(): void
    {
        $meta = ['Scraper' => 'warc2zim 2.3.1,Browsertrix-Crawler 1.14.1,zimit 3.1.3'];
        self::assertSame('https://gobyexample.com/arrays', SourceUrl::guess('gobyexample.com/arrays', '<p>x</p>', $meta));
        self::assertSame('https://example.com:8080/a%20b?q=1', SourceUrl::guess('example.com:8080/a b?q=1', null, $meta));
        self::assertNull(SourceUrl::guess('index.html', null, $meta));
    }

    public function testOtherScrapersGiveNull(): void
    {
        foreach (['devdocs2zim v0.2.1', 'ted2zim 3.2.1', 'youtube2zim 3.5.0', 'openzim/phet', ''] as $scraper) {
            self::assertNull(SourceUrl::guess('index', '<p>x</p>', ['Scraper' => $scraper, 'Name' => 'x.y_en_all']), $scraper);
        }
    }
}
