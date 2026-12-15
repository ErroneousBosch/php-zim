# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/) (0.x: the API may still change
between minor versions).

## [Unreleased]

### Added

- `getMetadata()`: the archive's text metadata from the M namespace
  (Title, Name, Language, Date, Source, Scraper, ...), cached after the
  first call; `getMetadataItem()` reads any single item, including binary
  ones such as `Illustration_48x48@1`.
- `articles()`: iterate HTML content articles only, keyed by entry index,
  scanning just the content namespace. `frontOnly` keeps the front articles
  listed in `X/listing/titleOrdered/v1` (e.g. drops paginated StackExchange
  tag listings); `clusterOrder` yields in cluster order for bulk passes.
- `articles()` filters: `include`/`exclude` path patterns and
  `contentOnly` (per-scraper content paths, e.g. sotoki questions only,
  and no meta-refresh stub pages).
- `bin/zim2jsonl` and `JsonlExporter`: export chunks as JSON Lines (id,
  archive, path, title, url, language, headings, text, embed_text,
  aliases), with crash-safe `--resume` and `--shard K/N`. Registered as a
  Composer binary. PHPStan now also checks the script.
- `documents()` and per-scraper readers: text documents (`Document`)
  from archives whose content is not HTML articles: freeCodeCamp lessons
  (fcc2zim), YouTube videos with subtitle transcripts by chapter
  (youtube2zim), TED talks with transcripts (ted2zim) and Gutenberg books
  (papers2zim, with a cleaning profile that drops the licence
  boilerplate). Other archives yield their articles, with the same chunk
  ids as `getChunks()`. `getDocumentChunks()`, `entriesWithPrefix()`,
  `DocumentReader`, `Vtt` and `Languages` support them. `zim2jsonl` and
  `JsonlExporter` now export documents (`--language` for transcripts);
  the record's `language` is the transcript's where one was used.
- Image alt text in text and chunks: images whose alt text describes them
  read as `[Image: <alt>]` in `getText()`, `getChunks()`,
  `getDocumentChunks()` and `Chunker` (`images: false` and `zim2jsonl
  --no-images` turn it off). Placeholders, file names, icons and alt text
  repeated by the caption are skipped (`HtmlCleaner::imageText()`).
  `getReferences()` items gain `alt` and `caption`.
- `getAliases()`: alternate titles from redirects (chains followed,
  case-only variants dropped; none for sotoki).
- `getLinks()`: outbound article links from the main content, resolved
  through redirects, with sotoki's `//:None/` links and same-site absolute
  URLs mapped back to entries. Directory references (`./`) now also match
  entries stored with a trailing slash.
- `articles()` resume and sharding: `resumeAfter` continues after the last
  finished article in either order; `shard`/`shards` split a run between
  processes by cluster.
- Content cleaning for text extraction: `getCleanHtml()`, `getText()` and
  `getMarkdown(clean: true)` keep an article's main content, with profiles
  chosen from the Scraper metadata (mwoffliner, sotoki, generic). The
  `HtmlCleaner` class is usable on its own.
- `getChunks()` / `Chunker`: heading-aware chunking of cleaned content
  into `Chunk` objects (text, ordinal, heading trail, `withContext()`),
  sized in characters with optional overlap.
- Re-indexing support: content-derived chunk ids (`Chunk::$id`, UUID v5),
  `getArchiveKey()` (Name/Flavour, stable across releases),
  `getContentHash()` (xxh128) and `diff()` (added/removed/changed
  articles between two releases, constant memory).
- `getSourceUrl()` / `SourceUrl`: an entry's original URL for citations
  (canonical link, sotoki site + path, zimit host path), null when unknown.
- sotoki cleaning labels the question and answers as h1 and demotes
  headings inside posts, so they stay under their answer.
- `ext-dom` is now a declared requirement (previously pulled in only by
  league/html-to-markdown).

## [0.1.0] - 2026-12-14

First release: a pure-PHP OpenZIM reader with zimcheck/zimdump-style
validation and extraction. Requires PHP 8.4+.

### Added

- `ZimArchive::open()` reads ZIM format 5 and 6, old (A/I/-) and new (C)
  namespace schemes, regardless of section layout (dirents before or after
  clusters, pointer lists anywhere).
- Entries: `entries()`, `getEntry()`, `getEntryCount()`, `getMainEntry()`
  and `findEntry()` (binary search over the path-sorted pointer list).
  Empty titles fall back to the path, per the spec.
- Content: `getContent()` (follows redirect chains, with loop detection),
  `getBlob()`, `getMarkdown()` (league/html-to-markdown) and
  `getReferences()` (images, CSS, scripts, media; internal ones resolved to
  entries, filterable by type or extension).
- Clusters: compression ids per the spec (0/1 none, 2 zlib, 3 bzip2,
  4 xz, 5 zstd), extended (8-byte offset) clusters, and a fallback for raw
  payloads stored under a non-zero id. Native extensions are used when
  present, otherwise the `python3`, `bzip2`, `xz` and `zstd` CLIs.
- Memory stays bounded on multi-GB archives: directory pointers are read on
  demand in 8 KiB pages, and decompressed clusters live in a byte-budget
  LRU (`open($path, $clusterCacheBytes)`, 64 MiB by default, 0 disables).
- `extract()`: byte-identical to `zimdump dump` (zim-tools 3.2.0, 3.5.0 and
  3.8.0) — cluster order, `_exceptions/` parking for unwritable paths,
  meta-refresh pages for redirects (`redirects: false` skips them), only the
  C namespace for format 6.1+ and `<namespace>/` directories for older
  archives. Throws when a file cannot be written even under `_exceptions/`.
- `validate()`: header, checksum, title index, pointer lists, every dirent,
  namespace/path order, MIME list and main entry; `validate(true)` also
  decompresses every cluster and merges `zimcheck` results when installed.
- zimcheck integration that gives the same findings on every zim-tools
  version: integrity (`-I`) and content checks run separately, results are
  parsed by `ZimcheckReport`, and `ZimTools::version()` /
  `libzimVersion()` report what is installed. A missing header title index
  (omitted by current writers; rejected by libzim 8.2.1 and 9.2.3, accepted
  by 9.8.2) is a warning, not an error.
- `bin/zim-tools-docker`: run the test suite against any published
  zim-tools image without installing it.
- Demo page (`index.php`, ddev) with environment report, on-demand
  validation and an entry browser.

### Changed since the unreleased `main` history

For anyone who used the code before this release:

- `ZimTools::zimcheck()` takes check flags and returns a `ZimcheckReport`
  instead of an array; the merged `zimcheck` summary entry became
  `zimcheck.integrity` and `zimcheck.content`.
- `getContent($index, false)` on a redirect throws instead of returning `''`.
- `extract()` writes only the C namespace for format 6.1+ archives, adds
  redirect pages, and writes in cluster order.
- `Decompressor` constants follow the spec (`ZLIB` is 2, `LZMA` is 4).
- The package is `erroneousbosch/php-zim`.

[Unreleased]: https://github.com/ErroneousBosch/php-zim/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/ErroneousBosch/php-zim/releases/tag/v0.1.0
