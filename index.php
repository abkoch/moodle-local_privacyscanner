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
 * Privacy scanner: system scan, course scan and scan history.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$tab = optional_param('tab', 'system', PARAM_ALPHA);
$scanid = optional_param('scanid', 0, PARAM_INT);
$cscanid = optional_param('cscanid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$kind = optional_param('kind', 'system', PARAM_ALPHA);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
if (!in_array($tab, ['system', 'course', 'history', 'faq', 'feedback', 'settings'], true)) {
    $tab = 'system';
}
$kind = $kind === 'course' ? 'course' : 'system';

admin_externalpage_setup('local_privacyscanner', '', ['tab' => $tab]);
$context = context_system::instance();
require_capability('local/privacyscanner:manage', $context);
\local_privacyscanner\acknowledgement::require_acknowledged(new moodle_url('/local/privacyscanner/index.php', ['tab' => $tab]));

$PAGE->set_url(new moodle_url('/local/privacyscanner/index.php', ['tab' => $tab]));
$PAGE->set_title(get_string('pluginname', 'local_privacyscanner'));
$PAGE->set_heading(get_string('pluginname', 'local_privacyscanner'));

$scantable = $kind === 'course' ? 'local_privacyscanner_cscan' : 'local_privacyscanner_scan';

// Delete a scan.
if ($action === 'delete' && $scanid) {
    require_sesskey();
    if ($confirm) {
        if ($kind === 'course') {
            \local_privacyscanner\course_scanner::delete_scan($scanid);
        } else {
            \local_privacyscanner\scanner::delete_scan($scanid);
        }
        redirect(
            new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history']),
            get_string('scandeleted', 'local_privacyscanner'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    $scan = $DB->get_record($scantable, ['id' => $scanid], '*', MUST_EXIST);
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('confirmdelete', 'local_privacyscanner', userdate($scan->timestarted)),
        new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history', 'action' => 'delete', 'kind' => $kind,
            'scanid' => $scanid, 'confirm' => 1, 'sesskey' => sesskey()]),
        new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history'])
    );
    echo $OUTPUT->footer();
    die();
}

// Delete an own export.
if ($action === 'deleteexport') {
    require_sesskey();
    $exportid = required_param('exportid', PARAM_INT);
    if ($DB->record_exists('local_privacyscanner_export', ['id' => $exportid, 'userid' => $USER->id])) {
        \local_privacyscanner\export_job::delete($exportid);
    }
    redirect(new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history'], 'local-privacyscanner-exports'));
}

// Feedback of testers: settings, verdicts and the file (downloaded by the administrator, never sent by the plugin).
if ($tab === 'feedback' && $action === 'fbsave') {
    require_sesskey();
    set_config('feedbackmode', optional_param('feedbackmode', 0, PARAM_BOOL) ? 1 : 0, 'local_privacyscanner');
    \local_privacyscanner\feedback::set_context(
        optional_param('country', '', PARAM_ALPHA),
        optional_param('orgtype', '', PARAM_ALPHA),
        optional_param('hosting', '', PARAM_ALPHA)
    );
    foreach (\local_privacyscanner\feedback::AREAS as $area) {
        $verdict = optional_param($area . 'verdict', '', PARAM_ALPHA);
        $expected = optional_param($area . 'expected', '', PARAM_RAW_TRIMMED);
        $comment = optional_param($area . 'comment', '', PARAM_TEXT);
        if ($verdict !== '' && in_array($verdict, \local_privacyscanner\feedback::VERDICTS, true)) {
            \local_privacyscanner\feedback::set(
                'overall',
                $area,
                '',
                $verdict,
                $comment,
                is_numeric($expected) ? (int)$expected : null,
                (int)$USER->id
            );
        }
    }
    redirect(
        new moodle_url('/local/privacyscanner/index.php', ['tab' => 'feedback']),
        get_string('changessaved'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}
if ($tab === 'feedback' && $action === 'fbdownload') {
    require_sesskey();
    send_file(
        \local_privacyscanner\feedback::file(),
        \local_privacyscanner\feedback::filename(),
        0,
        0,
        true,
        true,
        'application/gzip'
    );
}

// Settings (last tab): the hidden admin settings page local_privacyscanner_settings is rendered and saved here.
$settingspage = null;
if ($tab === 'settings') {
    require_capability('moodle/site:config', $context);
    $adminroot = admin_get_root(false, true);
    $data = data_submitted();
    if ($data && confirm_sesskey() && ($data->action ?? '') === 'save-settings') {
        admin_write_settings($data);
        if (empty($adminroot->errors)) {
            redirect(
                new moodle_url('/local/privacyscanner/index.php', ['tab' => 'settings']),
                get_string('changessaved'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    }
    $settingspage = $adminroot->locate('local_privacyscanner_settings', true);
}

/** @var \local_privacyscanner\output\renderer $output */
$output = $PAGE->get_renderer('local_privacyscanner');
$latestid = (int)$DB->get_field_sql('SELECT MAX(id) FROM {local_privacyscanner_scan} WHERE timefinished > 0');
$latestcid = (int)$DB->get_field_sql('SELECT MAX(id) FROM {local_privacyscanner_cscan} WHERE timefinished > 0');

echo $OUTPUT->header();
echo $output->tabs($tab);

if ($tab === 'settings') {
    if (!empty($adminroot->errors)) {
        echo $OUTPUT->notification(get_string('errorwithsettings', 'admin'), \core\output\notification::NOTIFY_ERROR);
    }
    echo $OUTPUT->render_from_template('core_admin/settings', [
        'actionurl' => (new moodle_url('/local/privacyscanner/index.php'))->out(false),
        'params' => [['name' => 'tab', 'value' => 'settings']],
        'sesskey' => sesskey(),
        'return' => '',
        'title' => null,
        'settings' => $settingspage->output_html(),
        'showsave' => true,
    ]);
} else if ($tab === 'faq') {
    echo $output->faq_page();
} else if ($tab === 'feedback') {
    echo $output->feedback_page(
        $latestid ? $DB->get_record('local_privacyscanner_scan', ['id' => $latestid]) : null,
        $latestcid && \local_privacyscanner\license::has_pro() ?
            $DB->get_record('local_privacyscanner_cscan', ['id' => $latestcid]) : null
    );
} else if ($tab === 'history') {
    $scans = $DB->get_records(
        'local_privacyscanner_scan',
        null,
        'timestarted DESC, id DESC',
        'id, userid, timestarted, timefinished, privacystatus, flowstatus, overallstatus, componentcount, moodlerelease, summary'
    );
    $cscans = $DB->get_records(
        'local_privacyscanner_cscan',
        null,
        'timestarted DESC, id DESC',
        'id, userid, timestarted, timefinished, flowstatus, coursecount, summary'
    );
    $exports = \local_privacyscanner\export_job::list_for_user((int)$USER->id);
    $started = optional_param('exportstarted', 0, PARAM_INT);
    if ($started && isset($exports[$started])) {
        $job = $exports[$started];
        echo $OUTPUT->notification(get_string('export_started', 'local_privacyscanner', (object)[
            'type' => get_string('type_' . $job->type, 'local_privacyscanner'),
            'format' => get_string('format_' . $job->format, 'local_privacyscanner'),
            'days' => \local_privacyscanner\export_job::DAYS,
        ]), \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $output->history_page($scans, $cscans, $scanid ?: $latestid, $cscanid ?: $latestcid, $exports, $started);
} else if ($tab === 'course') {
    $id = $scanid ?: $latestcid;
    $scan = $id ? $DB->get_record('local_privacyscanner_cscan', ['id' => $id]) : null;
    $results = [];
    if ($scan) {
        $results = $DB->get_records(
            'local_privacyscanner_cresult',
            ['scanid' => $scan->id],
            'coursename ASC',
            'id, scanid, courseid, coursename AS fullname, shortname, categoryid, categoryname, visible, startdate, ' .
            'participants, persons, ' .
            'activities, embeds, domaincount, lticount, privacystatus, flowstatus, findingscount, risk, score'
        );
    }
    echo $output->course_page($scan ?: null, $results, !$scan || (int)$scan->id === $latestcid, $latestcid);
} else {
    $id = $scanid ?: $latestid;
    $scan = $id ? $DB->get_record('local_privacyscanner_scan', ['id' => $id]) : null;
    $results = [];
    if ($scan) {
        $results = $DB->get_records(
            'local_privacyscanner_result',
            ['scanid' => $scan->id],
            'component ASC',
            'id, scanid, component, plugintype, displayname, source, enabled, versiondisk, pluginrelease, path, ' .
            'privacystatus, flowstatus, privacyapi, personaltables, domaincount, findingscount, risk, reach, score'
        );
    }
    echo $output->system_page($scan ?: null, $results, !$scan || (int)$scan->id === $latestid, $latestid);
}

echo $OUTPUT->footer();
