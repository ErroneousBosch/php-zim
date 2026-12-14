<?php

declare(strict_types=1);

// Turns PHPUnit JUnit XML failures/errors into GitHub Actions error
// annotations, so they show inline on pull requests and through the
// public check-runs API (job logs need authentication).
// Usage: php .github/scripts/junit-annotations.php junit.xml

$file = $argv[1] ?? 'junit.xml';
if (!is_file($file)) {
    fwrite(STDERR, "No JUnit report at $file\n");
    exit(0);
}
$xml = simplexml_load_file($file);
if ($xml === false) {
    fwrite(STDERR, "Unreadable JUnit report $file\n");
    exit(0);
}
$escapeData = static fn (string $s): string => strtr($s, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);
$escapeProperty = static fn (string $s): string => strtr($escapeData($s), [':' => '%3A', ',' => '%2C']);
$root = getenv('GITHUB_WORKSPACE') ?: getcwd();

foreach ($xml->xpath('//testcase[failure or error]') ?: [] as $case) {
    $problem = $case->failure ?? $case->error;
    $text = trim((string) $problem);
    // PHPUnit appends "file:line" frames; point at the first one inside the repo
    $where = '';
    if (preg_match('#(' . preg_quote((string) $root, '#') . '/[^\s:]+):(\d+)#', $text, $m) === 1) {
        $where = 'file=' . $escapeProperty(substr($m[1], strlen((string) $root) + 1)) . ',line=' . $m[2] . ',';
    }
    $title = (string) $case['class'] . '::' . (string) $case['name'];
    echo '::error ', $where, 'title=', $escapeProperty($title), '::', $escapeData(substr($text, 0, 4000)), "\n";
}
