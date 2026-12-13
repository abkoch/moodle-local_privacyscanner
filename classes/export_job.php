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
 * Exports generated in the background, so that large reports do not depend on the time limits of PHP, the web server
 * or a proxy (e.g. "504 Gateway Time-out").
 *
 * The request only stores the order; the file is created by an ad hoc task (cron) and, where PHP-FPM allows it,
 * immediately after the response has been sent. The finished file is kept in the file storage for DAYS days.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_job {
    /** @var int Waiting. */
    public const QUEUED = 0;
    /** @var int Being generated. */
    public const RUNNING = 1;
    /** @var int Ready for download. */
    public const DONE = 2;
    /** @var int Failed. */
    public const FAILED = 3;

    /** @var int Days a finished export is kept. */
    public const DAYS = 7;

    /** @var int Seconds after which a waiting export shows the hint that the cron job may not be running. */
    public const WAITHINT = 180;

    /** @var string File area. */
    public const FILEAREA = 'export';

    /**
     * Store an export order and queue it.
     *
     * @param string $kind system|course
     * @param int $scanid
     * @param string $type
     * @param string $format
     * @param array $options addonsonly, activeonly, visibleonly
     * @param int $userid
     * @return int Export id.
     */
    public static function create(string $kind, int $scanid, string $type, string $format, array $options, int $userid): int {
        global $DB;
        if (!isset(exporter::FORMATS[$format])) {
            throw new \moodle_exception('invalidformat', 'local_privacyscanner');
        }
        self::cleanup();
        $id = (int)$DB->insert_record('local_privacyscanner_export', (object)[
            'userid' => $userid,
            'kind' => $kind === 'course' ? 'course' : 'system',
            'scanid' => $scanid,
            'type' => in_array($type, report_base::TYPES, true) ? $type : 'compact',
            'format' => $format,
            'options' => json_encode($options),
            'status' => self::QUEUED,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $task = new task\export_adhoc();
        $task->set_custom_data(['exportid' => $id]);
        $task->set_userid($userid);
        \core\task\manager::queue_adhoc_task($task);
        return $id;
    }

    /**
     * Generate an export (once; a lock prevents parallel processing by the request and the task).
     *
     * @param int $id
     * @return bool True if the export is ready.
     */
    public static function process(int $id): bool {
        global $DB;
        $factory = \core\lock\lock_config::get_lock_factory('local_privacyscanner_export');
        $lock = $factory->get_lock('export' . $id, 0);
        if (!$lock) {
            return false;
        }
        try {
            $job = $DB->get_record('local_privacyscanner_export', ['id' => $id]);
            if (!$job || (int)$job->status === self::DONE) {
                return (bool)$job;
            }
            $DB->update_record('local_privacyscanner_export', (object)['id' => $id, 'status' => self::RUNNING,
                'timemodified' => time()]);
            \core_php_time_limit::raise();
            raise_memory_limit(MEMORY_HUGE);
            try {
                $options = json_decode((string)$job->options, true) ?: [];
                if ($job->kind === 'course') {
                    license::require_pro();
                    $report = course_report::load((int)$job->scanid, $job->type, [
                        'visibleonly' => !empty($options['visibleonly']),
                    ]);
                } else {
                    $report = report::load((int)$job->scanid, $job->type, [
                        'addonsonly' => !empty($options['addonsonly']),
                        'activeonly' => !empty($options['activeonly']),
                    ]);
                }
                $file = exporter::generate($report, $job->format);
                $fs = get_file_storage();
                $fs->delete_area_files(\context_system::instance()->id, 'local_privacyscanner', self::FILEAREA, $id);
                $fs->create_file_from_string([
                    'contextid' => \context_system::instance()->id,
                    'component' => 'local_privacyscanner',
                    'filearea' => self::FILEAREA,
                    'itemid' => $id,
                    'filepath' => '/',
                    'filename' => clean_filename($file['filename']),
                    'userid' => (int)$job->userid,
                ], $file['content']);
                $DB->update_record('local_privacyscanner_export', (object)['id' => $id, 'status' => self::DONE,
                    'filename' => clean_filename($file['filename']), 'error' => null, 'timemodified' => time()]);
                return true;
            } catch (\Throwable $e) {
                $DB->update_record('local_privacyscanner_export', (object)['id' => $id, 'status' => self::FAILED,
                    'error' => \core_text::substr($e->getMessage(), 0, 1000), 'timemodified' => time()]);
                return false;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Exports of a user, newest first.
     *
     * @param int $userid
     * @return array
     */
    public static function list_for_user(int $userid): array {
        global $DB;
        return $DB->get_records('local_privacyscanner_export', ['userid' => $userid], 'timecreated DESC, id DESC', '*', 0, 20);
    }

    /**
     * Download URL of a finished export.
     *
     * @param \stdClass $job
     * @return \moodle_url
     */
    public static function url(\stdClass $job): \moodle_url {
        return \moodle_url::make_pluginfile_url(
            \context_system::instance()->id,
            'local_privacyscanner',
            self::FILEAREA,
            (int)$job->id,
            '/',
            (string)$job->filename,
            true
        );
    }

    /**
     * Delete an export with its file.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;
        get_file_storage()->delete_area_files(\context_system::instance()->id, 'local_privacyscanner', self::FILEAREA, $id);
        $DB->delete_records('local_privacyscanner_export', ['id' => $id]);
    }

    /**
     * Delete exports older than DAYS days.
     */
    public static function cleanup(): void {
        global $DB;
        $ids = $DB->get_fieldset_select(
            'local_privacyscanner_export',
            'id',
            'timecreated < :limit',
            ['limit' => time() - self::DAYS * DAYSECS]
        );
        foreach ($ids as $id) {
            self::delete((int)$id);
        }
    }
}
