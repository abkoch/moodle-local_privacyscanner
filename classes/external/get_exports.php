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

namespace local_privacyscanner\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_privacyscanner\export_job;

/**
 * Web service (AJAX): status of the current user's exports, so that the list updates without reloading the page.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_exports extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'ids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Export id'),
                'Exports to check (empty: all own exports)',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Status of the exports (only those of the current user).
     *
     * @param array $ids
     * @return array
     */
    public static function execute(array $ids = []): array {
        global $DB, $USER;
        ['ids' => $ids] = self::validate_parameters(self::execute_parameters(), ['ids' => $ids]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);
        $out = [];
        foreach (export_job::list_for_user((int)$USER->id) as $job) {
            if ($ids && !in_array((int)$job->id, $ids, true)) {
                continue;
            }
            $status = (int)$job->status;
            $out[] = [
                'id' => (int)$job->id,
                'status' => $status,
                'statuslabel' => get_string('export_status_' . $status, 'local_privacyscanner'),
                'error' => (string)($job->error ?? ''),
                'url' => $status === export_job::DONE ? export_job::url($job)->out(false) : '',
                'filename' => (string)($job->filename ?? ''),
                'waiting' => $status === export_job::QUEUED ? max(0, time() - (int)$job->timecreated) : 0,
            ];
        }
        return ['exports' => $out];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'exports' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Export id'),
                'status' => new external_value(PARAM_INT, '0 waiting, 1 being generated, 2 ready, 3 failed'),
                'statuslabel' => new external_value(PARAM_TEXT, 'Status as text'),
                'error' => new external_value(PARAM_TEXT, 'Error message'),
                'url' => new external_value(PARAM_URL, 'Download address (ready exports)'),
                'filename' => new external_value(PARAM_FILE, 'File name'),
                'waiting' => new external_value(PARAM_INT, 'Seconds waiting for the cron job'),
            ])),
        ]);
    }
}
