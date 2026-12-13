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
 * Runs a system or course scan with a progress bar.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_OUTPUT_BUFFERING', true);

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$kind = optional_param('kind', 'system', PARAM_ALPHA);
$kind = $kind === 'course' ? 'course' : 'system';

admin_externalpage_setup('local_privacyscanner', '', null, new moodle_url('/local/privacyscanner/scan.php'));
require_capability('local/privacyscanner:manage', context_system::instance());
\local_privacyscanner\acknowledgement::require_acknowledged(new moodle_url('/local/privacyscanner/index.php'));

if (!data_submitted() || !confirm_sesskey()) {
    redirect(new moodle_url('/local/privacyscanner/index.php', ['tab' => $kind]));
}

$title = get_string($kind === 'course' ? 'scanningcourses' : 'scanning', 'local_privacyscanner');
$PAGE->set_title($title);
echo $OUTPUT->header();
echo $OUTPUT->heading($title, 3);
echo html_writer::tag('p', get_string('scanning_desc', 'local_privacyscanner'), ['class' => 'text-muted']);

$progress = new \core\output\progress_bar('local_privacyscanner_scanprogress', 500, true);
$callback = function (int $done, int $total, string $step) use ($progress) {
    if ($done === $total || $done % 5 === 0 || $total < 50) {
        $progress->update($done, $total, get_string(
            'scanprogress',
            'local_privacyscanner',
            (object)['done' => $done, 'total' => $total, 'component' => $step]
        ));
    }
};

if ($kind === 'course') {
    \local_privacyscanner\license::require_pro();
}

if ($kind === 'course') {
    $scanid = (new \local_privacyscanner\course_scanner())->run($callback, (int)$USER->id);
    $scan = $DB->get_record('local_privacyscanner_cscan', ['id' => $scanid]);
    $message = get_string('cscancomplete', 'local_privacyscanner', (object)[
        'count' => $scan->coursecount,
        'status' => get_string('cstatus_' . (int)\local_privacyscanner\course_summary::live($scan)['flow'], 'local_privacyscanner'),
    ]);
} else {
    $scanid = (new \local_privacyscanner\scanner())->run($callback, (int)$USER->id);
    $scan = $DB->get_record('local_privacyscanner_scan', ['id' => $scanid]);
    $message = get_string('scancomplete', 'local_privacyscanner', (object)[
        'count' => $scan->componentcount,
        'status' => \local_privacyscanner\status::overall_label((int)\local_privacyscanner\summary::live($scan)['overall']),
    ]);
}

echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_SUCCESS);
echo $OUTPUT->continue_button(new moodle_url('/local/privacyscanner/index.php', ['tab' => $kind, 'scanid' => $scanid]));
echo $OUTPUT->footer();
