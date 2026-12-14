<?php

declare(strict_types=1);

namespace OpenZim;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Detection and execution of the ZimTools command-line utilities.
 *
 * zimcheck is used by ZimArchive::validate() when installed; everything
 * else in the library is pure PHP.
 */
final class ZimTools
{
    /** @var array<string, bool> */
    private static array $available = [];

    public static function available(string $tool): bool
    {
        return self::$available[$tool] ??= (new ExecutableFinder())->find($tool) !== null;
    }

    /**
     * Run `zimcheck --json FILE` and return the decoded report.
     * The exit status is ignored: the verdict lives in the JSON.
     *
     * @return array<array-key, mixed>
     */
    public static function zimcheck(string $file): array
    {
        $process = new Process(['zimcheck', '--json', $file]);
        $process->run();
        $report = json_decode($process->getOutput(), true);
        if (!is_array($report)) {
            $err = trim($process->getErrorOutput());
            throw new \RuntimeException('zimcheck produced no parsable JSON' . ($err !== '' ? ': ' . $err : ''));
        }
        return $report;
    }
}
