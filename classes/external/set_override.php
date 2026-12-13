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
use local_privacyscanner\license;
use local_privacyscanner\overrides;

/**
 * Web service: set the manual rating ("unproblematic") and the comment of an entry or finding.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_override extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'system or course'),
            'item' => new external_value(PARAM_RAW_TRIMMED, 'Component name or course id'),
            'fkey' => new external_value(PARAM_RAW_TRIMMED, 'Finding key, empty for the whole entry', VALUE_DEFAULT, ''),
            'accepted' => new external_value(PARAM_BOOL, 'Rated as unproblematic'),
            'comment' => new external_value(PARAM_TEXT, 'Comment', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Store the override.
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @param bool $accepted
     * @param string $comment
     * @return array
     */
    public static function execute(string $kind, string $item, string $fkey, bool $accepted, string $comment): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'kind' => $kind,
            'item' => $item,
            'fkey' => $fkey,
            'accepted' => $accepted,
            'comment' => $comment,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/privacyscanner:manage', $context);

        if (!in_array($params['kind'], overrides::KINDS, true)) {
            throw new \invalid_parameter_exception('kind');
        }
        $itemregex = $params['kind'] === 'course' ? '/^\d+$/' : '/^[a-z][a-z0-9_]*$/';
        if (!preg_match($itemregex, $params['item']) || strlen($params['item']) > 100) {
            throw new \invalid_parameter_exception('item');
        }
        if ($params['fkey'] !== '' && !preg_match('/^[a-z0-9_]{1,60}:[0-9a-f]{12}$/', $params['fkey'])) {
            throw new \invalid_parameter_exception('fkey');
        }
        if ($params['kind'] === 'course') {
            license::require_pro();
        }
        $comment = \core_text::substr($params['comment'], 0, 2000);
        overrides::set($params['kind'], $params['item'], $params['fkey'], $params['accepted'], $comment, (int)$USER->id);
        return [
            'accepted' => $params['accepted'],
            'comment' => $comment,
            'hascomment' => overrides::has_comment($params['kind'], $params['item']),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'accepted' => new external_value(PARAM_BOOL, 'Rated as unproblematic'),
            'comment' => new external_value(PARAM_TEXT, 'Stored comment'),
            'hascomment' => new external_value(PARAM_BOOL, 'Whether the entry or any of its findings has a comment'),
        ]);
    }
}
