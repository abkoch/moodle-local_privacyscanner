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
 * Tests of the score calculation.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\score
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\score::class)]
final class score_test extends \basic_testcase {
    /**
     * Score = lower limit + width / (1 + risk load), always within the range of the traffic light.
     */
    public function test_compute(): void {
        $this->assertSame(100, score::compute(status::OK, 0.0));
        $this->assertSame(82, score::compute(status::WARN, 0.2));
        $this->assertSame(89, score::compute(status::WARN, 0.0));
        $this->assertSame(25, score::compute(status::CRIT, 0.9));
        $this->assertSame(12, score::compute(status::CRIT, 3.0));
        $this->assertSame(49, score::compute(status::CRIT, 0.0));
        // Never leaves the range.
        $this->assertGreaterThanOrEqual(50, score::compute(status::WARN, 1000.0));
        $this->assertGreaterThanOrEqual(0, score::compute(status::CRIT, 1000.0));
        // Negative loads are treated as 0.
        $this->assertSame(89, score::compute(status::WARN, -5.0));
    }

    /**
     * Expected protection of a person (weakest link).
     */
    public function test_expected_weakest(): void {
        // Nobody encounters anything: 1.
        $this->assertEqualsWithDelta(1.0, score::expected_weakest([]), 0.0001);
        // One entry for everybody: its value.
        $this->assertEqualsWithDelta(0.25, score::expected_weakest([[0.25, 1.0], [0.9, 1.0]]), 0.0001);
        // Half of the people encounter a weak entry, everybody a medium one.
        $this->assertEqualsWithDelta(0.5 * 0.25 + 0.5 * 0.8, score::expected_weakest([[0.8, 1.0], [0.25, 0.5]]), 0.0001);
        // Entries without reach do not count, order of the input does not matter.
        $this->assertEqualsWithDelta(
            score::expected_weakest([[0.25, 0.5], [0.8, 1.0], [0.0, 0.0]]),
            score::expected_weakest([[0.0, 0.0], [0.8, 1.0], [0.25, 0.5]]),
            0.0001
        );
        // Many small problems do not add up: 100 orange entries for everybody are as good as one.
        $this->assertEqualsWithDelta(0.76, score::expected_weakest(array_fill(0, 100, [0.76, 1.0])), 0.0001);
    }

    /**
     * Entries in the area score: standard plugins count with a tenth of their deficit.
     */
    public function test_item(): void {
        $this->assertEquals([0.76, 1.0], score::item('addon', 76, 1.0));
        $this->assertEqualsWithDelta(0.976, score::item('standard', 76, 1.0)[0], 0.0001);
        $this->assertEqualsWithDelta(0.976, score::item('core', 76, 0.5)[0], 0.0001);
        $this->assertSame(0.0, score::item('addon', 50, -1.0)[1]);
    }

    /**
     * Area score: limited while critical or potentially critical entries are used.
     */
    public function test_area(): void {
        $this->assertSame(['score' => 96, 'raw' => 96.8, 'cap' => null, 'status' => status::OK], score::area(0.968, status::WARN));
        $this->assertSame(89, score::area(0.99, status::CRIT)['score']);
        $this->assertSame(89, score::area(0.99, status::CRIT)['cap']);
        $this->assertSame(status::WARN, score::area(0.99, status::CRIT)['status']);
        $this->assertSame(99, score::area(1.0, status::WARN)['score']);
        $this->assertSame(100, score::area(1.0, status::OK)['score']);
        $this->assertSame(status::CRIT, score::area(0.3, status::CRIT)['status']);
    }

    /**
     * Traffic light of a score and the formula text.
     */
    public function test_status_and_formula(): void {
        $this->assertSame(status::CRIT, score::status(49));
        $this->assertSame(status::WARN, score::status(50));
        $this->assertSame(status::WARN, score::status(89));
        $this->assertSame(status::OK, score::status(90));
        $this->assertSame(status::OK, score::status(100));
        $formula = score::formula(status::WARN, 0.2, 82);
        $this->assertStringContainsString('50', $formula);
        $this->assertStringContainsString('39', $formula);
        $this->assertStringContainsString('82', $formula);
    }
}
