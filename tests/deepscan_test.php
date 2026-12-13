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
 * Tests of the deep scan. The deep scan must never change the database.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\deepscan
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\deepscan::class)]
final class deepscan_test extends \advanced_testcase {
    /**
     * Configured target hosts; the values themselves are never returned and the own domain lists are skipped.
     */
    public function test_config_targets(): void {
        $this->resetAfterTest();
        set_config('serverurl', 'https://api.vendor-service.com/v2', 'local_x');
        set_config('apihost', 'eu.vendor-service.com', 'local_x');
        set_config('appid', 'some.value.com', 'local_x');
        set_config('secret', 'abc', 'local_x');
        $targets = deepscan::config_targets('local_x');
        $this->assertContains(['serverurl', 'api.vendor-service.com'], $targets);
        $this->assertContains(['apihost', 'eu.vendor-service.com'], $targets);
        $this->assertCount(2, $targets);

        set_config('ignoredomains', 'allowed.example-vendor.com', 'local_privacyscanner');
        $this->assertSame([], deepscan::config_targets('local_privacyscanner'));
    }

    /**
     * The filter sample is built from the media players of the site, without fixed providers.
     */
    public function test_filter_sample(): void {
        $sample = deepscan::filter_sample();
        $this->assertStringContainsString('example.org', $sample);
        $this->assertStringContainsString('$$', $sample);
    }

    /**
     * Deep scan of a filter: the simulation runs, the database is unchanged and the user is restored.
     */
    public function test_run_filter(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        // The simulation needs its own transaction: no outer test transaction.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $usersbefore = $DB->count_records('user');
        $rolesbefore = $DB->count_records('role_assignments');
        $id = deepscan::run('filter_mediaplugin', (int)$USER->id);

        $record = $DB->get_record('local_privacyscanner_deep', ['id' => $id], '*', MUST_EXIST);
        $d = json_decode($record->details, true);
        $this->assertSame((int)$USER->id, (int)$d['riskaccepted']['userid']);
        $this->assertSame('done', $d['simulation']['status'], $d['simulation']['reason']);
        $this->assertCount(count(deepscan::ROLES), $d['simulation']['roles']);
        $this->assertNotEmpty($d['simulation']['dbcheck']);
        $this->assertNotContains(false, $d['simulation']['dbcheck']);
        $this->assertSame($usersbefore, $DB->count_records('user'));
        $this->assertSame($rolesbefore, $DB->count_records('role_assignments'));
        $this->assertFalse($DB->is_transaction_started());
        $this->assertSame(get_admin()->id, $USER->id);
    }

    /**
     * Deep scan of the plugin itself finds nothing.
     */
    public function test_run_self(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $id = deepscan::run('local_privacyscanner', 2);
        $this->assertEquals(0, $DB->get_field('local_privacyscanner_deep', 'findingscount', ['id' => $id]));
    }

    /**
     * Inside an open transaction the simulation is not run: its rollback would also undo foreign changes.
     */
    public function test_skipped_inside_transaction(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $transaction = $DB->start_delegated_transaction();
        $id = deepscan::run('filter_mediaplugin', 2);
        $d = json_decode($DB->get_field('local_privacyscanner_deep', 'details', ['id' => $id]), true);
        $this->assertSame('skipped', $d['simulation']['status']);
        $this->assertSame('transaction', $d['simulation']['reason']);
        $this->assertTrue($DB->is_transaction_started());
        $transaction->allow_commit();
    }

    /**
     * Only the latest deep scans per component are kept.
     */
    public function test_keep(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        for ($i = 0; $i < deepscan::KEEP + 2; $i++) {
            deepscan::run('local_privacyscanner', 2);
        }
        $this->assertSame(deepscan::KEEP, $DB->count_records('local_privacyscanner_deep', ['component' => 'local_privacyscanner']));
    }

    /**
     * Unknown component.
     */
    public function test_unknown_component(): void {
        $this->resetAfterTest();
        $this->expectException(\moodle_exception::class);
        deepscan::run('local_doesnotexist', 2);
    }
}
