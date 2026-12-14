<?php
/**
 * SuiteApi — signed calls between the suite's apps (SUITE-API-1).
 *
 * One file, copied unchanged into every PHP app that offers or calls a suite
 * API. The specification is suite-api/API.md in the NetPanel repo; the Python
 * twin is suite_api.py. Version this file there and keep every copy identical.
 *
 * Server (in the app's admin/api.php):
 *
 *   require __DIR__ . '/includes/SuiteApi.php';
 *   $request = SuiteApi::verifyRequest($keys, $state_dir);   // exits with a JSON error if not valid
 *   switch ($request['action']) { case 'stats': SuiteApi::sendOk([...]); ... }
 *
 *   $keys = [
 *       'netpanel' => ['secret' => '<64 hex>', 'actions' => ['stats', 'run_cron'],
 *                      'ips' => ['203.0.113.10'], 'per_minute' => 60],
 *   ];
 *   $state_dir: a folder the web server can write to and never serves (the app's data/ folder).
 *
 * Client:
 *
 *   $result = SuiteApi::call('https://app.example.com/admin/api.php', 'netpanel', $secret, 'stats');
 *   // ['status' => 'ok', 'data' => [...]] or ['status' => 'error', 'message' => '...']
 */

declare(strict_types=1);

final class SuiteApi
{
    public const VERSION = 'SUITE-API-1';
    public const MAX_SKEW = 300;            // seconds a timestamp may differ from the server clock
    public const NONCE_TTL = 600;           // seconds a nonce is remembered (more than twice MAX_SKEW)
    public const MAX_BODY = 1048576;        // bytes
    public const DEFAULT_PER_MINUTE = 60;   // successful calls per key per minute
    public const LOGIN_TTL = 60;            // seconds an autologin token is valid

