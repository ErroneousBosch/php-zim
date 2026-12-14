<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use OpenZim\ZimArchive;
use OpenZim\ZimTools;

/** A string query parameter; arrays (?x[]=...) and absent params give $default. */
$param = static function (string $name, string $default = ''): string {
    $value = $_GET[$name] ?? null;
    return is_string($value) ? $value : $default;
};

$root = __DIR__;
$fileParam = $param('file', 'openZIM_wikiciv_en_all_maxi.zim');
$path = realpath($root . '/' . $fileParam) ?: realpath($fileParam);
if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !str_ends_with(strtolower($path), '.zim')) {
    http_response_code(400);
    exit('`file` must point to a .zim archive inside the project directory.');
}

$zim = ZimArchive::open($path);
$header = $zim->getHeader();
// validation reads the whole file (MD5) and, when deep, decompresses every
// cluster and runs zimcheck: opt-in via ?validate=quick|deep
$validate = $param('validate');
$checks = match ($validate) {
    'quick' => $zim->validate(false),
    'deep' => $zim->validate(true),
    default => null,
};

$q = trim($param('q'));
// stream the entries: keep only the rows shown, count the rest
$matchCount = 0;
$shown = [];
$mimes = [];
foreach ($zim->entries() as $entry) {
    $mimes[$entry->mimeType] = true;
    if ($q === '' || str_contains($entry->path, $q) || str_contains($entry->title, $q)) {
        $matchCount++;
        if (count($shown) < 50) {
            $shown[] = $entry;
        }
    }
}

$detail = $content = null;
$detailError = null;
$entryParam = filter_var($param('entry'), FILTER_VALIDATE_INT);
if (is_int($entryParam)) {
    try {
        $detail = $zim->getEntry($entryParam);
        $content = $zim->getContent($detail->index);
    } catch (\Throwable $e) {
        $detailError = $e->getMessage();
    }
}
$markdown = null;
if ($detail !== null && $content !== null && $detail->mimeType === 'text/html'
    && $param('view') === 'markdown') {
    try {
        $markdown = $zim->getMarkdown($detail->index);
    } catch (\Throwable) {
        // conversion failed; stay on the HTML view
    }
}

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$url = static fn (array $params): string => '?' . http_build_query($params + ['file' => $fileParam]);

