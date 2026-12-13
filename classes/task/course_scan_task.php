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

namespace local_privacyscanner\task;

/**
 * Scheduled course-wide scan for external data flows (disabled by default).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_scan_task extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_coursescan', 'local_privacyscanner');
    }

    /**
     * Run the scan.
     */
    public function execute() {
        if (!\local_privacyscanner\license::has_pro()) {
            mtrace('local_privacyscanner: ' . get_string('prorequired', 'local_privacyscanner'));
            return;
        }
        $scanner = new \local_privacyscanner\course_scanner();
        $id = $scanner->run(null, 0);
        mtrace('local_privacyscanner: course scan ' . $id . ' finished.');
    }
}
