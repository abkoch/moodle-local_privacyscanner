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

/**
 * Start the deep scan of one component (PRO).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = required_param('id', PARAM_INT);
$returnurl = new moodle_url('/local/privacyscanner/component.php', ['id' => $id, 'view' => 'deep']);

admin_externalpage_setup('local_privacyscanner', '', null, $returnurl);
require_capability('local/privacyscanner:manage', context_system::instance());
\local_privacyscanner\acknowledgement::require_acknowledged($returnurl);
require_sesskey();
\local_privacyscanner\license::require_pro();
if (!optional_param('acceptrisk', 0, PARAM_BOOL)) {
    // The remaining risks have to be accepted explicitly before every deep scan.
    redirect(
        $returnurl,
        get_string('deep_acceptrisk_required', 'local_privacyscanner'),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

$result = $DB->get_record('local_privacyscanner_result', ['id' => $id], 'id, component', MUST_EXIST);
\local_privacyscanner\deepscan::run($result->component, (int)$USER->id);
redirect(
    new moodle_url($returnurl, [], 'local-privacyscanner-deepscan'),
    get_string('deep_done', 'local_privacyscanner'),
    null,
    \core\output\notification::NOTIFY_SUCCESS
);
