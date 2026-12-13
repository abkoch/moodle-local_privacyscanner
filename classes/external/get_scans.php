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

/**
 * Web service: list stored scans with their key figures.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_scans extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'system or course', VALUE_DEFAULT, 'system'),
            'limit' => new external_value(PARAM_INT, 'Maximum number of scans', VALUE_DEFAULT, 20),
        ]);
    }

    /**
     * List scans.
     *
     * @param string $kind
     * @param int $limit
     * @return array
     */
    public static function execute(string $kind = 'system', int $limit = 20): array {
        $params = self::validate_parameters(self::execute_parameters(), ['kind' => $kind, 'limit' => $limit]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);
        return [
            'queued' => \local_privacyscanner\api::is_queued($params['kind']),
            'scans' => \local_privacyscanner\api::list_scans($params['kind'], min(200, max(1, $params['limit']))),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'queued' => new external_value(PARAM_BOOL, 'A scan of this kind is queued'),
            'scans' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Scan id'),
                'kind' => new external_value(PARAM_ALPHA, 'system or course'),
                'timestarted' => new external_value(PARAM_INT, 'Start time'),
                'timefinished' => new external_value(PARAM_INT, 'End time'),
                'status' => new external_value(PARAM_INT, 'Overall status: 0 unproblematic, 1 potentially critical, 2 critical'),
                'score' => new external_value(PARAM_INT, 'Privacy score 0-100'),
                'risk' => new external_value(PARAM_FLOAT, 'Risk load'),
                'findings' => new external_value(PARAM_INT, 'Number of counting findings'),
                'critical' => new external_value(PARAM_INT, 'Number of critical components or courses'),
                'entries' => new external_value(PARAM_INT, 'Number of scanned components or courses'),
            ])),
        ]);
    }
}
