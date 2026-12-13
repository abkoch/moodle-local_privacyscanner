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
 * CLI: run a privacy scan.
 *
 * Usage: php local/privacyscanner/cli/scan.php [--kind=system|course|all] [--deep=component --accept-risk] [--quiet]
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
    ['help' => false, 'quiet' => false, 'kind' => 'system', 'deep' => '', 'accept-risk' => false],
    ['h' => 'help', 'q' => 'quiet', 'k' => 'kind', 'd' => 'deep']
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}

if ($options['help'] || !in_array($options['kind'], ['system', 'course', 'all'], true)) {
    cli_writeln(get_string('clihelp', 'local_privacyscanner'));
    exit(0);
}

if ($options['deep'] !== '') {
    // Deep scan of a single component (PRO).
    if (!\local_privacyscanner\license::has_pro()) {
        cli_error(get_string('prorequired', 'local_privacyscanner') . ' ' . \local_privacyscanner\license::status_text());
    }
    if (empty($options['accept-risk'])) {
        cli_error(get_string('deep_acceptrisk_cli', 'local_privacyscanner'));
    }
    $start = microtime(true);
    $id = \local_privacyscanner\deepscan::run(clean_param($options['deep'], PARAM_COMPONENT), 0);
    $deep = $DB->get_record('local_privacyscanner_deep', ['id' => $id]);
    cli_writeln(get_string('cliresult_deep', 'local_privacyscanner', (object)[
        'component' => $deep->component,
        'seconds' => round(microtime(true) - $start, 1),
        'count' => $deep->findingscount,
    ]));
    exit(0);
}

$quiet = $options['quiet'];
$progress = function (int $done, int $total, string $step) use ($quiet) {
    if (!$quiet) {
        cli_writeln(sprintf('[%4d/%4d] %s', $done, $total, $step));
    }
};

if ($options['kind'] !== 'course') {
    $start = microtime(true);
    $scanid = (new \local_privacyscanner\scanner())->run($progress, 0);
    $scan = $DB->get_record('local_privacyscanner_scan', ['id' => $scanid]);
    cli_writeln(get_string('cliresult_system', 'local_privacyscanner', (object)[
        'id' => $scanid,
        'seconds' => round(microtime(true) - $start, 1),
        'privacy' => \local_privacyscanner\status::privacy_label((int)\local_privacyscanner\summary::live($scan)['privacy']),
        'flow' => \local_privacyscanner\status::flow_label((int)\local_privacyscanner\summary::live($scan)['flow']),
    ]));
}
if ($options['kind'] === 'course' && !\local_privacyscanner\license::has_pro()) {
    // Only the course scan was requested: end with an error code so that automation notices it.
    cli_error(get_string('prorequired', 'local_privacyscanner') . ' ' . \local_privacyscanner\license::status_text());
} else if ($options['kind'] !== 'system' && !\local_privacyscanner\license::has_pro()) {
    cli_writeln(get_string('prorequired', 'local_privacyscanner') . ' ' . \local_privacyscanner\license::status_text());
} else if ($options['kind'] !== 'system') {
    $start = microtime(true);
    $scanid = (new \local_privacyscanner\course_scanner())->run($progress, 0);
    $scan = $DB->get_record('local_privacyscanner_cscan', ['id' => $scanid]);
    cli_writeln(get_string('cliresult_course', 'local_privacyscanner', (object)[
        'id' => $scanid,
        'seconds' => round(microtime(true) - $start, 1),
        'count' => $scan->coursecount,
        'flow' => get_string('cstatus_' . (int)\local_privacyscanner\course_summary::live($scan)['flow'], 'local_privacyscanner'),
    ]));
}
exit(0);
