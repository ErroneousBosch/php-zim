<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\HtmlCleaner;
use PHPUnit\Framework\TestCase;

final class HtmlCleanerTest extends TestCase
{
    public function testMediaWikiKeepsParserOutputWithoutFurniture(): void
    {
        $html = <<<'HTML'
            <html><head><title>T</title><style>.x{}</style></head><body>
            <div id="content"><h1 id="firstHeading">Water</h1>
            <div id="mw-content-text"><div class="mw-parser-output">
              <table class="infobox"><tr><th>Formula</th><td>H2O</td></tr></table>
              <p>Water is wet.<sup class="reference"><a href="#cite-1">[1]</a></sup></p>
              <div id="toc" class="toc">Contents 1 History</div>
              <h2>History<span class="mw-editsection">[edit]</span></h2>
              <p>Old.</p>
              <div class="navbox">Chemistry navigation</div>
              <div class="mw-references-wrap"><ol class="references"><li>Retrieved 2020</li></ol></div>
            </div></div>
            <div class="zim-footer">This article is issued from Wikipedia.</div>
            </div><script>var RLCONF = {};</script></body></html>
            HTML;
        $text = HtmlCleaner::toText(HtmlCleaner::clean($html, 'mwoffliner 1.17.2'));
        self::assertSame("Formula\tH2O\n\nWater is wet.\n\nHistory\n\nOld.", $text);
    }

    public function testStackExchangeRebuildsQuestionAndAnswers(): void
    {
        $html = <<<'HTML'
            <body><header class="site-header">Home Improvement</header>
            <div id="mainbar">
              <div id="question" data-score="38"><div class="js-vote-count">38</div>
                <div class="s-prose js-post-body"><p>How do I fix it?</p></div>
                <div class="s-user-card">asked by juan</div>
                <div class="comments">Nice question</div></div>
              <div id="answers">
                <div id="answer-17" class="answer accepted-answer" data-score="15">
                  <div class="js-post-body"><p>Like this.</p></div><div class="s-user-card">braiam</div></div>
                <div id="answer-18" class="answer" data-score="-2">
                  <div class="js-post-body"><p>Not like this.</p></div></div>
              </div></div></body>
            HTML;
        self::assertSame(
            "Question\n\nHow do I fix it?\n\nAnswer (score 15, accepted)\n\nLike this.\n\nAnswer (score -2)\n\nNot like this.",
            HtmlCleaner::toText(HtmlCleaner::clean($html, 'sotoki v3.1.1')),
        );
        // pages that are not questions (tag listings, about) fall back to the generic profile
        $listing = '<body><nav>Menu</nav><main><p>Highest voted</p></main></body>';
        self::assertSame('Highest voted', HtmlCleaner::toText(HtmlCleaner::clean($listing, 'sotoki v3.1.1')));
    }

    public function testGenericPrefersMainAndDropsNavigation(): void
    {
        $html = '<body><header>Site</header><nav>Links</nav><main><h1>Title</h1><aside>Ad</aside>'
            . '<p>Body text.</p><button>Share</button></main><footer>Copyright</footer></body>';
        self::assertSame("Title\n\nBody text.", HtmlCleaner::toText(HtmlCleaner::clean($html)));

        // without a main element, the body minus its header and footer
        $html = '<body><header>Site</header><div><p>Only this.</p></div><footer>(c)</footer></body>';
        self::assertSame('Only this.', HtmlCleaner::toText(HtmlCleaner::clean($html, 'zimit 3.1.3')));
    }

    public function testToTextLayout(): void
    {
        $html = "<h2>Lists</h2><ul><li>one</li><li>two  \n words</li></ul>"
            . "<pre>func main() {\n    fmt.Println(1)\n}</pre>"
            . '<p>a<br>b <b>bold</b> end</p><table><tr><td>x</td><td>y</td></tr><tr><td>z</td></tr></table>';
        self::assertSame(
            "Lists\n\none\ntwo words\n\nfunc main() {\n    fmt.Println(1)\n}\n\na\nb bold end\n\nx\ty\nz",
            HtmlCleaner::toText($html),
        );
        self::assertSame('', HtmlCleaner::toText('<script>var x;</script><style>p{}</style>'));
    }

    public function testNonAsciiTextSurvives(): void
    {
        // no charset declaration: must still be read as UTF-8
        $html = '<main><p>ᓃᔥᑕᒻᐹᔅᑌᒋᓂᑲᓐ — café</p></main>';
        self::assertSame('ᓃᔥᑕᒻᐹᔅᑌᒋᓂᑲᓐ — café', HtmlCleaner::toText(HtmlCleaner::clean($html)));
    }
}
