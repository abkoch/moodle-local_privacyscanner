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

namespace local_privacyscanner\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Tests of the privacy provider of the plugin itself.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\privacy\provider
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\privacy\provider::class)]
final class provider_test extends provider_testcase {
    /**
     * Create data of a user.
     *
     * @return \stdClass
     */
    protected function create_data(): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('local_privacyscanner_scan', (object)['userid' => $user->id, 'timestarted' => time(),
            'timefinished' => time()]);
        \local_privacyscanner\overrides::set('system', 'local_x', '', true, 'Checked', (int)$user->id);
        set_user_preference(\local_privacyscanner\acknowledgement::PREFERENCE, '2:' . time(), $user);
        return $user;
    }

    /**
     * Contexts, export and anonymisation.
     */
    public function test_export_and_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->create_data();
        $contextlist = provider::get_contexts_for_userid((int)$user->id);
        $this->assertSame([\context_system::instance()->id], array_values(array_map('intval', $contextlist->get_contextids())));

        $approved = new approved_contextlist($user, 'local_privacyscanner', $contextlist->get_contextids());
        provider::export_user_data($approved);
        $data = writer::with_context(\context_system::instance())->get_data([get_string('pluginname', 'local_privacyscanner')]);
        $this->assertCount(2, $data->scans);

        provider::export_user_preferences((int)$user->id);
        $prefs = writer::with_context(\context_system::instance())->get_user_preferences('local_privacyscanner');
        $this->assertNotEmpty((array)$prefs);

        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists('local_privacyscanner_scan', ['userid' => $user->id]));
        $this->assertFalse($DB->record_exists('local_privacyscanner_rating', ['userid' => $user->id]));
        $this->assertTrue($DB->record_exists('local_privacyscanner_scan', ['userid' => 0]));
        $this->assertFalse($DB->record_exists('user_preferences', ['userid' => $user->id,
            'name' => \local_privacyscanner\acknowledgement::PREFERENCE]));
    }
}
