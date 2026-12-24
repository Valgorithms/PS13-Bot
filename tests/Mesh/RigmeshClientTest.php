<?php

declare(strict_types=1);

namespace PS13Bot\Tests\Mesh;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PS13Bot\Mesh\RigmeshClient;
use RuntimeException;

if (!class_exists(RigmeshClient::class)) {
    require_once dirname(__DIR__, 2) . '/src/Mesh/RigmeshClient.php';
}

final class RigmeshClientTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ps13_rm01_' . bin2hex(random_bytes(6));
        if (!mkdir($base, 0700, true) && !is_dir($base)) {
            self::fail('Failed to create temp directory for test.');
        }
        $this->tempDir = $base;
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '') {
            $this->removeTree($this->tempDir);
        }
    }

    public function testRm01EncodeDecodeAndStreamingDrain(): void
    {
        $f1 = RigmeshClient::encodeFrame(['op' => 'ping', 'seq' => 1], 'hello');
        $f2 = RigmeshClient::encodeFrame(['op' => 'pong', 'seq' => 2], '');

        $decoded = RigmeshClient::decodeFrame($f1);
        self::assertSame(['op' => 'ping', 'seq' => 1], $decoded['header']);
        self::assertSame('hello', $decoded['payload']);

        $stream = $f1 . $f2;
        $buf = substr($stream, 0, 5);
        self::assertSame([], RigmeshClient::drainFrames($buf));

        $buf .= substr($stream, 5, strlen($f1));
        $first = RigmeshClient::drainFrames($buf);
        self::assertCount(1, $first);
        self::assertSame('ping', $first[0]['header']['op']);
        self::assertSame('hello', $first[0]['payload']);
        self::assertNotSame('', $buf);

        $buf .= substr($stream, 5 + strlen($f1));
        $second = RigmeshClient::drainFrames($buf);
        self::assertCount(1, $second);
        self::assertSame('pong', $second[0]['header']['op']);
        self::assertSame('', $second[0]['payload']);
        self::assertSame('', $buf);
    }

    public function testRm01RejectsBadMagicMalformedHeaderAndOversizedBounds(): void
    {
        $badMagic = 'NOPE' . pack('NN', 2, 0) . '{}';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('magic');
        RigmeshClient::decodeFrame($badMagic);
    }

    public function testRm01RejectsOversizedHeader(): void
    {
        $frame = RigmeshClient::encodeFrame(['op' => 'test', 'pad' => str_repeat('x', 100)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('header length');
        RigmeshClient::decodeFrame($frame, maxHeaderBytes: 32);
    }

    public function testRm01RejectsOversizedPayload(): void
    {
        $frame = RigmeshClient::encodeFrame(['op' => 'test'], str_repeat('z', 64));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payload length');
        RigmeshClient::decodeFrame($frame, maxPayloadBytes: 16);
    }

    public function testRm01RejectsMalformedJsonHeader(): void
    {
        $bytes = 'RM01' . pack('NN', 3, 0) . '{x}';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Malformed JSON');
        RigmeshClient::decodeFrame($bytes);
    }

    public function testRm01RejectsNonObjectHeader(): void
    {
        $json = '"str"';
        $bytes = 'RM01' . pack('NN', strlen($json), 0) . $json;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('object/array');
        RigmeshClient::decodeFrame($bytes);
    }

    public function testDiscoverValidStateDirWithTrailingNewline(): void
    {
        $token = str_repeat('ab', 32);
        $this->writeState($this->tempDir, ['port' => 45123], $token . "\n");

        $info = RigmeshClient::discover($this->tempDir);
        self::assertSame('rigmesh.ipc.v1', $info['schema']);
        self::assertSame('127.0.0.1', $info['host']);
        self::assertSame(45123, $info['port']);
        self::assertSame($token, $info['token']);
    }

    #[DataProvider('invalidIpcOverrides')]
    public function testDiscoverRejectsInvalidIpcJson(array $override, string $expectedMessage): void
    {
        $token = str_repeat('cd', 32);
        $this->writeState($this->tempDir, $override, $token);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);
        RigmeshClient::discover($this->tempDir);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidIpcOverrides(): iterable
    {
        yield 'wrong schema' => [['schema' => 'rigmesh.ipc.v9'], 'schema'];
        yield 'wildcard host' => [['host' => '0.0.0.0'], '127.0.0.1'];
        yield 'localhost name' => [['host' => 'localhost'], '127.0.0.1'];
        yield 'ipv6 loopback' => [['host' => '::1'], '127.0.0.1'];
        yield 'rfc5737 host' => [['host' => '192.0.2.1'], '127.0.0.1'];
        yield 'hostname' => [['host' => 'example.invalid'], '127.0.0.1'];
        yield 'port zero' => [['port' => 0], 'port'];
        yield 'port too high' => [['port' => 70000], 'port'];
        yield 'port string' => [['port' => '45123'], 'port'];
        yield 'pid zero' => [['pid' => 0], 'pid'];
        yield 'traversal token file' => [['token_file' => '../ipc-token'], 'token_file'];
        yield 'nested token file' => [['token_file' => 'sub/ipc-token'], 'token_file'];
        yield 'dotdot token file' => [['token_file' => '..'], 'token_file'];
        yield 'empty token file' => [['token_file' => ''], 'token_file'];
    }

    #[DataProvider('invalidTokens')]
    public function testDiscoverRejectsInvalidTokenWithoutLeakingIt(string $badToken): void
    {
        $this->writeState($this->tempDir, [], $badToken);

        try {
            RigmeshClient::discover($this->tempDir);
            self::fail('Expected InvalidArgumentException for invalid token.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('64 hexadecimal', $e->getMessage());
            if ($badToken !== '' && strlen($badToken) >= 8) {
                self::assertStringNotContainsString(trim($badToken), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'too short' => ['deadbeef'];
        yield '63 hex chars' => [str_repeat('a', 63)];
        yield '65 hex chars' => [str_repeat('a', 65)];
        yield 'non-hex 64 chars' => [str_repeat('g', 64)];
        yield 'leading whitespace' => [' ' . str_repeat('a', 63)];
        yield 'trailing space' => [str_repeat('a', 64) . ' '];
    }

    public function testDiscoverRefusesSymlinkedIpcJson(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('symlink() not available on this platform.');
        }
        $otherDir = $this->tempDir . DIRECTORY_SEPARATOR . 'real';
        $linkDir = $this->tempDir . DIRECTORY_SEPARATOR . 'state';
        mkdir($otherDir, 0700, true);
        mkdir($linkDir, 0700, true);

        $token = str_repeat('ef', 32);
        $this->writeState($otherDir, [], $token);
        file_put_contents($linkDir . DIRECTORY_SEPARATOR . 'ipc-token', $token);
        if (!@symlink($otherDir . DIRECTORY_SEPARATOR . 'ipc.json', $linkDir . DIRECTORY_SEPARATOR . 'ipc.json')) {
            self::markTestSkipped('Cannot create symlinks in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symlinked ipc.json');
        RigmeshClient::discover($linkDir);
    }

    public function testDiscoverRefusesSymlinkedTokenFile(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('symlink() not available on this platform.');
        }
        $otherToken = $this->tempDir . DIRECTORY_SEPARATOR . 'outside-token';
        $stateDir = $this->tempDir . DIRECTORY_SEPARATOR . 'state';
        mkdir($stateDir, 0700, true);

        $token = str_repeat('12', 32);
        file_put_contents($otherToken, $token);
        file_put_contents($stateDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => getmypid(),
            'php_version' => PHP_VERSION,
            'started_unix' => time(),
            'token_file' => 'ipc-token',
        ], JSON_THROW_ON_ERROR));
        if (!@symlink($otherToken, $stateDir . DIRECTORY_SEPARATOR . 'ipc-token')) {
            self::markTestSkipped('Cannot create symlinks in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symlinked IPC token');
        RigmeshClient::discover($stateDir);
    }

    public function testDiscoverRefusesSymlinkedStateDir(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('symlink() not available on this platform.');
        }
        $realDir = $this->tempDir . DIRECTORY_SEPARATOR . 'real';
        $linkDir = $this->tempDir . DIRECTORY_SEPARATOR . 'link';
        mkdir($realDir, 0700, true);
        $this->writeState($realDir, [], str_repeat('34', 32));
        if (!@symlink($realDir, $linkDir)) {
            self::markTestSkipped('Cannot create symlinks in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symlinked IPC state directory');
        RigmeshClient::discover($linkDir);
    }

    public function testConstructorValidation(): void
    {
        $token = str_repeat('56', 32);

        $this->expectException(InvalidArgumentException::class);
        new RigmeshClient('198.51.100.1', 45123, $token);
    }

    public function testTypedHelpersWithInjectedSyncTransport(): void
    {
        $token = str_repeat('78', 32);
        $seen = [];
        $client = new RigmeshClient('127.0.0.1', 45123, $token, static function (array $header, string $payload, string $host, int $port, float $timeout) use (&$seen): array {
            $seen[] = ['header' => $header, 'payload' => $payload, 'host' => $host, 'port' => $port, 'timeout' => $timeout];

            return [
                'header' => ['ok' => true, 'echo_op' => $header['op'], 'token' => 'must-be-stripped'],
                'payload' => 'ok-bytes',
            ];
        });

        $snap = $client->panelSnapshot('peer_alpha-01');
        self::assertSame(['ok' => true, 'echo_op' => 'bsm.panel.snapshot'], $snap['header']);
        self::assertSame('ok-bytes', $snap['payload']);
        self::assertSame('bsm.panel.snapshot', $seen[0]['header']['op']);
        self::assertSame('peer_alpha-01', $seen[0]['header']['peer_id']);
        self::assertSame($token, $seen[0]['header']['token']);

        foreach (RigmeshClient::ALLOWED_PANEL_ACTIONS as $action) {
            $res = $client->panelAction('ps13-main', strtoupper($action));
            self::assertSame('bsm.panel.action', $res['header']['echo_op']);
        }
        self::assertSame('start', $seen[1]['header']['action']);
        self::assertSame('ps13-main', $seen[1]['header']['region_id']);
        self::assertArrayNotHasKey('peer_id', $seen[1]['header']);

        foreach (RigmeshClient::ALLOWED_OBSERVE_VERBS as $verb) {
            $res = $client->invokeObserve('control.php', ' ' . $verb . ' ', 'peer:01');
            self::assertSame('bsm.invoke', $res['header']['echo_op']);
        }
        self::assertSame('status', $seen[5]['header']['verb']);
        self::assertSame('control.php', $seen[5]['header']['script']);
        self::assertSame('peer:01', $seen[5]['header']['peer_id']);

        // Caller extraHeader cannot override op or token.
        $client->request('bsm.panel.snapshot', ['op' => 'evil.op', 'token' => 'evil-token']);
        self::assertSame('bsm.panel.snapshot', $seen[8]['header']['op']);
        self::assertSame($token, $seen[8]['header']['token']);
    }

    public function testTypedHelpersWithInjectedAsyncThenableTransport(): void
    {
        $token = str_repeat('9a', 32);
        $client = new RigmeshClient('127.0.0.1', 45123, $token, static function (array $header): object {
            return new class($header) {
                /** @param array<string, mixed> $header */
                public function __construct(private readonly array $header) {}

                public function then(callable $onFulfilled): object
                {
                    $mapped = $onFulfilled([
                        'header' => ['ok' => true, 'op' => $this->header['op'], 'token' => 'leaked'],
                        'payload' => 'async-ok',
                    ]);

                    return new class($mapped) {
                        public function __construct(public readonly mixed $value) {}
                    };
                }
            };
        });

        $promise = $client->panelSnapshot();
        self::assertIsObject($promise);
        self::assertSame(['header' => ['ok' => true, 'op' => 'bsm.panel.snapshot'], 'payload' => 'async-ok'], $promise->value);
    }

    #[DataProvider('disallowedPanelActions')]
    public function testPanelActionRejectsDisallowedActions(string $action): void
    {
        $client = new RigmeshClient('127.0.0.1', 45123, str_repeat('bc', 32), static fn (): array => ['header' => ['ok' => true]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Disallowed panel action');
        $client->panelAction('ps13-main', $action);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function disallowedPanelActions(): iterable
    {
        yield 'empty' => [''];
        yield 'delete' => ['delete'];
        yield 'kill' => ['kill'];
        yield 'exec' => ['exec'];
        yield 'injection' => ['start; rm -rf /'];
    }

    #[DataProvider('disallowedObserveVerbs')]
    public function testInvokeObserveRejectsMutatingVerbs(string $verb): void
    {
        $client = new RigmeshClient('127.0.0.1', 45123, str_repeat('de', 32), static fn (): array => ['header' => ['ok' => true]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Disallowed observe verb');
        $client->invokeObserve('control.php', $verb);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function disallowedObserveVerbs(): iterable
    {
        yield 'empty' => [''];
        yield 'start' => ['start'];
        yield 'stop' => ['stop'];
        yield 'restart' => ['restart'];
        yield 'update' => ['update'];
        yield 'pull' => ['pull'];
        yield 'exec' => ['exec'];
    }

    #[DataProvider('invalidScriptNames')]
    public function testInvokeObserveRejectsUnsafeScriptNames(string $script): void
    {
        $client = new RigmeshClient('127.0.0.1', 45123, str_repeat('f0', 32), static fn (): array => ['header' => ['ok' => true]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('script name');
        $client->invokeObserve($script, 'status');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidScriptNames(): iterable
    {
        yield 'empty' => [''];
        yield 'dot' => ['.'];
        yield 'dotdot' => ['..'];
        yield 'traversal' => ['../control.php'];
        yield 'slash' => ['scripts/control.php'];
        yield 'backslash' => ['scripts\\control.php'];
        yield 'space' => ['my script.php'];
    }

    public function testPanelSnapshotRejectsInvalidPeerId(): void
    {
        $client = new RigmeshClient('127.0.0.1', 45123, str_repeat('01', 32), static fn (): array => ['header' => ['ok' => true]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('peer_id');
        $client->panelSnapshot('bad peer!');
    }

    public function testSyncLoopbackRoundTripAgainstMockRm01Server(): void
    {
        $token = bin2hex(random_bytes(32));
        $serverCode = <<<'PHP'
$token = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) { fwrite(STDERR, "bind failed: $errstr\n"); exit(1); }
$name = stream_socket_get_name($server, false);
echo $name . "\n";
fflush(STDOUT);
for ($i = 0; $i < 4; $i++) {
    $conn = @stream_socket_accept($server, 5.0);
    if ($conn === false) { break; }
    stream_set_timeout($conn, 3);
    $buf = '';
    while (true) {
        $chunk = fread($conn, 4096);
        if ($chunk === false || $chunk === '') { break; }
        $buf .= $chunk;
        if (strlen($buf) >= 12) {
            $len = unpack('N2', substr($buf, 4, 8));
            $need = 12 + $len[1] + $len[2];
            if (strlen($buf) >= $need) {
                $header = json_decode(substr($buf, 12, $len[1]), true);
                if (!is_array($header) || !hash_equals($token, (string) ($header['token'] ?? ''))) {
                    $reply = ['error' => 'unauthorized'];
                    $payload = '';
                } else {
                    $reply = ['ok' => true, 'op' => $header['op'], 'provenance' => 'simulated'];
                    if (isset($header['region_id'])) { $reply['region_id'] = $header['region_id']; }
                    if (isset($header['action'])) { $reply['action'] = $header['action']; }
                    if (isset($header['script'])) { $reply['script'] = $header['script']; }
                    if (isset($header['verb'])) { $reply['verb'] = $header['verb']; }
                    $payload = 'mock-body';
                }
                $rj = json_encode($reply, JSON_UNESCAPED_SLASHES);
                fwrite($conn, 'RM01' . pack('NN', strlen($rj), strlen($payload)) . $rj . $payload);
                fflush($conn);
                break;
            }
        }
    }
    fclose($conn);
}
fclose($server);
PHP;

        $proc = proc_open([PHP_BINARY, '-r', $serverCode, $token], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($proc);

        try {
            $addr = trim((string) fgets($pipes[1]));
            if ($addr === '') {
                self::fail('Mock server stderr: ' . stream_get_contents($pipes[2]));
            }
            $port = (int) substr($addr, strrpos($addr, ':') + 1);
            self::assertGreaterThan(0, $port);

            $this->writeState($this->tempDir, ['port' => $port], $token);
            $client = RigmeshClient::fromStateDir($this->tempDir, timeoutSeconds: 2.0);

            $snap = $client->panelSnapshot();
            self::assertSame(['ok' => true, 'op' => 'bsm.panel.snapshot', 'provenance' => 'simulated'], $snap['header']);
            self::assertSame('mock-body', $snap['payload']);

            $act = $client->panelAction('ps13-main', 'restart');
            self::assertSame('restart', $act['header']['action']);
            self::assertSame('ps13-main', $act['header']['region_id']);

            $inv = $client->invokeObserve('control.php', 'check-update');
            self::assertSame('control.php', $inv['header']['script']);
            self::assertSame('check-update', $inv['header']['verb']);

            $badClient = new RigmeshClient('127.0.0.1', $port, str_repeat('0', 64), timeoutSeconds: 2.0);
            $denied = $badClient->panelSnapshot();
            self::assertSame(['error' => 'unauthorized'], $denied['header']);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }
    }

    public function testSyncOfflineConnectionThrowsSanitizedRuntimeException(): void
    {
        // Bind and immediately close an ephemeral loopback port to get a guaranteed refused port.
        $tmp = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($tmp);
        $addr = stream_socket_get_name($tmp, false);
        fclose($tmp);
        $port = (int) substr($addr, strrpos($addr, ':') + 1);

        $token = str_repeat('aa', 32);
        $client = new RigmeshClient('127.0.0.1', $port, $token, timeoutSeconds: 1.0);

        try {
            $client->panelSnapshot();
            self::fail('Expected RuntimeException when local IPC port is offline.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Unable to connect', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
        }
    }

    public function testReactSocketAsyncRoundTripWhenInstalled(): void
    {
        if (!class_exists(\React\Socket\Connector::class) || !class_exists(\React\Socket\SocketServer::class) || !class_exists(\React\EventLoop\Loop::class)) {
            self::markTestSkipped('react/socket is not installed in this autoload environment.');
        }

        $token = bin2hex(random_bytes(32));
        $loop = \React\EventLoop\Loop::get();
        $server = new \React\Socket\SocketServer('127.0.0.1:0', [], $loop);
        $port = (int) parse_url((string) $server->getAddress(), PHP_URL_PORT);

        $server->on('connection', static function (object $conn) use ($token): void {
            $buf = '';
            $conn->on('data', static function (string $chunk) use ($conn, &$buf, $token): void {
                $buf .= $chunk;
                $frames = RigmeshClient::drainFrames($buf);
                if ($frames === []) {
                    return;
                }
                $hdr = $frames[0]['header'];
                $ok = hash_equals($token, (string) ($hdr['token'] ?? ''));
                $reply = $ok
                    ? ['ok' => true, 'op' => $hdr['op'], 'via' => 'react']
                    : ['error' => 'unauthorized'];
                $conn->end(RigmeshClient::encodeFrame($reply, 'react-ok'));
            });
        });

        $this->writeState($this->tempDir, ['port' => $port], $token);
        $connector = RigmeshClient::createReactConnector(2.0, $loop);
        self::assertInstanceOf(\React\Socket\Connector::class, $connector);

        $client = RigmeshClient::fromReactSocket($this->tempDir, $loop, $connector, 2.0);
        $result = null;
        $error = null;
        $promise = $client->panelSnapshot('peer_react');
        $promise->then(
            static function (array $res) use (&$result, $server): void {
                $result = $res;
                $server->close();
            },
            static function (\Throwable $e) use (&$error, $server): void {
                $error = $e;
                $server->close();
            },
        );
        $loop->run();

        self::assertNull($error, $error?->getMessage() ?? '');
        self::assertSame(['ok' => true, 'op' => 'bsm.panel.snapshot', 'via' => 'react'], $result['header']);
        self::assertSame('react-ok', $result['payload']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function writeState(string $dir, array $overrides, string $token): void
    {
        $info = array_merge([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => (int) getmypid(),
            'php_version' => PHP_VERSION,
            'started_unix' => time(),
            'token_file' => 'ipc-token',
        ], $overrides);

        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode($info, JSON_THROW_ON_ERROR));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc-token', $token);
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->removeTree($path . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($path);
    }
}
