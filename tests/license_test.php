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
 * Tests of the licence check (no valid key is available in tests: the private key is never part of the plugin).
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\license
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\license::class)]
final class license_test extends \advanced_testcase {
    /**
     * Reset static caches that outlive the test.
     */
    protected function tearDown(): void {
        license::reset_cache();
        parent::tearDown();
    }

    /**
     * Missing and invalid keys.
     */
    public function test_invalid_keys(): void {
        $this->resetAfterTest();
        license::reset_cache();
        $this->assertFalse(license::has_pro());
        $this->assertSame('missing', license::check('')['code']);
        $this->assertSame('invalid', license::check('nonsense')['code']);
        $payload = rtrim(strtr(
            base64_encode(json_encode(['product' => 'local_privacyscanner_pro', 'sites' => ['*']])),
            '+/',
            '-_'
        ), '=');
        $this->assertSame('invalid', license::check('PSCAN1.' . $payload . '.' . str_repeat('A', 86))['code']);
        // A key signed with another key pair is rejected.
        $pair = sodium_crypto_sign_keypair();
        $sig = sodium_crypto_sign_detached('PSCAN1.' . $payload, sodium_crypto_sign_secretkey($pair));
        $forged = 'PSCAN1.' . $payload . '.' . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
        $this->assertSame('invalid', license::check($forged)['code']);
        set_config('licensekey', $forged, 'local_privacyscanner');
        license::reset_cache();
        $this->assertFalse(license::has_pro());
        $this->expectException(\moodle_exception::class);
        license::require_pro();
    }

    /**
     * Sign a payload with a key pair of the test.
     *
     * @param array $payload
     * @param string $pair
     * @return string
     */
    protected function sign(array $payload, string $pair): string {
        $b64 = fn($d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
        $body = 'PSCAN1.' . $b64(json_encode($payload + ['product' => 'local_privacyscanner_pro', 'expires' => time() + 86400]));
        return $body . '.' . $b64(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($pair)));
    }

    /**
     * Keys for host names keep working; keys bound by the binding value only work on this platform.
     */
    public function test_sites_and_binding(): void {
        $this->resetAfterTest();
        $pair = sodium_crypto_sign_keypair();
        $public = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($pair)), '+/', '-_'), '=');

        // Host names, as before.
        $this->assertSame('ok', license::verify($this->sign(['sites' => [license::host()]], $pair), $public)['code']);
        $this->assertSame('site', license::verify($this->sign(['sites' => ['other.example.org']], $pair), $public)['code']);

        // No secret yet: no binding value, bound keys do not match.
        $this->assertSame('', license::binding());
        $binding = license::binding(true);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $binding);
        $this->assertSame($binding, license::binding());
        $this->assertStringNotContainsString(license::host(), $binding);

        $bound = $this->sign(['bind' => [$binding]], $pair);
        $this->assertSame('ok', license::verify($bound, $public)['code']);
        $this->assertSame('ok', license::verify($this->sign(
            ['sites' => ['other.example.org'], 'bind' => [strtoupper($binding)]],
            $pair
        ), $public)['code']);
        $this->assertSame('site', license::verify($this->sign(['bind' => [str_repeat('a', 64)]], $pair), $public)['code']);

        // Another secret (another platform, or a new secret): the key no longer matches.
        set_config('feedbacksecret', str_repeat('b', 64), 'local_privacyscanner');
        $this->assertSame('site', license::verify($bound, $public)['code']);

        // The key of the vendor is used unless another one is given.
        $this->assertSame('invalid', license::verify($bound)['code']);
    }

    /**
     * Site patterns.
     */
    public function test_host_matches(): void {
        $this->assertTrue(license::host_matches('*', 'moodle.example.org'));
        $this->assertTrue(license::host_matches('Moodle.Example.org', 'moodle.example.org'));
        $this->assertTrue(license::host_matches('*.example.org', 'moodle.example.org'));
        $this->assertFalse(license::host_matches('*.example.org', 'example.org.evil.com'));
        $this->assertFalse(license::host_matches('*.example.org', 'notexample.org'));
        $this->assertFalse(license::host_matches('moodle.example.org', 'other.example.org'));
    }
}
