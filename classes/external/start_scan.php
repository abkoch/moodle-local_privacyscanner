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
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Web service: queue a scan (runs with the next cron run as ad hoc task).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_scan extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'system or course', VALUE_DEFAULT, 'system'),
        ]);
    }

    /**
     * Queue the scan.
     *
     * @param string $kind
     * @return array
     */
    public static function execute(string $kind = 'system'): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['kind' => $kind]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);
        $already = \local_privacyscanner\api::is_queued($params['kind']);
        if (!$already) {
            \local_privacyscanner\api::queue_scan($params['kind'], (int)$USER->id);
        }
        return [
            'queued' => true,
            'alreadyqueued' => $already,
            'latestscanid' => \local_privacyscanner\api::latest_scan($params['kind']),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'queued' => new external_value(PARAM_BOOL, 'The scan is queued'),
            'alreadyqueued' => new external_value(PARAM_BOOL, 'A scan of this kind was already queued'),
            'latestscanid' => new external_value(PARAM_INT, 'Id of the latest finished scan before this request (0 = none)'),
        ]);
    }
}
