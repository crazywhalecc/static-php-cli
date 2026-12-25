<?php

declare(strict_types=1);

namespace StaticPHP\Util\Pgo;

use StaticPHP\Exception\EnvironmentException;
use StaticPHP\Exception\ValidationException;
use StaticPHP\Util\FileSystem;

final class HttpTraining
{
    public static function hello(string $binary, string $dir, array $env, callable $check): void
    {
        $jit = ($env['SPC_PGO_JIT'] ?? '') === '1';
        foreach (['regular', 'worker'] as $mode) {
            logger()->info("Training FrankenPHP with Hello World in {$mode} mode");
            $app = "{$dir}/hello-{$mode}";
            $script = $mode === 'regular' ? '<?php echo "Hello World!";' : <<<'PHP'
                <?php
                $handler = static function (): void { echo 'Hello World!'; };
                while (frankenphp_handle_request($handler)) {}
                PHP;
            FileSystem::writeFile("{$app}/public/index.php", $script);
            if ($jit) {
                FileSystem::writeFile("{$app}/public/jit.php", <<<'PHP'
                    <?php
                    $jit = opcache_get_status(false)['jit'] ?? [];
                    if (!empty($jit['enabled']) && !empty($jit['on']) && $jit['kind'] === 5) {
                        echo 'tracing';
                    }
                    PHP);
            }
            self::frankenphp($binary, $app, $env, $mode, static function (string $address) use ($jit): void {
                if ($jit) {
                    self::pages($address, ['/jit.php' => 'tracing'], 1);
                }
                // Reuse a single connection for the fixed-length response to avoid exhausting local ports.
                $client = @stream_socket_client("tcp://{$address}", timeout: 5);
                if (!$client) {
                    throw new EnvironmentException('Cannot connect to FrankenPHP for Hello World training');
                }
                $request = "GET / HTTP/1.1\r\nHost: {$address}\r\n\r\n";
                for ($i = 1; $i <= 30_000; ++$i) {
                    fwrite($client, $request);
                    $headers = stream_get_line($client, 8192, "\r\n\r\n");
                    if (!$headers || !str_starts_with($headers, 'HTTP/1.1 200 ') || !preg_match('/^Content-Length: 12\r?$/im', $headers)
                        || stream_get_contents($client, 12) !== 'Hello World!') {
                        throw new ValidationException("Unexpected Hello World training response on request {$i}");
                    }
                }
            });
            $check($mode);
        }
    }

    public static function symfony(string $binary, string $app, array $env, callable $check): void
    {
        $pages = [
            '/en' => 'id="homepage"',
            '/en/blog/' => 'id="blog_index"',
            '/en/blog/posts/pellentesque-vitae-velit-ex' => 'id="blog_post_show"',
            '/en/blog/page/2' => '<span class="page-link">2 ',
            '/en/blog/?tag=lorem' => 'class="badge badge-success"',
            '/en/blog/rss.xml' => '<rss version="2.0">',
            '/en/blog/search?q=ipsum' => 'Lorem ipsum dolor sit amet consectetur adipiscing elit',
            '/en/login' => 'id="login"',
            '/en/blog/posts/morbi-tempus-commodo-mattis' => '<h1>Morbi tempus commodo mattis</h1>',
            '/fr/blog/' => 'lang="fr"',
        ];
        foreach (['regular', 'worker'] as $mode) {
            logger()->info("Training FrankenPHP with Symfony Demo in {$mode} mode");
            self::frankenphp($binary, $app, $env, $mode, static fn ($address) => self::pages($address, $pages, 30));
            $check($mode);
        }
    }

    public static function windows(string $php, string $app, array $env, string $dir, callable $check): void
    {
        // Use the SDK's prepared pgo01org case. Its init.php drops the configured database.
        FileSystem::createDir("{$dir}/opcache");
        // The suite still prints a total if it skips a module due to a missing extension.
        $pages = ['/' => ['run_hash', 'run_mysql_queries', 'run_time', 'run_string', 'run_standard', 'run_class', 'Total']];
        foreach ([0, 1] as $cache) {
            $command = [$php, '-d', "opcache.enable={$cache}", '-d', "opcache.enable_cli={$cache}", '-d', "opcache.file_cache={$dir}/opcache", '-S'];
            self::serve($command, $app, $env, static fn ($address) => self::pages($address, $pages, 12), 2);
            $check("pgo01org (opcache={$cache})");
        }
    }

    private static function frankenphp(string $binary, string $app, array $env, string $mode, callable $train): void
    {
        $env += ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'GOMAXPROCS' => '1', 'XDG_DATA_HOME' => "{$app}/var"];
        $command = [$binary, 'php-server', '--root', 'public'];
        if ($mode === 'worker') {
            $command[] = '--worker=./public/index.php,1';
        }
        $command[] = '--listen';
        self::serve($command, $app, $env, $train, 15);
    }

    private static function pages(string $address, array $pages, int $rounds): void
    {
        $context = stream_context_create(['http' => ['timeout' => 60, 'follow_location' => 0]]);
        for ($i = 0; $i < $rounds; ++$i) {
            foreach ($pages as $path => $markers) {
                $body = @file_get_contents("http://{$address}{$path}", false, $context);
                $status = http_get_last_response_headers()[0] ?? 'no response';
                foreach ((array) $markers as $marker) {
                    if (!str_contains($status, ' 200 ') || !$body || !str_contains($body, $marker)) {
                        throw new ValidationException("Unexpected PGO training response for {$path} ({$status}), expected {$marker}");
                    }
                }
            }
        }
    }

    private static function serve(array $command, string $app, array $env, callable $train, int $signal): void
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if (!$socket) {
            throw new EnvironmentException('Cannot allocate a loopback port for PGO training');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $command[] = $address;
        $log = filter_var(getenv('SPC_ENABLE_LOG_FILE'), FILTER_VALIDATE_BOOLEAN) ? fopen(SPC_SHELL_LOG, 'a') : null;
        $process = proc_open($command, $log ? [1 => $log, 2 => $log] : [], $pipes, $app, $env + getenv());
        if (!$process) {
            throw new EnvironmentException("Cannot start {$command[0]} for PGO training");
        }
        try {
            $deadline = microtime(true) + 30;
            while (!($ready = @stream_socket_client("tcp://{$address}", timeout: 0.1))) {
                if (!proc_get_status($process)['running'] || microtime(true) > $deadline) {
                    throw new ValidationException("PGO server failed to start: {$command[0]}");
                }
                usleep(50000);
            }
            fclose($ready);
            $train($address);
        } finally {
            // PHP's built-in server handles SIGINT, Caddy handles SIGTERM. Both must flush counters.
            proc_terminate($process, $signal);
            $deadline = microtime(true) + 30;
            while (proc_get_status($process)['running']) {
                if (microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    break;
                }
                usleep(50000);
            }
            $exit = proc_close($process);
        }
        if ($exit !== 0) {
            throw new ValidationException("PGO server failed to shut down cleanly (exit {$exit})");
        }
    }
}
