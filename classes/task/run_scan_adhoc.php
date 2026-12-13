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
 * Ad hoc task: privacy scan requested via the web service API (local_privacyscanner_start_scan).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_scan_adhoc extends \core\task\adhoc_task {
    /**
     * Run the scan.
     */
    public function execute() {
        $kind = (string)($this->get_custom_data()->kind ?? 'system');
        if ($kind === 'course' && !\local_privacyscanner\license::has_pro()) {
            mtrace('local_privacyscanner: course-wide scan skipped, no valid PRO licence.');
            return;
        }
        $id = \local_privacyscanner\api::run_scan($kind, (int)$this->get_userid());
        mtrace('local_privacyscanner: ' . $kind . ' scan ' . $id . ' finished.');
    }
}
