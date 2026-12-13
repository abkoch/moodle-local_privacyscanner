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
 * Tests of manual ratings (accepted entries and findings) and their effect on the key figures.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\overrides
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\overrides::class)]
final class overrides_test extends \advanced_testcase {
    /**
     * A result record with two findings.
     *
     * @return \stdClass
     */
    protected function record(): \stdClass {
        $findings = [
            ['c' => 'domain_critical', 's' => status::CRIT, 'a' => 'flow',
                'p' => ['domain' => 'googletagmanager.com', 'cat' => 'tracking', 'use' => 'script']],
            ['c' => 'noprovider', 's' => status::WARN, 'a' => 'privacy'],
        ];
        $risk = risk::load($findings);
        return (object)['id' => 0, 'component' => 'local_x', 'privacystatus' => status::WARN, 'flowstatus' => status::CRIT,
            'risk' => $risk, 'findingscount' => 2, 'score' => score::compute(status::CRIT, $risk),
            'd' => ['findings' => $findings]];
    }

    /**
     * Without overrides nothing changes.
     */
    public function test_no_override(): void {
        $this->resetAfterTest();
        $rec = $this->record();
        overrides::apply('system', $rec);
        $this->assertFalse((bool)$rec->overridden);
        $this->assertEqualsWithDelta(0.9, $rec->risk, 0.001);
        $this->assertSame(2, $rec->findingscount);
        $this->assertSame(score::compute(status::CRIT, 0.9), $rec->score);
    }

    /**
     * An accepted finding no longer counts: traffic light, risk load, count and score are recomputed.
     */
    public function test_accept_finding(): void {
        $this->resetAfterTest();
        $rec = $this->record();
        $key = overrides::finding_key($rec->d['findings'][0]);
        overrides::set('system', 'local_x', $key, true, 'Consent banner in place', 2);
        overrides::apply('system', $rec);
        $this->assertTrue((bool)$rec->overridden);
        $this->assertSame(status::OK, $rec->flowstatus);
        $this->assertSame(status::WARN, $rec->privacystatus);
        $this->assertEqualsWithDelta(0.1, $rec->risk, 0.001);
        $this->assertSame(1, $rec->findingscount);
        $this->assertSame(score::compute(status::WARN, 0.1), $rec->score);
        $this->assertTrue(overrides::has_comment('system', 'local_x'));
    }

    /**
     * An accepted entry is green with score 100; the values without the override are kept.
     */
    public function test_accept_entry(): void {
        $this->resetAfterTest();
        $rec = $this->record();
        overrides::set('system', 'local_x', '', true, '', 2);
        overrides::apply('system', $rec);
        $this->assertSame(status::OK, $rec->flowstatus);
        $this->assertSame(status::OK, $rec->privacystatus);
        $this->assertSame(100, $rec->score);
        $this->assertSame(0, $rec->findingscount);
        $this->assertSame(2, $rec->basecount);
        // Removing the override (not accepted, no comment) deletes the record.
        overrides::set('system', 'local_x', '', false, '', 2);
        $this->assertNull(overrides::get('system', 'local_x'));
    }

    /**
     * The finding key does not depend on counts or locations.
     */
    public function test_finding_key_stable(): void {
        $a = ['c' => 'domain_unknown', 'p' => ['domain' => 'x.com', 'cat' => 'unknown', 'count' => 1], 'l' => [['a.php', 1]]];
        $b = ['c' => 'domain_unknown', 'p' => ['domain' => 'x.com', 'cat' => 'unknown', 'count' => 7], 'l' => [['b.php', 9]]];
        $this->assertSame(overrides::finding_key($a), overrides::finding_key($b));
        $b['p']['domain'] = 'y.com';
        $this->assertNotSame(overrides::finding_key($a), overrides::finding_key($b));
    }
}
