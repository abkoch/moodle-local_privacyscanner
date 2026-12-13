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
 * CLI: generate a report (optionally after running a new scan), e.g. for automated collection from several sites.
 *
 * Usage: php local/privacyscanner/cli/report.php [--scan] [--kind=system|course] [--scanid=ID]
 *    [--type=compact|detailed|findings|summary]
 *        [--format=json|csv|md|html|doc|docx|odt|pdf|xlsx|ods] [--output=FILE|-] [--addons-only] [--active-only] [--visible-only]
 *        [--fail-on=warning|critical]
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false, 'scan' => false, 'kind' => 'system', 'scanid' => 0, 'type' => 'compact', 'format' => 'json',
        'output' => '-', 'addons-only' => false, 'active-only' => false, 'visible-only' => false, 'fail-on' => '',
    ],
    ['h' => 'help', 's' => 'scan', 'k' => 'kind', 't' => 'type', 'f' => 'format', 'o' => 'output']
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}
if ($options['help']) {
    cli_writeln(get_string('clireporthelp', 'local_privacyscanner'));
    exit(0);
}

$kind = (string)$options['kind'];
try {
    \local_privacyscanner\api::require_kind($kind);
    $scanid = (int)$options['scanid'];
    if ($options['scan']) {
        $scanid = \local_privacyscanner\api::run_scan($kind, 0);
    }
    $result = \local_privacyscanner\api::report($kind, $scanid, (string)$options['type'], (string)$options['format'], [
        'addonsonly' => !empty($options['addons-only']),
        'activeonly' => !empty($options['active-only']),
        'visibleonly' => !empty($options['visible-only']),
    ]);
} catch (\Throwable $e) {
    cli_error($e->getMessage());
}

$output = (string)$options['output'];
if ($output === '-' || $output === '') {
    echo $result['content'];
} else {
    if (is_dir($output)) {
        $output = rtrim($output, '/') . '/' . $result['filename'];
    }
    if (file_put_contents($output, $result['content']) === false) {
        cli_error(get_string('clireport_writeerror', 'local_privacyscanner', $output));
    }
    cli_writeln(get_string('clireport_written', 'local_privacyscanner', (object)['file' => $output,
        'scanid' => $result['scanid']]));
}

// Exit code for monitoring: 2 if the overall status reaches the given threshold, otherwise 0.
$threshold = ['warning' => \local_privacyscanner\status::WARN,
    'critical' => \local_privacyscanner\status::CRIT][$options['fail-on']] ?? null;
if ($threshold !== null) {
    $scans = \local_privacyscanner\api::list_scans($kind, 50);
    foreach ($scans as $scan) {
        if ($scan['id'] === (int)$result['scanid'] && $scan['status'] >= $threshold) {
            exit(2);
        }
    }
}
exit(0);
