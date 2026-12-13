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
use local_privacyscanner\feedback;

/**
 * Store the feedback of a tester on a finding: correct, too strict or too mild.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_feedback extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'system or course'),
            'item' => new external_value(PARAM_RAW_TRIMMED, 'Component name or course id'),
            'fkey' => new external_value(PARAM_RAW_TRIMMED, 'Finding key'),
            'verdict' => new external_value(PARAM_ALPHA, 'ok, strict, mild or empty to remove'),
            'comment' => new external_value(PARAM_TEXT, 'Reason (optional)', VALUE_DEFAULT, null, NULL_ALLOWED),
        ]);
    }

    /**
     * Store the feedback.
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @param string $verdict
     * @param string|null $comment
     * @return array
     */
    public static function execute(string $kind, string $item, string $fkey, string $verdict, ?string $comment = null): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'kind' => $kind,
            'item' => $item,
            'fkey' => $fkey,
            'verdict' => $verdict,
            'comment' => $comment,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);

        if (!in_array($params['kind'], ['system', 'course'], true)) {
            throw new \invalid_parameter_exception('kind');
        }
        $itemregex = $params['kind'] === 'course' ? '/^\d+$/' : '/^[a-z][a-z0-9_]*$/';
        if (!preg_match($itemregex, $params['item']) || strlen($params['item']) > 100) {
            throw new \invalid_parameter_exception('item');
        }
        if (!preg_match('/^[a-z0-9_]{1,60}:[0-9a-f]{12}$/', $params['fkey'])) {
            throw new \invalid_parameter_exception('fkey');
        }
        if ($params['verdict'] !== '' && !in_array($params['verdict'], feedback::VERDICTS, true)) {
            throw new \invalid_parameter_exception('verdict');
        }
        feedback::set(
            $params['kind'],
            $params['item'],
            $params['fkey'],
            $params['verdict'],
            $params['comment'],
            null,
            (int)$USER->id
        );
        $r = feedback::get($params['kind'], $params['item'], $params['fkey']);
        return [
            'verdict' => $r->verdict ?? '',
            'comment' => (string)($r->comment ?? ''),
            'total' => feedback::counts()['total'],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'verdict' => new external_value(PARAM_ALPHA, 'Stored verdict, empty if removed'),
            'comment' => new external_value(PARAM_TEXT, 'Stored reason'),
            'total' => new external_value(PARAM_INT, 'Number of rated findings'),
        ]);
    }
}
