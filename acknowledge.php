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
 * Notice on the nature of the results that every user has to acknowledge before the first use.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$returnurl = optional_param('returnurl', '/local/privacyscanner/index.php', PARAM_LOCALURL);

admin_externalpage_setup('local_privacyscanner', '', null, new moodle_url('/local/privacyscanner/acknowledge.php'));
require_capability('local/privacyscanner:manage', context_system::instance());

$url = new moodle_url('/local/privacyscanner/acknowledge.php', ['returnurl' => $returnurl]);
$PAGE->set_url($url);
$PAGE->set_title(get_string('ack_title', 'local_privacyscanner'));
$PAGE->set_heading(get_string('pluginname', 'local_privacyscanner'));

if (optional_param('acknowledge', 0, PARAM_BOOL) && confirm_sesskey()) {
    if (optional_param('confirm', 0, PARAM_BOOL)) {
        \local_privacyscanner\acknowledgement::acknowledge();
        redirect(new moodle_url($returnurl));
    }
    redirect($url, get_string('ack_required', 'local_privacyscanner'), null, \core\output\notification::NOTIFY_ERROR);
}

/** @var \local_privacyscanner\output\renderer $output */
$output = $PAGE->get_renderer('local_privacyscanner');
echo $OUTPUT->header();
echo $output->acknowledgement_page($url, \local_privacyscanner\acknowledgement::time());
echo $OUTPUT->footer();
