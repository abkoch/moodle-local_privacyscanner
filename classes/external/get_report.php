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
 * Web service: generate a report of a stored scan (default: the latest one).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_report extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'system or course', VALUE_DEFAULT, 'system'),
            'scanid' => new external_value(PARAM_INT, 'Scan id, 0 = latest scan', VALUE_DEFAULT, 0),
            'type' => new external_value(PARAM_ALPHA, 'compact, detailed, findings or summary', VALUE_DEFAULT, 'compact'),
            'format' => new external_value(PARAM_ALPHA, 'json, csv, md, html, doc, docx, odt or pdf', VALUE_DEFAULT, 'json'),
            'addonsonly' => new external_value(PARAM_BOOL, 'System scan: only additional plugins', VALUE_DEFAULT, false),
            'activeonly' => new external_value(PARAM_BOOL, 'System scan: only active components', VALUE_DEFAULT, false),
            'visibleonly' => new external_value(PARAM_BOOL, 'Course scan: only visible courses', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Generate the report.
     *
     * @param string $kind
     * @param int $scanid
     * @param string $type
     * @param string $format
     * @param bool $addonsonly
     * @param bool $activeonly
     * @param bool $visibleonly
     * @return array
     */
    public static function execute(
        string $kind = 'system',
        int $scanid = 0,
        string $type = 'compact',
        string $format = 'json',
        bool $addonsonly = false,
        bool $activeonly = false,
        bool $visibleonly = false
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'kind' => $kind, 'scanid' => $scanid, 'type' => $type, 'format' => $format,
            'addonsonly' => $addonsonly, 'activeonly' => $activeonly, 'visibleonly' => $visibleonly,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);
        $result = \local_privacyscanner\api::report($params['kind'], $params['scanid'], $params['type'], $params['format'], [
            'addonsonly' => $params['addonsonly'],
            'activeonly' => $params['activeonly'],
            'visibleonly' => $params['visibleonly'],
        ]);
        // Binary formats are returned base64-encoded.
        $binary = in_array($params['format'], ['pdf', 'docx', 'odt', 'xlsx', 'ods'], true);
        return [
            'scanid' => (int)$result['scanid'],
            'filename' => $result['filename'],
            'mimetype' => $result['mimetype'],
            'encoding' => $binary ? 'base64' : 'none',
            'content' => $binary ? base64_encode($result['content']) : $result['content'],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'scanid' => new external_value(PARAM_INT, 'Scan id of the report'),
            'filename' => new external_value(PARAM_FILE, 'Suggested file name'),
            'mimetype' => new external_value(PARAM_RAW, 'MIME type'),
            'encoding' => new external_value(PARAM_ALPHANUM, 'none or base64'),
            'content' => new external_value(PARAM_RAW, 'Report content'),
        ]);
    }
}
