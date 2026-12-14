<?php

declare(strict_types=1);

namespace OpenZim;

/**
 * One `zimcheck --json` run, parsed defensively.
 *
 * The JSON schema is the same from zim-tools 3.2.0 to 3.8.0 (top-level
 * zimcheck_version, checks, file_name, file_uuid, status, logs; each log
 * has check, level, message plus check-specific fields), but what gets
 * emitted differs by version:
 *
 * - >= 3.4.2 skips every content check when libzim's integrity test fails,
 *   so a failing all-in-one run has status=false and empty logs.
 * - A failing integrity test never produces a log entry in any version;
 *   libzim explains it only on stderr (see reasons()).
 * - 3.8.0 streams logs before status and may add "quick".
 *
 * Every field is therefore optional here.
 */
final readonly class ZimcheckReport
{
    /**
     * @param list<string> $checks checks zimcheck ran
     * @param list<array{check: string, level: 'error'|'warning', message: string, details: array<string, mixed>}> $findings
     */
    public function __construct(
        public ?string $version,
        public bool $passed,
        public array $checks,
        public array $findings,
        public string $stderr = '',
    ) {
    }

    /** @throws \RuntimeException when stdout holds no JSON object */
    public static function fromOutput(string $stdout, string $stderr = ''): self
    {
        $json = json_decode($stdout, true);
        if (!is_array($json)) {
            $err = trim($stderr);
            throw new \RuntimeException('zimcheck produced no parsable JSON' . ($err !== '' ? ': ' . $err : ''));
        }

        $checks = [];
        foreach (is_array($json['checks'] ?? null) ? $json['checks'] : [] as $check) {
            if (is_string($check)) {
                $checks[] = $check;
            }
        }

        $findings = [];
        foreach (is_array($json['logs'] ?? null) ? $json['logs'] : [] as $log) {
            if (!is_array($log)) {
                continue;
            }
            $details = $log;
            unset($details['check'], $details['level'], $details['message']);
            $findings[] = [
                'check' => is_string($log['check'] ?? null) ? $log['check'] : 'unknown',
                // zimcheck's tags: ERROR, WARNING, INFO
                'level' => in_array($log['level'] ?? null, ['WARNING', 'INFO'], true) ? 'warning' : 'error',
                'message' => is_scalar($log['message'] ?? null) ? (string) $log['message'] : '',
                'details' => array_filter($details, static fn (mixed $k): bool => is_string($k), ARRAY_FILTER_USE_KEY),
            ];
        }

        return new self(
            version: is_string($json['zimcheck_version'] ?? null) ? $json['zimcheck_version'] : null,
            passed: ($json['status'] ?? false) === true,
            checks: $checks,
            findings: $findings,
            stderr: $stderr,
        );
    }

    /**
     * Explanations libzim printed to stderr (e.g. which integrity check
     * failed), without zimcheck's own [INFO]/[ERROR] lines.
     *
     * @return list<string>
     */
    public function reasons(): array
    {
        $reasons = [];
        foreach (preg_split('/\R/', $this->stderr) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '[')) {
                $reasons[] = $line;
            }
        }
        return $reasons;
    }
}
