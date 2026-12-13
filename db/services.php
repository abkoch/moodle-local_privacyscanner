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
 * Web service functions of local_privacyscanner.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_privacyscanner_set_override' => [
        'classname' => 'local_privacyscanner\external\set_override',
        'description' => 'Set the manual rating and comment of a scan entry or finding.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/privacyscanner:manage',
    ],
    'local_privacyscanner_set_feedback' => [
        'classname' => 'local_privacyscanner\external\set_feedback',
        'description' => 'Store the feedback of a tester on a finding (correct, too strict, too mild).',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/privacyscanner:manage',
    ],
    'local_privacyscanner_get_exports' => [
        'classname' => 'local_privacyscanner\external\get_exports',
        'description' => 'Status of the exports of the current user that are generated in the background.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/privacyscanner:manage',
    ],
    'local_privacyscanner_get_scans' => [
        'classname' => 'local_privacyscanner\external\get_scans',
        'description' => 'List stored privacy scans with their key figures.',
        'type' => 'read',
        'capabilities' => 'local/privacyscanner:manage',
    ],
    'local_privacyscanner_start_scan' => [
        'classname' => 'local_privacyscanner\external\start_scan',
        'description' => 'Queue a privacy scan; it runs with the next cron run.',
        'type' => 'write',
        'capabilities' => 'local/privacyscanner:manage',
    ],
    'local_privacyscanner_get_report' => [
        'classname' => 'local_privacyscanner\external\get_report',
        'description' => 'Generate a report (JSON, CSV, Markdown, HTML, DOC, DOCX, ODT or PDF) of a stored privacy scan.',
        'type' => 'read',
        'capabilities' => 'local/privacyscanner:manage',
    ],
];

$services = [
    'Privacy Scanner API' => [
        'functions' => ['local_privacyscanner_get_scans', 'local_privacyscanner_start_scan', 'local_privacyscanner_get_report'],
        'shortname' => 'local_privacyscanner_api',
        'restrictedusers' => 1,
        'enabled' => 0,
        'downloadfiles' => 0,
        'uploadfiles' => 0,
    ],
];
