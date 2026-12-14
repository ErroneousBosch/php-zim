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
    /**
     * zimcheck flags for libzim's low-level integrity test alone. Run apart
     * from the content checks: since zim-tools 3.4.2 a failing integrity
     * test makes zimcheck skip every content check.
     */
    public const ZIMCHECK_INTEGRITY = ['-I'];

    /**
     * zimcheck content checks (metadata, favicon, main page, redundant,
     * internal/external URLs, empty, redirect loops). Checksum (-C) is left
     * out: ZimArchive::validate() computes the MD5 itself. Flags are stable
     * from zim-tools 3.2.0 through 3.8.0.
     */
    public const ZIMCHECK_CONTENT = ['-M', '-F', '-P', '-R', '-U', '-X', '-0', '-L'];

    /** @var array<string, bool> */
    private static array $available = [];
    /** @var array<string, array{tool: ?string, libzim: ?string}> */
    private static array $versions = [];

    public static function available(string $tool): bool
    {
        return self::$available[$tool] ??= (new ExecutableFinder())->find($tool) !== null;
    }

    /** zim-tools version of an installed tool (e.g. "3.5.0"); null when unknown or absent. */
    public static function version(string $tool): ?string
    {
        return self::versions($tool)['tool'];
    }

    /** libzim version a tool is linked against (e.g. "9.2.3"); null when unknown or absent. */
    public static function libzimVersion(string $tool): ?string
    {
        return self::versions($tool)['libzim'];
    }

    /**
     * Versions from `--version` output, e.g. "zim-tools 3.2.0\n\nlibzim 8.2.1\n+ libzstd ...".
     *
     * @return array{tool: ?string, libzim: ?string}
     */
    public static function parseVersions(string $output): array
    {
        $find = static fn (string $name): ?string => preg_match('/\b' . $name . '\s+(\d+(?:\.\d+)+)/', $output, $m) === 1
            ? $m[1]
            : null;
        return ['tool' => $find('zim-tools'), 'libzim' => $find('libzim')];
    }

    /**
     * Run `zimcheck --json [FLAGS] FILE`. The exit status is ignored: the
     * verdict lives in the JSON, and libzim's explanations on stderr are kept
     * in the report. $flags select checks (see ZIMCHECK_INTEGRITY and
     * ZIMCHECK_CONTENT); none means zimcheck's default (all checks).
     *
     * @param list<string> $flags
     */
    public static function zimcheck(string $file, array $flags = []): ZimcheckReport
    {
        $process = new Process(['zimcheck', '--json', ...$flags, $file]);
        $process->setTimeout(null);
        $process->run();
        return ZimcheckReport::fromOutput($process->getOutput(), $process->getErrorOutput());
    }

    /** @return array{tool: ?string, libzim: ?string} */
    private static function versions(string $tool): array
    {
        if (!isset(self::$versions[$tool])) {
            $output = '';
            if (self::available($tool)) {
                $process = new Process([$tool, '--version']);
                $process->run();
                $output = $process->getOutput() . $process->getErrorOutput();
            }
            self::$versions[$tool] = self::parseVersions($output);
        }
        return self::$versions[$tool];
    }
}
