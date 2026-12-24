<?php

declare(strict_types=1);

namespace PS13Bot\Mesh;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Opt-in loopback (127.0.0.1) RM01 IPC client for talking to a local Rigmesh node.
 *
 * This client has zero runtime effect unless explicitly instantiated and invoked.
 * It never auto-connects during bot startup, never uses DNS, and enforces strict
 * allowlists for BSM panel actions and observe-only script invocations.
 */
final class RigmeshClient
{
    public const string RM01_MAGIC = 'RM01';
    public const int RM01_PREFIX_BYTES = 12;
    public const int DEFAULT_MAX_HEADER_BYTES = 262_144;
    public const int DEFAULT_MAX_PAYLOAD_BYTES = 16_777_216;

    public const string IPC_SCHEMA = 'rigmesh.ipc.v1';
    public const string IPC_INFO_FILE = 'ipc.json';
    public const string IPC_TOKEN_FILE = 'ipc-token';
    public const string LOOPBACK_HOST = '127.0.0.1';
    public const float DEFAULT_TIMEOUT_SECONDS = 5.0;

    public const string OP_PANEL_SNAPSHOT = 'bsm.panel.snapshot';
    public const string OP_PANEL_ACTION = 'bsm.panel.action';
    public const string OP_INVOKE = 'bsm.invoke';

    /** @var list<string> */
    public const array ALLOWED_PANEL_ACTIONS = ['start', 'stop', 'restart', 'wake'];

    /** @var list<string> */
    public const array ALLOWED_OBSERVE_VERBS = ['status', 'diagnose', 'check-update'];

    private const int MAX_INFO_FILE_BYTES = 16_384;
    private const int MAX_TOKEN_FILE_BYTES = 256;

    private const string TOKEN_REGEX = '/^[0-9a-fA-F]{64}$/D';
    private const string REGION_ID_REGEX = '/^[A-Za-z0-9._-]{1,64}$/D';
    private const string PEER_ID_REGEX = '/^[A-Za-z0-9._:-]{1,128}$/D';
    private const string SCRIPT_NAME_REGEX = '/^[A-Za-z0-9._-]{1,64}$/D';

    private readonly string $host;
    private readonly int $port;
    private readonly string $token;
    private readonly float $timeoutSeconds;
    private readonly int $maxHeaderBytes;
    private readonly int $maxPayloadBytes;

    /** @var (callable(array<string, mixed>, string, string, int, float): mixed)|null */
    private $transport;

