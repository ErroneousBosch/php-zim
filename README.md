# php-zim

[![CI](https://github.com/ErroneousBosch/php-zim/actions/workflows/ci.yml/badge.svg)](https://github.com/ErroneousBosch/php-zim/actions/workflows/ci.yml)

Read OpenZIM files in pure PHP — the reader-side equivalents of ZimTools'
`zimcheck` (validation) and `zimdump` (listing/extraction).

## AI Coding Statement

This was done as an experiment by the repository owner to check the capabilities of AI coding. Initial code was laid down by Qwen4, then checked and expanded by Claude.

I claim none of it and do not consider it my product. It was built to fill a niche and to try something out.

## Requirements

- PHP >= 8.4
- Every codec uses its native PHP extension when installed and otherwise
  falls back to a CLI tool:

  | codec  | extension | CLI fallback    |
  |--------|-----------|-----------------|
  | zlib   | ext-zlib  | `python3`       |
  | zstd   | ext-zstd  | `zstd -dc`      |
  | bzip2  | ext-bz2   | `bzip2 -dc`     |
  | lzma   | —         | `xz -dc`        |

## Usage

```php
$zim = OpenZim\ZimArchive::open('archive.zim');

$zim->getUuid();        // archive UUID
$zim->getEntryCount();  // directory entries
$zim->getMainEntry();   // main entry (Dirent)
$zim->getMetadata();    // ['Title' => ..., 'Name' => ..., 'Language' => ..., ...]
$zim->getMetadataItem('Illustration_48x48@1');  // any single item, binary included

foreach ($zim->entries() as $entry) {
    echo $entry->namespace, '/', $entry->path, ' -> ', $entry->title, "\n";
}

// HTML articles only (no redirects, resources or metadata), keyed by index;
// contentOnly also drops non-content pages (StackExchange user profiles, ...)
foreach ($zim->articles(frontOnly: true, clusterOrder: true, contentOnly: true) as $index => $entry) {
    $markdown = $zim->getMarkdown($index);
}

// documents: articles, or a scraper's real content where it is not HTML
// (freeCodeCamp lessons, YouTube and TED transcripts, Gutenberg books)
foreach ($zim->documents(clusterOrder: true, language: 'en') as $index => $document) {
    $document->title;  // also ->path, ->html (fragment), ->url, ->language
    $chunks = $zim->getDocumentChunks($document, maxChars: 2000);
}

// worker 2 of 4, resuming after the last article it finished
foreach ($zim->articles(clusterOrder: true, contentOnly: true, shard: 2, shards: 4, resumeAfter: $saved) as $index => $entry) {
    // ... process, then save $index
}

$html = $zim->getContent($index);  // resolves redirects
$md = $zim->getMarkdown($index);   // same content converted to Markdown
$text = $zim->getText($index);     // main content only, as plain text, images as "[Image: <alt>]"
$md = $zim->getMarkdown($index, clean: true);  // main content only, as Markdown
$html = $zim->getCleanHtml($index);  // main content only, as an HTML fragment

foreach ($zim->getChunks($index, maxChars: 2000, overlapChars: 200) as $chunk) {
    $chunk->headings;                  // ['History', 'Early period']
    $chunk->withContext($entry->title);  // "Water › History › Early period\n\n<text>"
    $chunk->id;                        // content-derived UUID (v5)
}

$zim->getArchiveKey();          // 'wikiciv_en_all/maxi' (Name/Flavour; stable across releases)
$zim->getContentHash($index);   // xxh128 of the raw content
$zim->getSourceUrl($index);     // 'https://wikiciv.org/index.php/Water', or null
$zim->getAliases($index);       // ['Cilantro'] for Coriander: titles of redirects to it
$zim->getLinks($index);         // outbound <a href> links in the main content, resolved to entries

// re-index after a new release: only touch what changed
$new = OpenZim\ZimArchive::open('wikiciv_en_all_maxi_2026-12.zim');
foreach ($new->diff(OpenZim\ZimArchive::open('wikiciv_en_all_maxi_2026-11.zim')) as $change) {
    // $change: ['change' => 'added'|'removed'|'changed', 'path' => ..., 'index' => ..., 'oldIndex' => ...]
}
$zim->extract('./out');           // zimdump-identical dump, redirects as HTML pages
$zim->extract('./out', redirects: false);  // content only

$refs = $zim->getReferences($index);             // images/CSS/scripts/media it references
$imgs = $zim->getReferences($index, ['image']);  // filter by type or extension ('.png' works too)
$imgs[0]['alt'];      // 'Tree trunk from a birds-eye view'; ['caption'] => 'Tree trunk'

$checks = $zim->validate(deep: true);  // zimcheck-style integrity report
```

## Command line: export chunks as JSON Lines

`bin/zim2jsonl` (installed as `vendor/bin/zim2jsonl`) writes one JSON object
per chunk, ready for an embedding pipeline in any language:

```bash
vendor/bin/zim2jsonl wikipedia_en_all_maxi.zim -o chunks.jsonl
vendor/bin/zim2jsonl archive.zim -o chunks.jsonl --resume      # after a crash
vendor/bin/zim2jsonl archive.zim -o part-0.jsonl --shard 0/4   # one of 4 workers
```

```json
{"id":"08e6c9ec-ce1e-51ca-9ce1-427debd49a85","archive":"wikiciv_en_all/maxi","index":1,
 "path":"Abacus","title":"Abacus","url":"https://wikiciv.org/index.php/Abacus","language":"eng",
 "headings":[],"ordinal":0,"text":"An Abacus is a tool used for ...",
 "embed_text":"Abacus\n\nAn Abacus is a tool used for ...","aliases":[]}
```

Embed `embed_text` (the chunk with its title and heading trail) and store
the rest as payload, keyed by `id`. It exports `documents()`, so
freeCodeCamp, YouTube, TED and Gutenberg archives give their lessons,
videos, talks and books; `--language CODE` picks the transcript language.
For HTML archives the defaults are the RAG settings (`frontOnly`,
`contentOnly`, `clusterOrder`); `--all` drops the filtering, and
`--max-chars`, `--overlap`, `--include`, `--exclude`, `--no-aliases`,
`--no-images` and `--limit` adjust the rest (`--help` lists them). Each article's lines
are written at once, and `--resume` trims an interrupted file back to its
last complete article and continues after it: the result is byte-identical
to an uninterrupted run. About 2,400 articles/s on DIY StackExchange.

## Notes

- Entries live in namespaces; modern Kiwix archives use `C` for content
  (older files use `A`), `M` for metadata, `W` for well-known entries.
- `validate(true)` decompresses every cluster — heavy for very large archives.
- Decompressed clusters are cached in an LRU with a 64 MiB budget
  (`ZimArchive::open($path, $clusterCacheBytes)`; 0 disables caching). The
  most recent cluster is always kept, so peak use is the budget plus the
  largest single cluster.
- `validate(true)` also runs the `zimcheck` CLI when installed and merges its
  findings in as `zimcheck.*` entries; without the tool only the built-in
  checks run. See [zim-tools versions](#zim-tools-versions).
- `articles()` yields non-redirect HTML entries from the content namespace
  (`C`, or `A` before format 6.1). `frontOnly` keeps those listed in
  `X/listing/titleOrdered/v1`; archives without that listing (format 5)
  yield every article. `clusterOrder` reads each cluster at most once.
  `include`/`exclude` take PCRE patterns matched against the path.
  `contentOnly` keeps a scraper's content paths (`ZimArchive::CONTENT_PATHS`;
  sotoki: `questions/<id>/` only, which drops user profiles, tag listings
  and index pages: 92,847 of 165,653 front articles remain on DIY
  StackExchange) and skips meta-refresh stub pages (mwoffliner soft
  redirects, and the forwarding shells of JavaScript-app scrapers such as
  freeCodeCamp, YouTube and Gutenberg, whose text is not in HTML; read
  those with `documents()`).
  `resumeAfter: $lastIndex` continues an interrupted run right after the
  last finished article, in either order; `shard: $k, shards: $n` splits a
  run between processes by cluster (cluster number modulo n), so no two
  workers decompress the same cluster. Shards are as even as the cluster
  layout allows: within 0.2% on DIY StackExchange (1,131 clusters), but an
  archive whose articles sit in two clusters splits at most two ways.
- The title index is not parsed (many writers omit it); `findEntry()`
  binary-searches the path-sorted directory pointer list instead, and
  `validate()` reports archives that break that order (`path-order`).
- Directory pointers are read on demand in 8 KiB pages, so `open()` uses
  constant memory regardless of entry count.
- `getMarkdown()` runs `league/html-to-markdown` with `strip_tags` enabled so
  div/span scaffolding in ZIM articles does not survive; it needs ext-dom and
  ext-xml (pulled in by the dependency itself).
- Cleaning (`getCleanHtml()`, `getText()`, `getMarkdown(clean: true)`)
  keeps an article's main content and picks a profile from the `Scraper`
  metadata: **mwoffliner** keeps the parser output without reference lists,
  citation markers, edit links, navboxes, tables of contents or the ZIM
  footer (infoboxes stay); **sotoki** rebuilds question pages as the
  question plus each answer under an `Answer (score N, accepted)` heading,
  without votes, user cards or comments; **anything else** keeps the first
  `main`/`article`/`[role=main]` element (or the body) without navigation,
  headers, footers and asides. The page title is not included; use the
  entry's `title`. `getText()` keeps `<pre>` formatting and puts table
  cells on tab-separated lines. Uses PHP 8.4's `Dom\HTMLDocument` (HTML5
  parser), always reading content as UTF-8.
- `getChunks()` splits the cleaned content for embedding (`Chunker`, also
  usable on its own). Headings define sections and a chunk never spans two;
  paragraphs, lists, tables and code are packed up to `maxChars`
  characters (not tokens) and split only when one block alone is too long
  (at lines, then sentences, then words). Layout tables are read as
  containers. `overlapChars` repeats the previous chunk's tail, from a
  sentence boundary where possible; chunks never exceed `maxChars`. Short
  sections give short chunks.
- Image alt text is part of the text (`getText()`, `getChunks()`,
  `getDocumentChunks()`, `Chunker`, `HtmlCleaner::toText()`; `images:
  false` leaves it out) as `[Image: <alt>]` where it describes the image
  (`HtmlCleaner::imageText()`). Placeholders ("enter image description
  here", "image"), file names, alt texts under three letters, icons
  (both sides at most 48 px), presentational images and alt text the
  figure caption already contains are skipped; captions themselves are
  ordinary text. On the samples: 16 of 526 wikiciv images (most are empty
  or a Wikipedia link icon), about 40% of DIY StackExchange images (half
  carry the uploader's placeholder). `getReferences()` gives every image's
  raw `alt` and `caption`, e.g. for multimodal embedding.
- Chunk ids are version-5 UUIDs of the archive key, the entry path, the
  heading trail and the chunk text, so an unchanged chunk keeps its id when
  the rest of its article changes. To re-index a changed article, embed the
  ids you have not stored and delete stored ids for that path that are
  gone. UUIDs suit every vector store, including those that accept only
  UUIDs or integers (Qdrant).
- `documents()` yields `Document` objects (index, path, title, HTML
  fragment, url, language). Archives from scrapers with a reader in
  `DocumentReaders` are read from their real content, the rest are
  `articles(frontOnly, contentOnly)` with `getCleanHtml()` and
  `getSourceUrl()` (`all: true` drops those filters), so for HTML archives
  `getDocumentChunks()` gives the same chunks and ids as `getChunks()`.
  `include`/`exclude`, `resumeAfter` and `shard`/`shards` work as in
  `articles()`. Readers: **fcc2zim** (lesson Markdown: description,
  instructions, transcript and explanation; no hints, tests or solutions),
  **youtube2zim** (title, description and the subtitle transcript split by
  chapter, or the chapter list without subtitles; YouTube URL),
  **ted2zim** (speaker, description and transcript) and **papers2zim**
  (Gutenberg books with author and gutenberg.org URL, without the licence
  boilerplate). Transcript languages follow `language`, then the archive's
  `Language` metadata, then English; `Document::$language` reports the one
  used. A reader is a `DocumentReader`; `entriesWithPrefix()` lists entries
  under a path prefix.
- `getSourceUrl()` gives the original web address for citations: the
  page's `<link rel="canonical">`/`og:url` (mwoffliner writes one for every
  article), else `https://<site>/<path>` for sotoki (site from `Name`) and
  `https://<path>` for zimit (path starts with the host). Other scrapers
  return null rather than a guess. `SourceUrl::guess()` works without an
  archive.
- `getAliases()` lists the titles of redirects that lead to an article
  (chains followed; case-only variants dropped), for synonyms in chunk
  metadata. The first call builds a sorted index (8 bytes per redirect;
  ~26 µs per redirect to build). Scrapers in `ALIASLESS_SCRAPERS` (sotoki,
  whose redirects are unnamed `a/<id>` shortcuts) return none.
- `getLinks()` lists an article's outbound `<a href>` links with anchor
  text, resolved like `getReferences()` and followed through redirects to
  the final entry (one item per target; external links have `index` null).
  By default only the main content counts (`getCleanHtml()`), so navigation
  and reference lists do not; `clean: false` scans the whole page. Absolute
  links to the archive's own site map back to entries (sotoki, zimit), and
  sotoki's `//:None/...` internal links (a sotoki 3.x quirk) are read as
  relative.
- `diff()` walks both archives' `articles()` in path order side by side
  (constant memory; ~7 s for 165k articles) and compares raw content. A
  scraper template change can mark most articles changed; content-derived
  chunk ids still limit re-embedding to text that changed (88% of chunks
  kept their id between the installgentoo maxi and nopic builds).
- `getReferences()` scans resource-bearing tags (`img`, `link`, `script`,
  `source`, `video`, `audio`, `embed`, `object`, `track`, `iframe`, inline
  CSS `url()`), resolves internal references relative to the entry's
  directory (as written first, then percent-decoded once), and reports
  external URLs with `index => null`. Navigation `<a href>` links are
  excluded.
- `extract()` mirrors `zimdump dump`: format 6.1+ archives write only the
  `C` namespace at the top level (older ones use `<namespace>/`
  directories), and each redirect becomes zimdump's meta-refresh page with a
  relative, percent-encoded URL to its final target. Entries are written in
  libzim's cluster order (as zimdump does), so each cluster is decompressed
  once; anything that cannot be written in place (paths ending in `/`, a file
  blocking a directory, names the filesystem rejects) is parked in
  `_exceptions/`. Output is byte-identical
  to zim-tools 3.2.0 on the sample, the format-5.0 `installgentoo` archives
  (see `tests/OldFormatZimArchiveTest.php`), `tests/fixtures/redirects.zim` and
  `collisions.zim`
  (regenerate with `tests/fixtures/make-redirects-zim.php`).
- Compression ids follow the ZIM spec: 0 and 1=none, 2=zlib, 3=bzip2,
  4=lzma (xz), 5=zstd. Clusters whose payload does not match their codec id are retried as raw
  (some writers emit raw data under a non-zero id).

## zim-tools versions

The library never needs zim-tools, but `validate(true)` merges `zimcheck`
results and `extract()` is tested byte-for-byte against `zimdump`. Their
behaviour differs by version, so the library adapts:

- **zimcheck runs twice**: libzim's integrity test alone (`-I`), then the
  content checks (`ZimTools::ZIMCHECK_CONTENT`). Since zim-tools 3.4.2 a
  failing integrity test makes an all-in-one run skip every content check
  (its JSON is then just `status: false` with no logs); split runs give the
  same findings on every version.
- The integrity verdict is reported as `zimcheck.integrity` with the
  zim-tools/libzim versions and libzim's reason (printed only on stderr).
  libzim rejects archives without a header title index, which current
  writers such as mwoffliner and sotoki omit (they ship
  `X/listing/titleOrdered/v1` instead); that case is a warning, anything else
  an error.
- `ZimcheckReport` parses the JSON with every field optional (the schema is
  unchanged from 3.2.0 to 3.8.0, but 3.8.0 streams logs and may add `quick`).
- `ZimTools::version()` / `libzimVersion()` read `--version` output.

| zim-tools (libzim) | zimcheck merge | zimdump byte-identical | where |
|--------------------|----------------|------------------------|-------|
| 3.2.0 (8.2.1)      | verified | verified | local install |
| 3.5.0 (9.2.3)      | verified | verified | CI (Ubuntu package); local via Docker |
| 3.8.0 (9.8.2)      | verified | verified | local via Docker; CI matrix (Docker) |

zimcheck's *verdicts* differ by version even though the library merges them
the same way. On the bundled sample: libzim 8.2.1 and 9.2.3 fail the
integrity test (missing header title index), 9.8.2 passes it; zimcheck 3.2.0
and 3.5.0 report a false `url_internal` for `Template:Clade/styles.css`, which
is Lua source text inside a `<pre>` in `Module:Clade`, while 3.8.0 does not.

### Testing against other zim-tools versions

`bin/zim-tools-docker/` runs `zimcheck`/`zimdump` from the official image as
if installed, so the suite can target any published version without
installing it:

```bash
PATH="$PWD/bin/zim-tools-docker:$PATH" composer test          # 3.8.0 (default)
ZIM_TOOLS_IMAGE=ghcr.io/openzim/zim-tools:3.5.0 \
  PATH="$PWD/bin/zim-tools-docker:$PATH" composer test
```

It mounts the working directory and the directories of absolute path
arguments at the same paths and runs as the calling user.

## Demo page (ddev)

The repo is also a ddev project. With Docker running:

```bash
ddev start
# then open https://php-zim.ddev.site/
```

The root `index.php` renders a live demo: environment with extension/CLI
fallback status, archive overview, on-demand validation (including merged
zimcheck findings when that tool is installed), and an entry browser with a
content view. Query params: `?file=` (any .zim inside the project),
`?validate=quick|deep` (run validation; off by default because it reads the
whole archive),
`?q=` (filter by path or title), `?entry=` (view an entry),
`?view=markdown` (render a text/html entry as Markdown instead of raw HTML).
`.ddev/config.yaml` adds the `zstd` CLI to the web container so the
decompression fallback works there without ext-zstd.

## Tests & quality gates

```bash
composer install
composer test      # PHPUnit against the bundled sample archive
composer analyse   # PHPStan (level max)
composer fix       # PHP CS Fixer (PSR-12)
```

Tests run against the bundled sample archive
(`openZIM_wikiciv_en_all_maxi.zim`) and skip when it is absent.
`tests/ZimFixture.php` builds tiny synthetic archives with a non-libzim
section layout and every codec id. `LargeZimArchiveTest` (group
`large-archive`) runs against the ~2 GB
`openZIM_diy.stackexchange.com_en_all_.zim` when present; exclude it with
`vendor/bin/phpunit --exclude-group large-archive`.

CI (`.github/workflows/ci.yml`) runs PHPUnit on PHP 8.4 and 8.5 with
ext-zstd/ext-bz2, the CLI decompressors and Ubuntu's `zim-tools`, downloads
the format-5.0 archives (checksum-verified, cached), and runs PHPStan and
PHP CS Fixer on PHP 8.4. The ~2 GB large-archive group is excluded.
