<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlBenchmarkCommandTest extends TestCase
{
    /** @param list<string> $arguments */
    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsFailBeforeRunningTheBenchmark(array $arguments, string $message): void
    {
        [$code, $stdout, $stderr] = $this->runBenchmark(['--help', ...$arguments]);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString($message, $stderr);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidOptions(): iterable
    {
        yield 'misspelled checkout' => [['--checkuot=/tmp/another-checkout'], 'Unknown option: --checkuot'];
        yield 'missing scenario' => [['--scenario', '--user=benchmark'], 'Expected a value for --scenario'];
        yield 'duplicate scenario' => [['--scenario=reference', '--scenario', 'all'], 'Option given twice: --scenario'];
    }

    public function testHelpAcceptsTheDocumentedOptions(): void
    {
        [$code, $stdout, $stderr] = $this->runBenchmark(['--checkout', '/tmp/another-checkout', '--scenario=reference', '--help']);

        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Usage:', $stdout);
        self::assertSame('', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runBenchmark(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../../app/tools/benchmark_sql.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }
}
