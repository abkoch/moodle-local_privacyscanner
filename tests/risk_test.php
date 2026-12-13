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
 * Tests of the risk weights.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\risk
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\risk::class)]
final class risk_test extends \basic_testcase {
    /**
     * Address finding: risk = recipient factor × usage factor, traffic light from the risk.
     */
    public function test_address_weight(): void {
        $f = ['c' => 'domain_critical', 's' => status::CRIT, 'a' => 'flow',
            'p' => ['domain' => 'googletagmanager.com', 'cat' => 'tracking', 'use' => 'script']];
        $this->assertEqualsWithDelta(0.8, risk::parts($f)['raw'], 0.001);
        $this->assertEqualsWithDelta(0.8, risk::weight($f), 0.001);
        $this->assertSame(status::CRIT, risk::status(0.7));
        $this->assertSame(status::WARN, risk::status(0.2));
        $this->assertSame(status::OK, risk::status(0.035));
        // Standard plugins: one level milder.
        $this->assertSame(status::WARN, risk::status(0.7, true));
        $this->assertSame(status::OK, risk::status(0.2, true));
    }

    /**
     * The weight always lies in the range of the traffic light of the finding.
     */
    public function test_weight_limited_to_band(): void {
        // Red raw risk on an orange finding (e.g. standard plugin): limited to 0.49.
        $f = ['c' => 'domain_critical', 's' => status::WARN, 'a' => 'flow', 'p' => ['cat' => 'tracking', 'use' => 'script']];
        $this->assertEqualsWithDelta(0.49, risk::weight($f), 0.001);
        // Low raw risk on a red finding: raised to 0.5.
        $f = ['c' => 'p_outgoing', 's' => status::CRIT, 'a' => 'flow', 'p' => []];
        $this->assertEqualsWithDelta(0.5, risk::weight($f), 0.001);
        // Green finding.
        $f = ['c' => 'domain_unknown', 's' => status::OK, 'a' => 'flow', 'p' => ['cat' => 'unknown', 'use' => 'reference']];
        $this->assertLessThan(0.1, risk::weight($f));
    }

    /**
     * Fixed weights, allowed domains and unknown categories.
     */
    public function test_fixed_and_special_factors(): void {
        $f = ['c' => 'p_risk_obfuscation', 's' => status::CRIT, 'a' => 'privacy'];
        $this->assertEqualsWithDelta(0.6, risk::weight($f), 0.001);
        $this->assertSame(0.0, risk::recipient('allowed'));
        $this->assertSame(risk::RECIPIENT['unknown'], risk::recipient('doesnotexist'));
        $this->assertSame(risk::USAGE['unknown'], risk::usage('doesnotexist'));
    }

    /**
     * Only orange and red, active findings count; a skip callback excludes accepted findings.
     */
    public function test_load_and_count(): void {
        $findings = [
            ['c' => 'p_risk_obfuscation', 's' => status::CRIT, 'a' => 'privacy'],
            ['c' => 'noprovider', 's' => status::WARN, 'a' => 'privacy'],
            ['c' => 'tasks', 's' => status::OK, 'a' => 'info'],
            ['c' => 'p_outgoing', 's' => status::WARN, 'a' => 'flow', 'x' => 1],
            ['c' => 'domain_unknown', 's' => status::OK, 'a' => 'flow', 'p' => ['cat' => 'unknown', 'use' => 'link']],
        ];
        $this->assertSame(2, risk::count($findings));
        $this->assertEqualsWithDelta(0.7, risk::load($findings), 0.001);
        $skip = function (array $f): bool {
            return $f['c'] === 'p_risk_obfuscation';
        };
        $this->assertSame(1, risk::count($findings, $skip));
        $this->assertEqualsWithDelta(0.1, risk::load($findings, $skip), 0.001);
    }

    /**
     * Gaps in the documentation of the Privacy API are at most orange and lighter than actual transfers.
     */
    public function test_documentation_findings(): void {
        foreach (risk::DOCUMENTATION as $code) {
            $f = ['c' => $code, 's' => status::CRIT, 'a' => 'privacy'];
            $this->assertSame(status::WARN, risk::severity($f), $code);
            $this->assertLessThan(risk::CRIT, risk::weight($f), $code);
        }
        // An undeclared transfer weighs less than a tracking script or an unknown recipient receiving personal data.
        $doc = risk::weight(['c' => 'undeclared_transfer', 's' => status::WARN, 'a' => 'privacy']);
        $tracking = risk::weight(['c' => 'domain_critical', 's' => status::CRIT, 'a' => 'flow',
            'p' => ['cat' => 'tracking', 'use' => 'script']]);
        $unknown = risk::weight(['c' => 'domain_unknown', 's' => status::CRIT, 'a' => 'flow',
            'p' => ['cat' => 'unknown', 'use' => 'personal']]);
        $this->assertLessThan($tracking, $doc);
        $this->assertLessThan($unknown, $doc);
        // Access findings weigh like data flows.
        $this->assertSame(1.0, risk::weight(['c' => 'access_guest_admin', 's' => status::CRIT, 'a' => 'access']));
        $this->assertSame(0.7, risk::weight(['c' => 'access_guest_public', 's' => status::CRIT, 'a' => 'access']));
    }

    /**
     * Explanation texts.
     */
    public function test_explain(): void {
        $f = ['c' => 'domain_critical', 's' => status::WARN, 'a' => 'flow', 'p' => ['cat' => 'tracking', 'use' => 'script']];
        $text = risk::explain($f);
        $this->assertStringContainsString('0', $text);
        $this->assertNotSame('', risk::explain(['c' => 'noprovider', 's' => status::WARN, 'a' => 'privacy']));
    }
}
