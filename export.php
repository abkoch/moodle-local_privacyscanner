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
 * Export a system or course scan report.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$kind = optional_param('kind', 'system', PARAM_ALPHA);
$scanid = required_param('scanid', PARAM_INT);
$format = required_param('format', PARAM_ALPHA);
$type = optional_param('type', 'compact', PARAM_ALPHA);
$resultid = optional_param('resultid', 0, PARAM_INT);
$addonsonly = optional_param('addonsonly', 0, PARAM_BOOL);
$activeonly = optional_param('activeonly', 0, PARAM_BOOL);
$visibleonly = optional_param('visibleonly', 0, PARAM_BOOL);

require_login();
$context = context_system::instance();
require_capability('local/privacyscanner:manage', $context);
\local_privacyscanner\acknowledgement::require_acknowledged(new moodle_url(
    '/local/privacyscanner/index.php',
    ['tab' => 'history']
));
require_sesskey();

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/privacyscanner/export.php', ['scanid' => $scanid, 'format' => $format, 'kind' => $kind]));

if (!array_key_exists($format, \local_privacyscanner\exporter::FORMATS)) {
    throw new moodle_exception('invalidformat', 'local_privacyscanner');
}

if ($kind === 'course') {
    \local_privacyscanner\license::require_pro();
}

if (!$resultid) {
    // Complete reports are generated in the background: large platforms would exceed the time limits of PHP,
    // the web server or a proxy ("504 Gateway Time-out").
    $options = $kind === 'course' ? ['visibleonly' => $visibleonly] : ['addonsonly' => $addonsonly, 'activeonly' => $activeonly];
    $id = \local_privacyscanner\export_job::create($kind, $scanid, $type, $format, $options, (int)$USER->id);
    $return = new moodle_url(
        '/local/privacyscanner/index.php',
        ['tab' => 'history', 'exportstarted' => $id],
        'local-privacyscanner-exports'
    );
    if (function_exists('fastcgi_finish_request')) {
        // Send the answer now and generate the file in this request; the ad hoc task is the fallback.
        \core\session\manager::write_close();
        ignore_user_abort(true);
        header('Location: ' . $return->out(false), true, 303);
        fastcgi_finish_request();
        \local_privacyscanner\export_job::process($id);
        exit;
    }
    redirect($return);
}

if ($kind === 'course') {
    $report = \local_privacyscanner\course_report::load($scanid, $type, [
        'resultid' => $resultid,
        'visibleonly' => $visibleonly,
    ]);
} else {
    $report = \local_privacyscanner\report::load($scanid, $type, [
        'resultid' => $resultid,
        'addonsonly' => $addonsonly,
        'activeonly' => $activeonly,
    ]);
}
\local_privacyscanner\exporter::send($report, $format);
