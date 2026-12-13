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

namespace local_privacyscanner;

/**
 * Programming interface for automation, used by the command line scripts and the web service functions.
 *
 * Typical use for an institution with several Moodle sites: every site runs a scan and writes a JSON report
 * (schema "local_privacyscanner_report"), either via cron/CLI (cli/report.php --scan) or on request via the web service
 * (local_privacyscanner_start_scan, local_privacyscanner_get_scans, local_privacyscanner_get_report). A central script collects
 *    the reports.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api {
    /** @var string[] Scan kinds. */
    public const KINDS = ['system', 'course'];

    /**
     * Check a scan kind and the licence it requires.
     *
     * @param string $kind
     */
    public static function require_kind(string $kind): void {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \invalid_parameter_exception('kind must be system or course');
        }
        if ($kind === 'course') {
            license::require_pro();
        }
    }

    /**
     * Run a scan now (synchronously).
     *
     * @param string $kind system|course
     * @param int $userid
     * @param callable|null $progress
     * @return int Scan id.
     */
    public static function run_scan(string $kind, int $userid = 0, ?callable $progress = null): int {
        self::require_kind($kind);
        return $kind === 'course' ? (new course_scanner())->run($progress, $userid) :
            (new scanner())->run($progress, $userid);
    }

    /**
     * Queue a scan as ad hoc task (runs with the next cron run). An identical queued task is not added twice.
     *
     * @param string $kind
     * @param int $userid
     */
    public static function queue_scan(string $kind, int $userid = 0): void {
        self::require_kind($kind);
        $task = new task\run_scan_adhoc();
        $task->set_custom_data(['kind' => $kind]);
        $task->set_userid($userid ?: get_admin()->id);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Is a scan of this kind queued but not yet run?
     *
     * @param string $kind
     * @return bool
     */
    public static function is_queued(string $kind): bool {
        foreach (\core\task\manager::get_adhoc_tasks('\\local_privacyscanner\\task\\run_scan_adhoc') as $task) {
            if (($task->get_custom_data()->kind ?? '') === $kind) {
                return true;
            }
        }
        return false;
    }

    /**
     * Id of the latest finished scan, 0 if none.
     *
     * @param string $kind
     * @return int
     */
    public static function latest_scan(string $kind): int {
        global $DB;
        $table = $kind === 'course' ? 'local_privacyscanner_cscan' : 'local_privacyscanner_scan';
        return (int)$DB->get_field_sql("SELECT MAX(id) FROM {{$table}} WHERE timefinished > 0");
    }

    /**
     * Stored scans with their key figures, newest first.
     *
     * @param string $kind
     * @param int $limit
     * @return array of arrays
     */
    public static function list_scans(string $kind, int $limit = 20): array {
        global $DB;
        self::require_kind($kind);
        $table = $kind === 'course' ? 'local_privacyscanner_cscan' : 'local_privacyscanner_scan';
        $out = [];
        foreach ($DB->get_records_select($table, 'timefinished > 0', [], 'id DESC', '*', 0, max(1, $limit)) as $scan) {
            $sum = $kind === 'course' ? course_summary::live($scan) : summary::live($scan);
            $rated = $kind === 'course' ? $sum['visible'] : $sum['active'];
            $out[] = [
                'id' => (int)$scan->id,
                'kind' => $kind,
                'timestarted' => (int)$scan->timestarted,
                'timefinished' => (int)$scan->timefinished,
                'status' => (int)($kind === 'course' ? $sum['flow'] : $sum['overall']),
                'score' => (int)$sum['score'],
                'risk' => (float)$rated['risk'],
                'findings' => (int)$rated['findings'],
                'critical' => count($sum['critical']),
                'entries' => (int)$sum['all']['count'],
            ];
        }
        return $out;
    }

    /**
     * Generate a report.
     *
     * @param string $kind system|course
     * @param int $scanid 0 = latest scan
     * @param string $type compact|detailed|findings|summary
     * @param string $format One of exporter::APIFORMATS.
     * @param array $options addonsonly, activeonly (system), visibleonly (course)
     * @return array ['scanid', 'filename', 'mimetype', 'content']
     */
    public static function report(
        string $kind,
        int $scanid = 0,
        string $type = 'compact',
        string $format = 'json',
        array $options = []
    ): array {
        self::require_kind($kind);
        if (!in_array($type, report_base::TYPES, true)) {
            throw new \invalid_parameter_exception('type must be one of ' . implode(', ', report_base::TYPES));
        }
        if (!in_array($format, exporter::APIFORMATS, true)) {
            throw new \invalid_parameter_exception('format must be one of ' . implode(', ', exporter::APIFORMATS));
        }
        $scanid = $scanid ?: self::latest_scan($kind);
        if (!$scanid) {
            throw new \moodle_exception('api_noscan', 'local_privacyscanner');
        }
        if ($kind === 'course') {
            $report = course_report::load($scanid, $type, ['visibleonly' => !empty($options['visibleonly'])]);
        } else {
            $report = report::load($scanid, $type, [
                'addonsonly' => !empty($options['addonsonly']),
                'activeonly' => !empty($options['activeonly']),
            ]);
        }
        return ['scanid' => $scanid] + exporter::render($report, $format);
    }
}
