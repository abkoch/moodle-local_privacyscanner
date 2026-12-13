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
 * Ad hoc task: generate an export in the background (see \local_privacyscanner\export_job).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_adhoc extends \core\task\adhoc_task {
    /**
     * Generate the export.
     */
    public function execute() {
        $id = (int)($this->get_custom_data()->exportid ?? 0);
        $ok = \local_privacyscanner\export_job::process($id);
        mtrace('local_privacyscanner: export ' . $id . ($ok ? ' ready.' : ' not generated.'));
    }
}