$zimcheck = ZimTools::available('zimcheck');
$envRows = [
    'PHP' => PHP_VERSION,
    'ext-zlib' => extension_loaded('zlib') ? 'loaded' : 'missing (CLI fallback)',
    'ext-zstd' => extension_loaded('zstd') ? 'loaded' : 'missing (CLI fallback)',
    'ext-bz2' => extension_loaded('bz2') ? 'loaded' : 'missing (CLI fallback)',
    'zimcheck CLI' => $zimcheck
        ? sprintf('%s (libzim %s), merged into validation', ZimTools::version('zimcheck') ?? 'unknown version', ZimTools::libzimVersion('zimcheck') ?? '?')
        : 'not installed (native checks only)',
    'zimdump CLI' => ZimTools::available('zimdump') ? (ZimTools::version('zimdump') ?? 'unknown version') : 'not installed',
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>php-zim demo</title>
<style>
body { font: 14px/1.5 system-ui, sans-serif; margin: 2em auto; max-width: 60em; color: #222; }
h1 { font-size: 1.4em; } h2 { font-size: 1.1em; margin-top: 1.6em; }
table { border-collapse: collapse; width: 100%; }
th, td { border: 1px solid #ccc; padding: 4px 8px; text-align: left; vertical-align: top; }
th { background: #f0f0f0; }
.ok { color: #170; } .error { color: #b00; font-weight: bold; } .warning { color: #a60; }
pre { background: #f6f6f6; padding: 8px; overflow-x: auto; max-height: 30em; }
code { background: #f0f0f0; padding: 0 3px; }
</style>
</head>
<body>
<h1>php-zim demo</h1>
<p>Reading <code><?= $e($path) ?></code> (<?= number_format((int) filesize($path)) ?> bytes)
with pure PHP<?= $zimcheck ? ' plus the zimcheck CLI for validation' : '' ?>.</p>

<h2>Environment</h2>
<table>
<?php foreach ($envRows as $name => $value): ?>
<tr><th><?= $e($name) ?></th><td><?= $e($value) ?></td></tr>
<?php endforeach; ?>
</table>

<h2>Archive overview</h2>
<table>
<tr><th>Format version</th><td><?= $header['major'] ?>.<?= $header['minor'] ?></td></tr>
<tr><th>UUID</th><td><code><?= $e($zim->getUuid()) ?></code></td></tr>
<tr><th>Entries</th><td><?= number_format($zim->getEntryCount()) ?></td></tr>
<tr><th>Clusters</th><td><?= $header['clusterCount'] ?></td></tr>
<tr><th>MIME types</th><td><?= count($mimes) ?> distinct in use</td></tr>
<tr><th>Title index</th><td><?= $header['titleIdxPos'] === -1 ? 'absent' : 'present' ?></td></tr>
</table>

<h2>Validation<?= $checks === null ? '' : ' (' . $e($validate) . ')' ?></h2>
<p><a href="<?= $e($url(['validate' => 'quick'])) ?>">Run quick validation</a> (header, pointers, entries, MD5)
· <a href="<?= $e($url(['validate' => 'deep'])) ?>">Run deep validation</a> (also decompresses every cluster<?= $zimcheck ? ' and runs zimcheck' : '' ?>; slow on large archives)</p>
<?php if ($checks !== null): ?>
<p><?= count($checks) ?> checks; <?= count(array_filter($checks, static fn (array $c): bool => !$c['ok'] && $c['level'] === 'error')) ?> errors.</p>
<table>
<tr><th>Check</th><th>Level</th><th>Result</th><th>Message</th></tr>
<?php foreach ($checks as $c): ?>
<tr>
<td><?= $e($c['check']) ?></td>
<td class="<?= $e($c['level']) ?>"><?= $e($c['level']) ?></td>
<td class="<?= $c['ok'] ? 'ok' : $e($c['level']) ?>"><?= $c['ok'] ? 'ok' : 'FAIL' ?></td>
<td><?= $e($c['message']) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Entries</h2>
<form><input type="hidden" name="file" value="<?= $e($fileParam) ?>">
<input name="q" value="<?= $e($q) ?>" placeholder="filter path or title">
<button>Filter</button>
</form>
<p><?= number_format($matchCount) ?> matching entries<?= $matchCount > count($shown) ? ', showing first ' . count($shown) : '' ?>.</p>
<table>
<tr><th>#</th><th>NS</th><th>MIME</th><th>Path</th><th>Title</th><th>Kind</th></tr>
<?php foreach ($shown as $entry): ?>
<tr>
<td><?= $entry->index ?></td>
<td><?= $e($entry->namespace) ?></td>
<td><?= $e($entry->mimeType) ?></td>
<td><a href="<?= $e($url(['entry' => $entry->index])) ?>"><?= $e($entry->path) ?></a></td>
<td><?= $e($entry->title) ?></td>
<td><?= $entry->isRedirect ? 'redirect' : 'article' ?></td>
</tr>
<?php endforeach; ?>
</table>

<?php if ($detailError !== null): ?>
<h2>Entry <?= $e((string) $entryParam) ?></h2>
<p class="error"><?= $e($detailError) ?></p>
<?php elseif ($detail !== null): ?>
<h2>Entry <?= $detail->index ?></h2>
<p><?= $e($detail->namespace) ?> / <code><?= $e($detail->path) ?></code> / <?= $e($detail->mimeType) ?>
<?= $detail->isRedirect ? '(redirect)' : '' ?><?= $content === null ? '' : ' / ' . number_format(strlen($content)) . ' bytes of content' ?><?=
    $detail->mimeType === 'text/html' && $content !== null
        ? ' — <a href="' . $e($url(['entry' => $detail->index, 'view' => $markdown !== null ? 'html' : 'markdown'])) . '">'
            . ($markdown !== null ? 'View as HTML' : 'View as Markdown') . '</a>'
        : '' ?></p>
<?php if ($content !== null): ?>
<?php $body = $markdown ?? $content; ?>
<pre><?= $e(substr($body, 0, 4000)) ?><?= strlen($body) > 4000 ? "\n… truncated" : '' ?></pre>
<?php if ($detail->mimeType === 'text/html'): ?>
<h2>Rendered HTML</h2>
<p>The extracted HTML rendered in a sandboxed iframe; internal ZIM resources
(images, CSS) will not load.</p>
<iframe sandbox srcdoc="<?= $e($content) ?>" title="Rendered entry"
 style="width: 100%; height: 40em; border: 1px solid #ccc;"></iframe>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
