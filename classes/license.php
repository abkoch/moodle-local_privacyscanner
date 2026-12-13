<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_privacyscanner;

/**
 * PRO licence check.
 *
 * Licence keys are signed by the vendor (Ed25519) and verified offline – no data is sent to any server.
 * Format: PSCAN1.<base64url(JSON payload)>.<base64url(signature)>
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class license {
    /**
     * Licence ids revoked by the vendor (written by the vendor tools for each release; takes effect with the update).
     *
     * @var string[]
     */
    public const REVOKED = [];

    /** @var string Public key of the vendor (base64url, Ed25519). */
    public const PUBLICKEY = 'oP2HM5B0e4f2ct404McrJd5TTAyvCVCAFCtlWxNWtOA';

    /** @var string Key prefix and format version. */
    public const PREFIX = 'PSCAN1';

    /** @var string Product identifier. */
    public const PRODUCT = 'local_privacyscanner_pro';

    /** @var array|null Cached status. */
    protected static $status = null;

    /**
     * Base64url decoding.
     *
     * @param string $data
     * @return string|false
     */
    protected static function b64d(string $data) {
        return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
    }

    /**
     * Host name of this site.
     *
     * @return string
     */
    public static function host(): string {
        global $CFG;
        return strtolower((string)parse_url($CFG->wwwroot, PHP_URL_HOST));
    }

    /**
     * Does a site pattern (host, *.domain or *) match a host?
     *
     * @param string $pattern
     * @param string $host
     * @return bool
     */
    public static function host_matches(string $pattern, string $host): bool {
        $pattern = strtolower(trim($pattern));
        if ($pattern === '*' || $pattern === $host) {
            return true;
        }
        if (strpos($pattern, '*.') === 0) {
            $suffix = substr($pattern, 1);
            return substr($host, -strlen($suffix)) === $suffix;
        }
        return false;
    }

    /**
     * Check a licence key.
     *
     * @param string|null $key Key to check, null = configured key.
     * @return array ['valid' => bool, 'code' => string, 'payload' => array]
     */
    public static function check(?string $key = null): array {
        if ($key === null && self::$status !== null) {
            return self::$status;
        }
        $configured = $key === null;
        $key = preg_replace('/\s+/', '', (string)($key ?? get_config('local_privacyscanner', 'licensekey')));
        $result = self::verify($key);
        if ($configured) {
            self::$status = $result;
        }
        return $result;
    }

    /**
     * Verify a key.
     *
     * @param string $key
     * @param string|null $publickey Public key (base64url) to verify with; default: the key of the vendor. Other keys are
     *                               only used by the unit tests and never by check().
     * @return array
     */
    public static function verify(string $key, ?string $publickey = null): array {
        $fail = function (string $code, array $payload = []) {
            return ['valid' => false, 'code' => $code, 'payload' => $payload];
        };
        if ($key === '') {
            return $fail('missing');
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return $fail('nosodium');
        }
        $parts = explode('.', $key);
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return $fail('invalid');
        }
        $public = self::b64d($publickey ?? self::PUBLICKEY);
        $sig = self::b64d($parts[2]);
        if (
            $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $sig === false ||
                strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
        ) {
            return $fail('invalid');
        }
        try {
            $ok = sodium_crypto_sign_verify_detached($sig, $parts[0] . '.' . $parts[1], $public);
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            return $fail('invalid');
        }
        $payload = json_decode((string)self::b64d($parts[1]), true);
        if (!is_array($payload) || ($payload['product'] ?? '') !== self::PRODUCT) {
            return $fail('invalid');
        }
        if (in_array((string)($payload['lid'] ?? ''), self::REVOKED, true)) {
            return $fail('revoked', $payload);
        }
        if (!empty($payload['expires']) && (int)$payload['expires'] < time()) {
            return $fail('expired', $payload);
        }
        $host = self::host();
        $match = false;
        foreach ((array)($payload['sites'] ?? []) as $pattern) {
            if (self::host_matches((string)$pattern, $host)) {
                $match = true;
                break;
            }
        }
        // Alternatively bound to this platform by its binding value, without the vendor knowing its address.
        $binding = self::binding();
        if (!$match && $binding !== '') {
            foreach ((array)($payload['bind'] ?? []) as $value) {
                if (is_string($value) && hash_equals($binding, strtolower($value))) {
                    $match = true;
                    break;
                }
            }
        }
        if (!$match) {
            return $fail('site', $payload);
        }
        return ['valid' => true, 'code' => 'ok', 'payload' => $payload];
    }

    /**
     * Binding value of this platform: HMAC-SHA256 of its host name with a random secret of this platform.
     *
     * It ties a licence to this platform without revealing its address: the secret never leaves the platform, so the
     * value cannot be traced back to a host name, and on another platform (or with another secret) it does not match.
     *
     * @param bool $create Create the secret if it does not exist yet.
     * @return string 64 hexadecimal characters, or '' if there is no secret yet.
     */
    public static function binding(bool $create = false): string {
        $secret = (string)get_config('local_privacyscanner', 'feedbacksecret');
        if (strlen($secret) < 32) {
            if (!$create) {
                return '';
            }
            $secret = bin2hex(random_bytes(32));
            set_config('feedbacksecret', $secret, 'local_privacyscanner');
        }
        return hash_hmac('sha256', 'licence|' . self::host(), $secret);
    }

    /**
     * Is the PRO version licensed?
     *
     * @return bool
     */
    public static function has_pro(): bool {
        return self::check()['valid'];
    }

    /**
     * Throw an exception if the PRO version is not licensed.
     */
    public static function require_pro(): void {
        if (!self::has_pro()) {
            throw new \moodle_exception('prorequired', 'local_privacyscanner', new \moodle_url(
                '/local/privacyscanner/index.php',
                ['tab' => 'course']
            ));
        }
    }

    /**
     * Human readable licence status.
     *
     * @param array|null $status
     * @return string
     */
    public static function status_text(?array $status = null): string {
        $status = $status ?? self::check();
        $p = $status['payload'];
        $a = (object)[
            'licensee' => s((string)($p['licensee'] ?? '')),
            'sites' => empty($p['sites']) && !empty($p['bind']) ? get_string('license_bound', 'local_privacyscanner') :
                s(implode(', ', (array)($p['sites'] ?? []))),
            'expires' => empty($p['expires']) ? get_string('license_perpetual', 'local_privacyscanner') :
                userdate((int)$p['expires'], get_string('strftimedate', 'langconfig')),
            'host' => s(self::host()),
        ];
        return get_string('license_' . $status['code'], 'local_privacyscanner', $a);
    }

    /**
     * Reset the cache (after changing the key).
     */
    public static function reset_cache(): void {
        self::$status = null;
    }
}
