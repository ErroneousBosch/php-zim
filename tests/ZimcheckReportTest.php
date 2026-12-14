<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimcheckReport;
use PHPUnit\Framework\TestCase;

/**
 * zimcheck's JSON across zim-tools versions. The 3.2.0 fixtures are real
 * captures (sample archive); the 3.5.0/3.8.0 shapes are built from those
 * versions' src/zimcheck sources (same schema, different emission rules).
 */
final class ZimcheckReportTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/zimcheck/';

    public function testIntegrityFailureWithoutLogsKeepsLibzimReason(): void
    {
        $report = ZimcheckReport::fromOutput(
            (string) file_get_contents(self::FIXTURES . '3.2.0-integrity.json'),
            (string) file_get_contents(self::FIXTURES . '3.2.0-integrity.stderr'),
        );
        self::assertSame('3.2.0', $report->version);
        self::assertSame(['integrity'], $report->checks);
        self::assertFalse($report->passed);
        self::assertSame([], $report->findings);
        self::assertSame(['Full Title index table outside (or not fully inside) ZIM file.'], $report->reasons());
    }

    public function testFindingsCarryLevelMessageAndDetails(): void
    {
        $report = ZimcheckReport::fromOutput((string) file_get_contents(self::FIXTURES . '3.2.0-content.json'));
        self::assertFalse($report->passed);
        self::assertCount(1, $report->findings);
        $finding = $report->findings[0];
        self::assertSame('url_internal', $finding['check']);
        self::assertSame('error', $finding['level']);
        self::assertStringContainsString('Template:Clade/styles.css', $finding['message']);
        self::assertSame(['Template:Clade/styles.css'], $finding['details']['links']);
        self::assertSame('Module:Clade', $finding['details']['path']);
    }

    public function testAllInOneRunOf342AndLaterSkipsContent(): void
    {
        // >= 3.4.2: a failing integrity test skips content checks, so an
        // all-in-one run reports status=false with nothing in logs and no
        // file_uuid (what CI saw with 3.5.0)
        $report = ZimcheckReport::fromOutput(<<<'JSON'
            {"zimcheck_version":"3.5.0","checks":["checksum","integrity","empty","metadata","favicon","main_page","redundant","url_internal","url_external","redirect"],"file_name":"x.zim","status":false,"logs":[]}
            JSON, "Full Title index table outside (or not fully inside) ZIM file.\n");
        self::assertSame('3.5.0', $report->version);
        self::assertFalse($report->passed);
        self::assertSame([], $report->findings);
        self::assertContains('integrity', $report->checks);
    }

    public function testStreamedLogsAndExtraKeysOf38(): void
    {
        // 3.8.0 streams logs before "status" and may add "quick"
        $report = ZimcheckReport::fromOutput(<<<'JSON'
            {"zimcheck_version":"3.8.0","checks":["metadata"],"quick":true,"file_name":"x.zim","file_uuid":"u","logs":[{"check":"metadata","level":"WARNING","message":"Missing mandatory metadata: Illustration_48x48@1","error":"x"}],"status":false}
            JSON);
        self::assertSame('warning', $report->findings[0]['level']);
        self::assertSame(['error' => 'x'], $report->findings[0]['details']);
    }

    public function testToleratesMissingAndMalformedFields(): void
    {
        $report = ZimcheckReport::fromOutput('{"status":true,"logs":[42,{"message":"m"}]}');
        self::assertNull($report->version);
        self::assertTrue($report->passed);
        self::assertSame([['check' => 'unknown', 'level' => 'error', 'message' => 'm', 'details' => []]], $report->findings);
    }

    public function testRejectsNonJsonWithStderr(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('zimcheck produced no parsable JSON: boom');
        ZimcheckReport::fromOutput('not json', "boom\n");
    }

    public function testReasonsSkipZimcheckOwnLines(): void
    {
        $report = ZimcheckReport::fromOutput('{"status":false}', "[INFO] Checking zim file x\n  [ERROR] ZIM file's low level structure is invalid\nDirent pointer out of range.\n\n");
        self::assertSame(['Dirent pointer out of range.'], $report->reasons());
    }
}