    /** The value signed with HMAC-SHA256. */
    public static function stringToSign(string $method, string $action, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [self::VERSION, strtoupper($method), $action, $timestamp, $nonce, hash('sha256', $body)]);
    }

    public static function signature(string $secret, string $method, string $action, string $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', self::stringToSign($method, $action, $timestamp, $nonce, $body), $secret);
    }

    // ─── Server ───────────────────────────────────────────────────────────────

    /**
     * Check the current request. On success returns
     * ['key' => key id, 'action' => action, 'params' => array from the JSON body];
     * otherwise sends the JSON error and exits.
     */
    public static function verifyRequest(array $keys, string $state_dir): array
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (strncmp($name, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
            }
        }
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        $result = self::check(
            $keys, $state_dir, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), (string) ($_GET['action'] ?? ''),
            $headers, $body, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), time()
        );
        if (!$result['ok']) {
            self::sendError($result['http'], $result['message']);
        }
        return ['key' => $result['key'], 'action' => $result['action'], 'params' => $result['params']];
    }

    /**
     * The checks themselves, without sending anything (for tests and other frameworks).
     * $headers: lower-case names. Returns ['ok' => bool, 'http' => int, 'message' => string,
     * 'key' => ?string, 'action' => string, 'params' => array].
     */
    public static function check(array $keys, string $state_dir, string $method, string $action, array $headers,
                                 string $body, string $remote_ip, int $now): array
    {
        $key_id = (string) ($headers['x-suite-key'] ?? '');
        $fail = function (int $http, string $message, string $why) use ($state_dir, $key_id, $action, $remote_ip, $now): array {
            self::audit($state_dir, $now, $key_id, $remote_ip, $action, "refused $http: $why");
            return ['ok' => false, 'http' => $http, 'message' => $message, 'key' => null, 'action' => $action, 'params' => []];
        };

        $method = strtoupper($method);
        if ($method !== 'GET' && $method !== 'POST') {
            return $fail(405, 'Method not allowed', 'method');
        }
        if (strlen($body) > self::MAX_BODY) {
            return $fail(413, 'Request too large', 'body size');
        }
        if (!preg_match('~^[a-z][a-z0-9_]{0,63}$~', $action)) {
            return $fail(400, 'Unknown action', 'action name');
        }

        $timestamp = (string) ($headers['x-suite-timestamp'] ?? '');
        $nonce = (string) ($headers['x-suite-nonce'] ?? '');
        $signature = strtolower((string) ($headers['x-suite-signature'] ?? ''));
        $key = $keys[$key_id] ?? null;
        if (!is_array($key) || strlen((string) ($key['secret'] ?? '')) < 32) {
            return $fail(401, 'Unauthorized', 'unknown key');
        }
        if (!empty($key['ips']) && !in_array($remote_ip, (array) $key['ips'], true)) {
            return $fail(401, 'Unauthorized', 'address not allowed');
        }
        if (!preg_match('~^\d{1,12}$~', $timestamp) || abs($now - (int) $timestamp) > self::MAX_SKEW) {
            return $fail(401, 'Unauthorized', 'timestamp');
        }
        if (!preg_match('~^[0-9a-f]{32}$~', $nonce)) {
            return $fail(401, 'Unauthorized', 'nonce format');
        }
        $expected = self::signature((string) $key['secret'], $method, $action, $timestamp, $nonce, $body);
        if (!hash_equals($expected, $signature)) {
            return $fail(401, 'Unauthorized', 'signature');
        }
        if (!in_array($action, (array) ($key['actions'] ?? []), true)) {
            return $fail(403, 'Action not allowed', 'action not allowed');
        }

        $params = [];
        if ($body !== '') {
            // A JSON object only ("{...}"); arrays and scalars are refused, as in suite_api.py
            $params = str_starts_with(ltrim($body), '{') ? json_decode($body, true) : null;
            if (!is_array($params)) {
                return $fail(400, 'The body must be a JSON object', 'body');
            }
        }

        // Single use, and the rate limit: both in one locked state file
        $state_error = self::useNonceAndCount($state_dir, $key_id, $nonce, $now,
                                              (int) ($key['per_minute'] ?? self::DEFAULT_PER_MINUTE));
        if ($state_error !== null) {
            return $fail($state_error[0], $state_error[1], $state_error[2]);
        }

        self::audit($state_dir, $now, $key_id, $remote_ip, $action, 'accepted');
        return ['ok' => true, 'http' => 200, 'message' => '', 'key' => $key_id, 'action' => $action, 'params' => $params];
    }

    /** Returns null, or [http, message, log reason]. */
    private static function useNonceAndCount(string $state_dir, string $key_id, string $nonce, int $now, int $per_minute): ?array
    {
        $file = rtrim($state_dir, '/') . '/suite-api-state.json';
        $fh = @fopen($file, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return [500, 'Server error', 'state file not writable'];
        }
        try {
            $state = json_decode((string) stream_get_contents($fh), true);
            $state = is_array($state) ? $state : [];
            $nonces = array_filter((array) ($state['nonces'] ?? []), fn($expires) => $expires > $now);
            if (isset($nonces[$nonce])) {
                return [401, 'Unauthorized', 'nonce reused'];
            }
            $minute = intdiv($now, 60);
            $rate = (array) ($state['rate'][$key_id] ?? []);
            $count = ($rate['minute'] ?? null) === $minute ? (int) $rate['count'] : 0;
            if ($count >= $per_minute) {
                return [429, 'Too many requests', 'rate limit'];
            }
            $nonces[$nonce] = $now + self::NONCE_TTL;
            $state['nonces'] = $nonces;
            $state['rate'][$key_id] = ['minute' => $minute, 'count' => $count + 1];
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($state));
            fflush($fh);
            return null;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Autologin (get_autologin_url): a new single-use token that logs the browser in as
     * $account within LOGIN_TTL seconds. Only its SHA-256 is stored.
     */
    public static function issueLoginToken(string $state_dir, string $key_id, string $account, ?int $now = null): string
    {
        $now ??= time();
        $token = bin2hex(random_bytes(32));
        $ok = self::withLoginTokens($state_dir, $now, function (array &$tokens) use ($token, $key_id, $account, $now): bool {
            $tokens[hash('sha256', $token)] = ['expires' => $now + self::LOGIN_TTL, 'account' => $account, 'key' => $key_id];
            return true;
        });
        if (!$ok) {
            throw new RuntimeException('Login token store not writable');
        }
        self::audit($state_dir, $now, $key_id, '', 'get_autologin_url', 'login token for ' . substr(preg_replace('~[^\w.@\-]~', '?', $account), 0, 64));
        return $token;
    }

    /**
     * The account a token logs in as, or null. A token works once: it is removed
     * whether or not it has expired.
     */
    public static function useLoginToken(string $state_dir, string $token, string $ip = '', ?int $now = null): ?string
    {
        $now ??= time();
        if (!preg_match('~^[0-9a-f]{64}$~D', $token)) {
            return null;
        }
        $found = null;
        self::withLoginTokens($state_dir, $now, function (array &$tokens) use ($token, $now, &$found): bool {
            $hash = hash('sha256', $token);
            if (!isset($tokens[$hash])) {
                return false;
            }
            $entry = $tokens[$hash];
            unset($tokens[$hash]);
            if ((int) ($entry['expires'] ?? 0) >= $now && is_string($entry['account'] ?? null)) {
                $found = $entry;
            }
            return true;
        });
        self::audit($state_dir, $now, (string) ($found['key'] ?? ''), $ip, 'autologin',
                    $found ? 'logged in as ' . substr(preg_replace('~[^\w.@\-]~', '?', $found['account']), 0, 64) : 'refused: unknown, used or expired token');
        return $found['account'] ?? null;
    }

    /** Runs $change on the stored tokens (expired ones dropped) under a lock; saves if it returns true. */
    private static function withLoginTokens(string $state_dir, int $now, callable $change): bool
    {
        $fh = @fopen(rtrim($state_dir, '/') . '/login-tokens.json', 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return false;
        }
        try {
            $tokens = json_decode((string) stream_get_contents($fh), true);
            $tokens = array_filter(is_array($tokens) ? $tokens : [], fn($t) => is_array($t) && (int) ($t['expires'] ?? 0) >= $now);
            $save = $change($tokens);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode((object) $tokens));
            fflush($fh);
            return $save;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function audit(string $state_dir, int $now, string $key_id, string $ip, string $action, string $result): void
    {
        $clean = fn(string $s) => substr(preg_replace('~[^\w.:\-]~', '?', $s), 0, 64);
        $line = gmdate('Y-m-d\TH:i:s\Z', $now) . "\t" . $clean($key_id) . "\t" . $clean($ip) . "\t" .
                $clean($action) . "\t" . $result . "\n";
        @file_put_contents(rtrim($state_dir, '/') . '/suite-api.log', $line, FILE_APPEND | LOCK_EX);
    }

    // ─── Background jobs (PHP apps) ──────────────────────────────────────────
    //
    // Admin actions such as run_cron start the app's own command-line scripts
    // (cron.php --rebuild, scanner.php 3…) instead of copying their code. They
    // can run for minutes, so they run detached and the call returns at once.

    /**
     * Start the app's own command-line jobs in the background and return at once.
     * $commands is a list of argument lists, each run in order with the PHP CLI,
     * from $cwd, for example [['cron.php', '--hourly-stats'], ['cron.php', '--rebuild']].
     * The output goes to jobs.log in the state directory. Returns false, and starts
     * nothing, while the job of the same name is still running.
     */
    public static function startJob(string $state_dir, string $key_id, string $name, string $cwd, array $commands): bool
    {
        $state_dir = rtrim($state_dir, '/');
        $lock = $state_dir . '/job-' . preg_replace('~[^A-Za-z0-9_\-]~', '_', $name) . '.lock';

        // Refuse while the job holds its lock (the job keeps it until it ends)
        $fh = @fopen($lock, 'c');
        if ($fh === false) {
            throw new RuntimeException("$lock could not be opened");
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        flock($fh, LOCK_UN);
        fclose($fh);

        $php = self::findProgram(['php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php'], [PHP_BINDIR, '/usr/bin', '/usr/local/bin']);
        $log = $state_dir . '/jobs.log';
        $stamp = '$(date -u +%Y-%m-%dT%H:%M:%SZ)';

        // Every value is quoted; none comes from the request
        $script = 'exec >>' . escapeshellarg($log) . ' 2>&1; cd ' . escapeshellarg($cwd) . ' || exit 1';
        foreach ($commands as $argv) {
            $line = implode(' ', array_map('escapeshellarg', $argv));
            $label = escapeshellarg($name . ': ' . implode(' ', $argv));
            $script .= "; echo \"$stamp start \"$label; " . escapeshellarg($php) . ' ' . $line
                     . "; echo \"$stamp exit \$? \"$label";
        }

        $setsid = self::findProgram(['setsid'], ['/usr/bin', '/bin']);
        $flock = self::findProgram(['flock'], ['/usr/bin', '/bin']);
        $null = ['file', '/dev/null', 'r'];
        $proc = proc_open([$setsid, '-f', $flock, '-n', $lock, '/bin/sh', '-c', $script],
                          [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $cwd);
        if (!is_resource($proc)) {
            throw new RuntimeException("Job $name could not be started");
        }
        proc_close($proc); // setsid -f returns as soon as the job is detached

        self::audit($state_dir, time(), $key_id, $_SERVER['REMOTE_ADDR'] ?? '', $name, 'job started');
        return true;
    }

    private static function findProgram(array $names, array $dirs): string
    {
        foreach ($names as $name) {
            foreach ($dirs as $dir) {
                if (is_executable("$dir/$name")) {
                    return "$dir/$name";
                }
            }
        }
        throw new RuntimeException($names[0] . ' was not found');
    }

    public static function sendOk(array $data = []): void
    {
        self::send(200, ['status' => 'ok', 'data' => (object) $data]);
    }

    public static function sendError(int $http, string $message): void
    {
        self::send($http, ['status' => 'error', 'message' => $message]);
    }

    private static function send(int $http, array $payload): void
    {
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─── Client ───────────────────────────────────────────────────────────────

    /**
     * Call another app's suite API. Returns its decoded JSON, or
     * ['status' => 'error', 'message' => ...] when the call itself fails.
     */
    public static function call(string $url, string $key_id, string $secret, string $action, ?array $params = null,
                                string $method = 'POST', int $timeout = 10): array
    {
        $method = strtoupper($method);
        $body = ($params === null || $method === 'GET') ? '' : (string) json_encode((object) $params);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'Accept: application/json',
            'X-Suite-Key: ' . $key_id,
            'X-Suite-Timestamp: ' . $timestamp,
            'X-Suite-Nonce: ' . $nonce,
            'X-Suite-Signature: ' . self::signature($secret, $method, $action, $timestamp, $nonce, $body),
        ];
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json';
        }

        $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . 'action=' . rawurlencode($action));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($raw === false) {
            return ['status' => 'error', 'message' => 'Connection failed: ' . $error];
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || !isset($decoded['status'])) {
            return ['status' => 'error', 'message' => "Invalid response (HTTP $code)"];
        }
        return $decoded;
    }
}
