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
 * Library callbacks.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Serve exported reports (only to the person who requested them).
 *
 * @param stdClass $course
 * @param stdClass|null $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool
 */
function local_privacyscanner_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    if ($context->contextlevel !== CONTEXT_SYSTEM || $filearea !== \local_privacyscanner\export_job::FILEAREA) {
        return false;
    }
    require_login();
    require_capability('local/privacyscanner:manage', $context);
    $id = (int)array_shift($args);
    $job = $DB->get_record('local_privacyscanner_export', ['id' => $id, 'userid' => $USER->id]);
    if (!$job || (int)$job->status !== \local_privacyscanner\export_job::DONE) {
        return false;
    }
    $filename = array_pop($args);
    $file = get_file_storage()->get_file($context->id, 'local_privacyscanner', $filearea, $id, '/', $filename);
    if (!$file) {
        return false;
    }
    send_stored_file($file, 0, 0, true, $options);
}
