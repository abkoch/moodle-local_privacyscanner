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
 * Detailed scan report for one course.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = required_param('id', PARAM_INT);
$view = optional_param('view', 'overview', PARAM_ALPHA);

admin_externalpage_setup('local_privacyscanner', '', null, new moodle_url('/local/privacyscanner/course.php', ['id' => $id,
    'view' => $view]));
require_capability('local/privacyscanner:manage', context_system::instance());
\local_privacyscanner\acknowledgement::require_acknowledged(new moodle_url('/local/privacyscanner/course.php', ['id' => $id,
    'view' => $view]));
\local_privacyscanner\license::require_pro();

$result = $DB->get_record('local_privacyscanner_cresult', ['id' => $id], 'id, scanid, courseid', MUST_EXIST);
$report = \local_privacyscanner\course_report::load((int)$result->scanid, 'detailed', ['resultid' => $id]);

$history = $DB->get_records_sql(
    'SELECT r.id, r.flowstatus, r.domaincount, r.findingscount, r.score, s.timestarted
       FROM {local_privacyscanner_cresult} r
       JOIN {local_privacyscanner_cscan} s ON s.id = r.scanid
      WHERE r.courseid = :courseid
   ORDER BY s.timestarted DESC',
    ['courseid' => $result->courseid],
    0,
    20
);

$title = get_string('coursereport', 'local_privacyscanner', format_string($report->results[0]->fullname));
$PAGE->set_title($title);
$PAGE->set_heading(get_string('pluginname', 'local_privacyscanner'));
$PAGE->navbar->add($title);

/** @var \local_privacyscanner\output\renderer $output */
$output = $PAGE->get_renderer('local_privacyscanner');
echo $OUTPUT->header();
echo $output->course_detail_page($report, $history, $view);
echo $OUTPUT->footer();
