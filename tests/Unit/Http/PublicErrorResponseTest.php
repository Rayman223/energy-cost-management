<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class PublicErrorResponseTest extends TestCase
{
    private const CONFIG_ERROR = 'Private synthetic configuration diagnostic';

    public function testApiReturnsGeneric503WithCorrelatedLogWhenConfigFails(): void
    {
        [$status, $body, $log] = $this->request('/api', 'en');

        self::assertSame(503, $status);
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $reference = $payload['request_id'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $reference);
        self::assertSame([
            'ok' => false,
            'error' => 'Service unavailable',
            'request_id' => $reference,
        ], $payload);
        self::assertStringContainsString(
            "[api/bootstrap] request_id=$reference RuntimeException: " . self::CONFIG_ERROR,
            $log,
        );
    }

    #[DataProvider('publicPages')]
    public function testPublicPagesShowGenericError(string $path, string $locale, int $status, string $message): void
    {
        [$actualStatus, $body, $log] = $this->request($path, $locale);

        self::assertSame($status, $actualStatus);
        self::assertStringContainsString($message, $body);
        self::assertStringNotContainsString(self::CONFIG_ERROR, $body);
        self::assertSame(1, substr_count($log, self::CONFIG_ERROR));
        if ($path === '/stats') {
            self::assertStringContainsString('class="error-banner"', $body);
            self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $body);
        }
    }

    public static function publicPages(): iterable
    {
        yield 'stats French' => ['/stats', 'fr', 200, 'Le service est temporairement indisponible.'];
        yield 'stats English' => ['/stats', 'en', 200, 'The service is temporarily unavailable.'];
        yield 'stats Dutch' => ['/stats', 'nl', 200, 'De dienst is tijdelijk niet beschikbaar.'];
        yield 'stats German' => ['/stats', 'de', 200, 'Der Dienst ist vorübergehend nicht verfügbar.'];
        yield 'home' => ['/', 'fr', 503, 'Service temporairement indisponible.'];
        yield 'legal page' => ['/privacy', 'fr', 503, 'Service temporairement indisponible.'];
        yield 'login fallback' => ['/login', 'fr', 500, 'Une erreur est survenue.'];
    }

    #[DataProvider('interruptedDownloads')]
    public function testAnInterruptedResponseDoesNotReceiveErrorText(string $path): void
    {
        $route = <<<'PHP'
            <?php
            declare(strict_types=1);
            if (isset($_GET['export'])) {
                ob_start();
            }
            echo '{"exported_at":"fixture"';
            throw new RuntimeException('Private export diagnostic');
            PHP;
        [, $body, $log] = $this->request($path, 'fr', $route, 255);

        self::assertSame('{"exported_at":"fixture"', $body);
        self::assertStringContainsString('Private export diagnostic', $log);
    }

    public static function interruptedDownloads(): iterable
    {
        yield 'response already sent' => ['/account'];
        yield 'export with output still buffered' => ['/account?export=1'];
    }

    /** @return array{int, string, string} */
    private function request(string $path, string $locale, ?string $accountRoute = null, int $exitCode = 0): array
    {
        $project = dirname(__DIR__, 3);
        $fixture = sys_get_temp_dir() . '/ec-route-error-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($fixture, 0700));

        try {
            foreach (['app/config', 'app/public', 'app/routes'] as $directory) {
                self::assertTrue(mkdir("$fixture/$directory", 0700, true));
            }
            foreach (['vendor', 'app/src', 'app/templates', 'app/translations'] as $directory) {
                self::assertTrue(symlink("$project/$directory", "$fixture/$directory"));
            }
            foreach (['bootstrap.php', 'public/index.php', 'routes/api.php', 'routes/dashboard.php',
                'routes/login.php', 'routes/privacy.php', 'routes/stats.php'] as $file) {
                self::assertTrue(copy("$project/app/$file", "$fixture/app/$file"));
            }
            self::assertNotFalse(file_put_contents(
                "$fixture/app/config/config.php",
                '<?php declare(strict_types=1); throw new RuntimeException(' . var_export(self::CONFIG_ERROR, true) . ');',
            ));
            if ($accountRoute !== null) {
                self::assertNotFalse(file_put_contents("$fixture/app/routes/account.php", $accountRoute));
            }

            $run = <<<'PHP'
                $_SERVER['REQUEST_METHOD'] = 'GET';
                $_SERVER['SCRIPT_NAME'] = '/index.php';
                $_SERVER['REQUEST_URI'] = $argv[2];
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $argv[3];
                parse_str(parse_url($argv[2], PHP_URL_QUERY) ?? '', $_GET);
                register_shutdown_function(static function (): void {
                    fwrite(STDERR, 'status=' . (http_response_code() ?: 200) . PHP_EOL);
                });
                require $argv[1];
                PHP;
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-d', 'log_errors=1',
                    '-d', 'error_log=', '-r', $run, "$fixture/app/public/index.php", $path, $locale],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $body = (string) stream_get_contents($pipes[1]);
            $log = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame($exitCode, proc_close($process), $log);
            self::assertSame(1, preg_match('/^status=(\d{3})$/m', $log, $match), $log);

            return [(int) $match[1], $body, $log];
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if ($file->isLink() || !$file->isDir()) {
                    unlink($file->getPathname());
                } else {
                    rmdir($file->getPathname());
                }
            }
            rmdir($fixture);
        }
    }
}