    /**
     * @param (callable(array<string, mixed>, string, string, int, float): mixed)|null $transport
     *        Optional sync or async callable returning array{header: array<string, mixed>, payload?: string}
     *        or a thenable promise resolving to that shape.
     */
    public function __construct(
        string $host,
        int $port,
        string $token,
        ?callable $transport = null,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ) {
        self::assertLoopbackHost($host);
        self::assertPort($port);
        self::assertValidToken($token);
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Timeout must be a positive finite number of seconds.');
        }
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new InvalidArgumentException('Invalid RM01 frame size limits.');
        }

        $this->host = $host;
        $this->port = $port;
        $this->token = $token;
        $this->transport = $transport;
        $this->timeoutSeconds = $timeoutSeconds;
        $this->maxHeaderBytes = $maxHeaderBytes;
        $this->maxPayloadBytes = $maxPayloadBytes;
    }

    /**
     * Discover and validate `<stateDir>/ipc.json` and its 64-hex token file.
     *
     * Refuses symlinks for the state directory, `ipc.json`, and token file,
     * refuses non-loopback hosts, and refuses token files outside `$stateDir`.
     *
     * @return array{schema: string, host: string, port: int, pid: int, php_version: string, started_unix: int, token_file: string, token: string}
     */
    public static function discover(string $stateDir): array
    {
        if ($stateDir === '' || str_contains($stateDir, "\0")) {
            throw new InvalidArgumentException('IPC state directory must not be empty or contain null bytes.');
        }

        $trimmedDir = rtrim($stateDir, '/\\');
        if ($trimmedDir === '') {
            throw new InvalidArgumentException('IPC state directory must not be a filesystem root.');
        }
        if (is_link($trimmedDir)) {
            throw new RuntimeException('Refusing symlinked IPC state directory.');
        }
        if (!is_dir($trimmedDir)) {
            throw new RuntimeException('IPC state directory does not exist.');
        }

        $realDir = realpath($trimmedDir);
        if ($realDir === false) {
            throw new RuntimeException('Unable to resolve IPC state directory.');
        }

        $infoPath = $trimmedDir . DIRECTORY_SEPARATOR . self::IPC_INFO_FILE;
        if (is_link($infoPath)) {
            throw new RuntimeException('Refusing symlinked ipc.json file.');
        }
        if (!is_file($infoPath)) {
            throw new RuntimeException('ipc.json not found in IPC state directory.');
        }
        $realInfoPath = realpath($infoPath);
        if ($realInfoPath === false || dirname($realInfoPath) !== $realDir) {
            throw new RuntimeException('ipc.json resolved outside IPC state directory.');
        }

        $rawInfo = self::readBoundedFile($infoPath, self::MAX_INFO_FILE_BYTES, 'ipc.json');
        try {
            $data = json_decode($rawInfo, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Malformed ipc.json.', 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException('ipc.json must decode to a JSON object.');
        }
        if (($data['schema'] ?? null) !== self::IPC_SCHEMA) {
            throw new RuntimeException('Unsupported IPC schema.');
        }

        $host = $data['host'] ?? null;
        if (!is_string($host) || $host !== self::LOOPBACK_HOST) {
            throw new RuntimeException('IPC host must be exactly 127.0.0.1.');
        }

        $port = $data['port'] ?? null;
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('IPC port must be an integer between 1 and 65535.');
        }

        $pid = $data['pid'] ?? null;
        if (!is_int($pid) || $pid < 1) {
            throw new RuntimeException('IPC pid must be a positive integer.');
        }

        $tokenFile = $data['token_file'] ?? null;
        if (
            !is_string($tokenFile)
            || $tokenFile === ''
            || $tokenFile === '.'
            || $tokenFile === '..'
            || str_contains($tokenFile, '/')
            || str_contains($tokenFile, '\\')
            || str_contains($tokenFile, "\0")
            || $tokenFile !== basename($tokenFile)
        ) {
            throw new RuntimeException('Invalid IPC token_file name.');
        }

        $tokenPath = $trimmedDir . DIRECTORY_SEPARATOR . $tokenFile;
        if (is_link($tokenPath)) {
            throw new RuntimeException('Refusing symlinked IPC token file.');
        }
        if (!is_file($tokenPath)) {
            throw new RuntimeException('IPC token file not found.');
        }
        $realTokenPath = realpath($tokenPath);
        if ($realTokenPath === false || dirname($realTokenPath) !== $realDir) {
            throw new RuntimeException('IPC token file resolved outside IPC state directory.');
        }

        $rawToken = self::readBoundedFile($tokenPath, self::MAX_TOKEN_FILE_BYTES, 'IPC token file');
        $token = rtrim($rawToken, "\r\n");
        self::assertValidToken($token);

        return [
            'schema' => self::IPC_SCHEMA,
            'host' => $host,
            'port' => $port,
            'pid' => $pid,
            'php_version' => is_string($data['php_version'] ?? null) ? $data['php_version'] : '',
            'started_unix' => is_int($data['started_unix'] ?? null) ? $data['started_unix'] : 0,
            'token_file' => $tokenFile,
            'token' => $token,
        ];
    }

    /**
     * Construct a client from `<stateDir>/ipc.json` and its token file.
     *
     * @param (callable(array<string, mixed>, string, string, int, float): mixed)|null $transport
     */
    public static function fromStateDir(
        string $stateDir,
        ?callable $transport = null,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): self {
        $info = self::discover($stateDir);

        return new self(
            $info['host'],
            $info['port'],
            $info['token'],
            $transport,
            $timeoutSeconds,
            $maxHeaderBytes,
            $maxPayloadBytes,
        );
    }

    /**
     * Build a ReactPHP Connector configured strictly for loopback TCP without DNS.
     *
     * Requires `react/socket` to be installed and autoloadable.
     */
    public static function createReactConnector(
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?object $loop = null,
    ): object {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Timeout must be a positive finite number of seconds.');
        }
        $connectorClass = \React\Socket\Connector::class;
        if (!class_exists($connectorClass)) {
            throw new RuntimeException('react/socket is not installed.');
        }

        return new $connectorClass([
            'tcp' => true,
            'tls' => false,
            'unix' => false,
            'dns' => false,
            'happy_eyeballs' => false,
            'timeout' => $timeoutSeconds,
        ], $loop);
    }

    /**
     * Create an async ReactPHP callable transport for RM01 loopback requests.
     *
     * @return callable(array<string, mixed>, string, string, int, float): object
     */
    public static function createReactTransport(
        ?object $loop = null,
        ?object $connector = null,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): callable {
        $deferredClass = \React\Promise\Deferred::class;
        if (!class_exists($deferredClass)) {
            throw new RuntimeException('react/promise is not installed.');
        }
        $activeConnector = $connector ?? self::createReactConnector($timeoutSeconds, $loop);
        if (!method_exists($activeConnector, 'connect')) {
            throw new InvalidArgumentException('Connector must provide a connect() method.');
        }

        $activeLoop = $loop;
        if ($activeLoop === null && class_exists(\React\EventLoop\Loop::class)) {
            $activeLoop = \React\EventLoop\Loop::get();
        }

        return static function (
            array $header,
            string $payload,
            string $host,
            int $port,
            float $reqTimeout,
        ) use ($deferredClass, $activeConnector, $activeLoop, $maxHeaderBytes, $maxPayloadBytes): object {
            self::assertLoopbackHost($host);
            self::assertPort($port);

            $encoded = self::encodeFrame($header, $payload, $maxHeaderBytes, $maxPayloadBytes);
            $deferred = new $deferredClass();
            $settled = false;
            $timer = null;
            $conn = null;

            $cancelTimer = static function () use (&$timer, $activeLoop): void {
                if ($timer !== null && $activeLoop !== null && method_exists($activeLoop, 'cancelTimer')) {
                    $activeLoop->cancelTimer($timer);
                }
                $timer = null;
            };

            $fail = static function (Throwable $e) use (&$settled, &$conn, $cancelTimer, $deferred): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $cancelTimer();
                if ($conn !== null && method_exists($conn, 'close')) {
                    $conn->close();
                }
                $deferred->reject($e);
            };

            $succeed = static function (array $frame) use (&$settled, &$conn, $cancelTimer, $deferred): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $cancelTimer();
                if ($conn !== null && method_exists($conn, 'close')) {
                    $conn->close();
                }
                $deferred->resolve($frame);
            };

            if ($activeLoop !== null && method_exists($activeLoop, 'addTimer')) {
                $timer = $activeLoop->addTimer($reqTimeout, static function () use ($fail): void {
                    $fail(new RuntimeException('Timed out waiting for Rigmesh IPC response.'));
                });
            }

            $connectPromise = $activeConnector->connect('tcp://' . $host . ':' . $port);
            $connectPromise->then(
                static function (object $connection) use (&$conn, &$settled, $encoded, $maxHeaderBytes, $maxPayloadBytes, $succeed, $fail): void {
                    if ($settled) {
                        if (method_exists($connection, 'close')) {
                            $connection->close();
                        }

                        return;
                    }
                    $conn = $connection;
                    $buffer = '';

                    $connection->on('data', static function (string $chunk) use (&$buffer, $maxHeaderBytes, $maxPayloadBytes, $succeed, $fail): void {
                        $buffer .= $chunk;
                        try {
                            $frames = self::drainFrames($buffer, $maxHeaderBytes, $maxPayloadBytes);
                        } catch (Throwable $e) {
                            $fail($e);

                            return;
                        }
                        if ($frames !== []) {
                            $succeed($frames[0]);
                        }
                    });
                    $connection->on('error', static function (Throwable $e) use ($fail): void {
                        $fail(new RuntimeException('Rigmesh IPC connection error.', 0, $e));
                    });
                    $connection->on('close', static function () use ($fail): void {
                        $fail(new RuntimeException('Rigmesh IPC connection closed before response frame completed.'));
                    });

                    $connection->write($encoded);
                },
                static function (Throwable $e) use ($fail): void {
                    $fail(new RuntimeException('Unable to connect to local Rigmesh IPC server.', 0, $e));
                },
            );

            return $deferred->promise();
        };
    }

    /**
     * Construct a client backed by ReactPHP `react/socket` (with `dns => false`).
     */
    public static function fromReactSocket(
        string $stateDir,
        ?object $loop = null,
        ?object $connector = null,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): self {
        $transport = self::createReactTransport($loop, $connector, $timeoutSeconds, $maxHeaderBytes, $maxPayloadBytes);

        return self::fromStateDir($stateDir, $transport, $timeoutSeconds, $maxHeaderBytes, $maxPayloadBytes);
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getTimeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    /**
     * Request a `bsm.panel.snapshot` from the local Rigmesh node (or a peer via `peer_id`).
     *
     * @return array{header: array<string, mixed>, payload: string}|object
     */
    public function panelSnapshot(?string $peerId = null): array|object
    {
        $extra = [];
        if ($peerId !== null) {
            self::assertValidPeerId($peerId);
            $extra['peer_id'] = $peerId;
        }

        return $this->request(self::OP_PANEL_SNAPSHOT, $extra);
    }

    /**
     * Request a `bsm.panel.action` for a region using the strict `start|stop|restart|wake` allowlist.
     *
     * @return array{header: array<string, mixed>, payload: string}|object
     */
    public function panelAction(string $regionId, string $action, ?string $peerId = null): array|object
    {
        self::assertValidRegionId($regionId);
        $normalizedAction = strtolower(trim($action));
        if (!in_array($normalizedAction, self::ALLOWED_PANEL_ACTIONS, true)) {
            throw new InvalidArgumentException(
                'Disallowed panel action. Allowed: ' . implode(', ', self::ALLOWED_PANEL_ACTIONS) . '.'
            );
        }

        $extra = [
            'region_id' => $regionId,
            'action' => $normalizedAction,
        ];
        if ($peerId !== null) {
            self::assertValidPeerId($peerId);
            $extra['peer_id'] = $peerId;
        }

        return $this->request(self::OP_PANEL_ACTION, $extra);
    }

    /**
     * Request an observe-only `bsm.invoke` (`status|diagnose|check-update`).
     *
     * @return array{header: array<string, mixed>, payload: string}|object
     */
    public function invokeObserve(string $script, string $verb, ?string $peerId = null): array|object
    {
        self::assertValidScriptName($script);
        $normalizedVerb = strtolower(trim($verb));
        if (!in_array($normalizedVerb, self::ALLOWED_OBSERVE_VERBS, true)) {
            throw new InvalidArgumentException(
                'Disallowed observe verb. Allowed: ' . implode(', ', self::ALLOWED_OBSERVE_VERBS) . '.'
            );
        }

        $extra = [
            'script' => $script,
            'verb' => $normalizedVerb,
        ];
        if ($peerId !== null) {
            self::assertValidPeerId($peerId);
            $extra['peer_id'] = $peerId;
        }

        return $this->request(self::OP_INVOKE, $extra);
    }

    /**
     * Send an RM01 request frame with authenticated `op` and `token` header fields.
     *
     * @param array<string, mixed> $extraHeader
     * @return array{header: array<string, mixed>, payload: string}|object
     */
    public function request(string $op, array $extraHeader = [], string $payload = ''): array|object
    {
        $trimmedOp = trim($op);
        if ($trimmedOp === '') {
            throw new InvalidArgumentException('RM01 op must not be empty.');
        }

        $header = $extraHeader;
        $header['op'] = $trimmedOp;
        $header['token'] = $this->token;

        if ($this->transport !== null) {
            $result = ($this->transport)($header, $payload, $this->host, $this->port, $this->timeoutSeconds);
            if (is_object($result) && method_exists($result, 'then')) {
                return $result->then(static fn (mixed $reply): array => self::normalizeReply($reply));
            }

            return self::normalizeReply($result);
        }

        return $this->sendSyncFrame($header, $payload);
    }

    /**
     * Encode an RM01 wire frame.
     *
     * @param array<string, mixed> $header
     */
    public static function encodeFrame(
        array $header,
        string $payload = '',
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): string {
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new InvalidArgumentException('Invalid RM01 frame size limits.');
        }
        try {
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('RM01 frame header is not JSON-encodable.', 0, $e);
        }

        $headerLen = strlen($headerJson);
        $payloadLen = strlen($payload);
        if ($headerLen > $maxHeaderBytes) {
            throw new InvalidArgumentException("Header exceeds max size ({$headerLen} > {$maxHeaderBytes}).");
        }
        if ($payloadLen > $maxPayloadBytes) {
            throw new InvalidArgumentException("Payload exceeds max size ({$payloadLen} > {$maxPayloadBytes}).");
        }

        return self::RM01_MAGIC . pack('NN', $headerLen, $payloadLen) . $headerJson . $payload;
    }

    /**
     * Extract all complete RM01 frames from a streaming buffer.
     *
     * @return list<array{header: array<string, mixed>, payload: string}>
     */
    public static function drainFrames(
        string &$buffer,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): array {
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new InvalidArgumentException('Invalid RM01 frame size limits.');
        }

        $frames = [];
        $offset = 0;
        $total = strlen($buffer);

        while ($total - $offset >= self::RM01_PREFIX_BYTES) {
            if (substr($buffer, $offset, 4) !== self::RM01_MAGIC) {
                throw new RuntimeException('Invalid RM01 frame magic.');
            }

            /** @var array{1: int, 2: int} $lengths */
            $lengths = unpack('N2', substr($buffer, $offset + 4, 8));
            $headerLen = $lengths[1];
            $payloadLen = $lengths[2];

            if ($headerLen <= 0 || $headerLen > $maxHeaderBytes) {
                throw new RuntimeException("RM01 header length out of bounds: {$headerLen}.");
            }
            if ($payloadLen < 0 || $payloadLen > $maxPayloadBytes) {
                throw new RuntimeException("RM01 payload length out of bounds: {$payloadLen}.");
            }

            $frameSize = self::RM01_PREFIX_BYTES + $headerLen + $payloadLen;
            if ($total - $offset < $frameSize) {
                break;
            }

            $headerRaw = substr($buffer, $offset + self::RM01_PREFIX_BYTES, $headerLen);
            $payload = substr($buffer, $offset + self::RM01_PREFIX_BYTES + $headerLen, $payloadLen);

            try {
                $decoded = json_decode($headerRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException('Malformed JSON RM01 frame header.', 0, $e);
            }
            if (!is_array($decoded)) {
                throw new RuntimeException('RM01 frame header must decode to an object/array.');
            }

            $frames[] = [
                'header' => $decoded,
                'payload' => $payload,
            ];
            $offset += $frameSize;
        }

        if ($offset > 0) {
            $buffer = substr($buffer, $offset);
        }

        return $frames;
    }

    /**
     * Decode exactly one complete RM01 frame.
     *
     * @return array{header: array<string, mixed>, payload: string}
     */
    public static function decodeFrame(
        string $bytes,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): array {
        $buf = $bytes;
        $frames = self::drainFrames($buf, $maxHeaderBytes, $maxPayloadBytes);
        if (count($frames) !== 1 || $buf !== '') {
            throw new RuntimeException('Expected exactly one complete RM01 frame.');
        }

        return $frames[0];
    }

    /**
     * @param array<string, mixed> $header
     * @return array{header: array<string, mixed>, payload: string}
     */
    private function sendSyncFrame(array $header, string $payload): array
    {
        self::assertLoopbackHost($this->host);
        $encoded = self::encodeFrame($header, $payload, $this->maxHeaderBytes, $this->maxPayloadBytes);

        $errno = 0;
        $errstr = '';
        $uri = 'tcp://' . $this->host . ':' . $this->port;
        $sock = @stream_socket_client($uri, $errno, $errstr, $this->timeoutSeconds, STREAM_CLIENT_CONNECT);
        if ($sock === false) {
            throw new RuntimeException("Unable to connect to local Rigmesh IPC server ({$errno}).");
        }

        try {
            stream_set_blocking($sock, true);
            $wholeSec = (int) floor($this->timeoutSeconds);
            $microSec = (int) round(($this->timeoutSeconds - $wholeSec) * 1_000_000);
            stream_set_timeout($sock, $wholeSec, $microSec);

            $total = strlen($encoded);
            $written = 0;
            while ($written < $total) {
                $chunk = @fwrite($sock, substr($encoded, $written));
                if ($chunk === false || $chunk === 0) {
                    $meta = stream_get_meta_data($sock);
                    if ($meta['timed_out']) {
                        throw new RuntimeException('Timed out writing RM01 request frame.');
                    }
                    throw new RuntimeException('Failed to write RM01 request frame.');
                }
                $written += $chunk;
            }

            $buffer = '';
            while (true) {
                $chunk = @fread($sock, 8192);
                $meta = stream_get_meta_data($sock);
                if ($meta['timed_out']) {
                    throw new RuntimeException('Timed out waiting for RM01 response frame.');
                }
                if ($chunk === false) {
                    throw new RuntimeException('Failed to read RM01 response frame.');
                }
                if ($chunk !== '') {
                    $buffer .= $chunk;
                    $frames = self::drainFrames($buffer, $this->maxHeaderBytes, $this->maxPayloadBytes);
                    if ($frames !== []) {
                        return self::normalizeReply($frames[0]);
                    }
                }
                if ($chunk === '' || $meta['eof']) {
                    throw new RuntimeException('Rigmesh IPC connection closed before response frame completed.');
                }
            }
        } finally {
            fclose($sock);
        }
    }

    /**
     * @return array{header: array<string, mixed>, payload: string}
     */
    private static function normalizeReply(mixed $reply): array
    {
        if (!is_array($reply) || !isset($reply['header']) || !is_array($reply['header'])) {
            throw new RuntimeException('IPC transport returned an invalid frame shape.');
        }

        $header = $reply['header'];
        unset($header['token']);
        $payload = $reply['payload'] ?? '';
        if (!is_string($payload)) {
            throw new RuntimeException('IPC transport returned a non-string frame payload.');
        }

        return [
            'header' => $header,
            'payload' => $payload,
        ];
    }

    private static function readBoundedFile(string $path, int $maxBytes, string $label): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open {$label}.");
        }
        try {
            $data = stream_get_contents($handle, $maxBytes + 1);
            if ($data === false) {
                throw new RuntimeException("Unable to read {$label}.");
            }
            if (strlen($data) > $maxBytes) {
                throw new RuntimeException("{$label} exceeds maximum allowed size.");
            }

            return $data;
        } finally {
            fclose($handle);
        }
    }

    private static function assertLoopbackHost(string $host): void
    {
        if ($host !== self::LOOPBACK_HOST) {
            throw new InvalidArgumentException('Rigmesh IPC host must be exactly 127.0.0.1.');
        }
    }

    private static function assertPort(int $port): void
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Rigmesh IPC port must be between 1 and 65535.');
        }
    }

    private static function assertValidToken(string $token): void
    {
        if (preg_match(self::TOKEN_REGEX, $token) !== 1) {
            throw new InvalidArgumentException('Rigmesh IPC token must be exactly 64 hexadecimal characters.');
        }
    }

    private static function assertValidPeerId(string $peerId): void
    {
        if (preg_match(self::PEER_ID_REGEX, $peerId) !== 1) {
            throw new InvalidArgumentException('Invalid peer_id format.');
        }
    }

    private static function assertValidRegionId(string $regionId): void
    {
        if ($regionId === '.' || $regionId === '..' || preg_match(self::REGION_ID_REGEX, $regionId) !== 1) {
            throw new InvalidArgumentException('Invalid region_id format.');
        }
    }

    private static function assertValidScriptName(string $script): void
    {
        if ($script === '.' || str_contains($script, '..') || preg_match(self::SCRIPT_NAME_REGEX, $script) !== 1) {
            throw new InvalidArgumentException('Invalid script name format.');
        }
    }
}
