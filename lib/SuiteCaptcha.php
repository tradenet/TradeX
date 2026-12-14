<?php
/**
 * SuiteCaptcha — Cloudflare Turnstile for the suite's public forms (SUITE-CAPTCHA-1).
 *
 * One file, copied unchanged into every PHP app with a public form, like
 * SuiteApi.php. The master copy is suite-api/SuiteCaptcha.php in the NetPanel
 * repo, described in suite-api/CAPTCHA.md. Keep every copy identical.
 *
 * Every app stores the keys under the same two setting names:
 *   turnstile_site_key    public, goes in the page
 *   turnstile_secret_key  private, never sent to the browser
 *
 * In the form (the page loads SuiteCaptcha::SCRIPT_URL once):
 *
 *   <div class="cf-turnstile" data-sitekey="SITE KEY" data-action="linkx-submit"></div>
 *
 * When the form is posted:
 *
 *   $error = SuiteCaptcha::verify($site_key, $secret_key, 'linkx-submit');
 *   if ($error !== null) { show SuiteCaptcha::message($error) }
 *
 * verify() refuses when either key is missing: a form that asks for the check
 * is never let through because the check was not set up. It refuses a token
 * solved on another host name, or for another form when an action is given.
 */

declare(strict_types=1);

final class SuiteCaptcha
{
    public const VERSION = 'SUITE-CAPTCHA-1';
    public const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const FIELD = 'cf-turnstile-response';   // the form field the widget fills in
    public const MAX_TOKEN = 2048;
    public const TIMEOUT = 10;                       // seconds for one siteverify request

    /** Cloudflare's test secret keys. They answer for host name example.com and send no action. */
    public const TEST_SECRETS = [
        '1x0000000000000000000000000000000AA',
        '2x0000000000000000000000000000000AA',
        '3x0000000000000000000000000000000AA',
    ];

    /**
     * Check the visitor's Turnstile token. Returns null when it passes, otherwise an error code:
     *   not-configured     the site key or secret key is empty
     *   missing-token      the form came without a token
     *   unreachable        Cloudflare could not be asked, or gave no usable answer
     *   hostname-mismatch  the token was solved on a host name not in $hostnames
     *   action-mismatch    the token was solved for another form
     *   or one of Cloudflare's codes, such as invalid-input-response or timeout-or-duplicate
     *
     * $action:    the form's data-action; '' skips the check.
     * $hostnames: the host names the widget may be shown on; null means this request's host.
     * $token:     null reads it from $_POST.
     * $post:      for tests, function (string $url, array $fields): ?string returning the response body.
     */
    public static function verify(?string $site_key, ?string $secret_key, string $action = '',
                                  ?array $hostnames = null, ?string $token = null, ?callable $post = null): ?string
    {
        $site_key = trim((string) $site_key);
        $secret_key = trim((string) $secret_key);
        if ($site_key === '' || $secret_key === '') {
            return 'not-configured';
        }

        $token ??= is_string($_POST[self::FIELD] ?? null) ? $_POST[self::FIELD] : '';
        if ($token === '' || strlen($token) > self::MAX_TOKEN) {
            return 'missing-token';
        }

        $post ??= [self::class, 'httpPost'];
        $fields = ['secret' => $secret_key, 'response' => $token, 'idempotency_key' => self::uuid()];

        // One retry with the same idempotency key, so a retried check is not taken for a replay
        $answer = null;
        for ($try = 0; $try < 2; $try++) {
            $body = $post(self::VERIFY_URL, $fields);
            $answer = is_string($body) ? json_decode($body, true) : null;
            if (is_array($answer) && !in_array('internal-error', (array) ($answer['error-codes'] ?? []), true)) {
                break;
            }
            $answer = null;
        }
        if (!is_array($answer) || !array_key_exists('success', $answer)) {
            return 'unreachable';
        }
        if ($answer['success'] !== true) {
            $codes = array_values(array_filter((array) ($answer['error-codes'] ?? []), 'is_string'));
            return $codes[0] ?? 'invalid-input-response';
        }

        $test = in_array($secret_key, self::TEST_SECRETS, true);
        $hostname = strtolower((string) ($answer['hostname'] ?? ''));
        $allowed = array_map('strtolower', $hostnames ?? [self::requestHost()]);
        if ($test ? $hostname !== 'example.com' : !in_array($hostname, $allowed, true) || $hostname === '') {
            return 'hostname-mismatch';
        }
        if ($action !== '' && !$test && (string) ($answer['action'] ?? '') !== $action) {
            return 'action-mismatch';
        }
        return null;
    }

    /** Text for the visitor. Apps may use their own wording instead. */
    public static function message(string $error): string
    {
        return match ($error) {
            'not-configured' => 'This form cannot be sent right now because its security check is not set up. Please let the site owner know.',
            'missing-token' => 'Please complete the security check.',
            'unreachable' => 'The security check could not be verified. Please try again in a moment.',
            'timeout-or-duplicate' => 'The security check expired. Please complete it again.',
            default => 'The security check failed. Please try again.',
        };
    }

    /** This request's host name, lower case, without a port. */
    public static function requestHost(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        return preg_replace('/:\d+$/', '', $host) ?? '';
    }

    /** POST form fields and return the response body, or null. */
    public static function httpPost(string $url, array $fields): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($fields),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $body = curl_exec($ch);
            return is_string($body) ? $body : null;
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($fields),
            'timeout' => self::TIMEOUT,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);
        return is_string($body) ? $body : null;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
