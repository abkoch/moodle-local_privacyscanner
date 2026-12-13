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
 * Tests of the notice that has to be acknowledged before the first use.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\acknowledgement
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\acknowledgement::class)]
final class acknowledgement_test extends \advanced_testcase {
    /**
     * Acknowledgement per user and version of the notice.
     */
    public function test_acknowledge(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->assertFalse(acknowledgement::is_acknowledged());
        acknowledgement::acknowledge();
        $this->assertTrue(acknowledgement::is_acknowledged());
        $this->assertGreaterThan(0, acknowledgement::time((int)$user->id));

        // An older version of the notice has to be acknowledged again.
        set_user_preference(acknowledgement::PREFERENCE, (acknowledgement::VERSION - 1) . ':' . time());
        $this->assertFalse(acknowledgement::is_acknowledged());
        set_user_preference(acknowledgement::PREFERENCE, 'garbage');
        $this->assertFalse(acknowledgement::is_acknowledged());

        // Other users are not affected.
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(acknowledgement::is_acknowledged());
    }
}
