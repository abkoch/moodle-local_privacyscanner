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

namespace local_privacyscanner\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API implementation for local_privacyscanner.
 *
 * The plugin stores which administrator started a scan and who last changed a manual rating or comment. Deleting personal data
 * anonymises the scan (userid = 0) so that the audit history is preserved. The acknowledgement of the notice on the nature
 * of the results is stored as user preference. Exports generated in the background belong to the person who requested them
 * and are deleted after export_job::DAYS days or together with the person's data.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /**
     * Describe stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_privacyscanner_scan', [
            'userid' => 'privacy:metadata:local_privacyscanner_scan:userid',
            'timestarted' => 'privacy:metadata:local_privacyscanner_scan:timestarted',
        ], 'privacy:metadata:local_privacyscanner_scan');
        $collection->add_database_table('local_privacyscanner_cscan', [
            'userid' => 'privacy:metadata:local_privacyscanner_cscan:userid',
            'timestarted' => 'privacy:metadata:local_privacyscanner_cscan:timestarted',
        ], 'privacy:metadata:local_privacyscanner_cscan');
        $collection->add_database_table('local_privacyscanner_deep', [
            'userid' => 'privacy:metadata:local_privacyscanner_deep:userid',
            'timestarted' => 'privacy:metadata:local_privacyscanner_deep:timestarted',
        ], 'privacy:metadata:local_privacyscanner_deep');
        $collection->add_database_table('local_privacyscanner_rating', [
            'userid' => 'privacy:metadata:local_privacyscanner_rating:userid',
            'comment' => 'privacy:metadata:local_privacyscanner_rating:comment',
            'timemodified' => 'privacy:metadata:local_privacyscanner_rating:timemodified',
        ], 'privacy:metadata:local_privacyscanner_rating');
        $collection->add_database_table('local_privacyscanner_feedback', [
            'userid' => 'privacy:metadata:local_privacyscanner_feedback:userid',
            'verdict' => 'privacy:metadata:local_privacyscanner_feedback:verdict',
            'comment' => 'privacy:metadata:local_privacyscanner_feedback:comment',
            'timemodified' => 'privacy:metadata:local_privacyscanner_feedback:timemodified',
        ], 'privacy:metadata:local_privacyscanner_feedback');
        $collection->add_database_table('local_privacyscanner_export', [
            'userid' => 'privacy:metadata:local_privacyscanner_export:userid',
            'timecreated' => 'privacy:metadata:local_privacyscanner_export:timecreated',
        ], 'privacy:metadata:local_privacyscanner_export');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_user_preference(
            \local_privacyscanner\acknowledgement::PREFERENCE,
            'privacy:metadata:preference:acknowledged'
        );
        return $collection;
    }

    /**
     * Contexts with user data.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        if (
            $DB->record_exists('local_privacyscanner_scan', ['userid' => $userid]) ||
                $DB->record_exists('local_privacyscanner_cscan', ['userid' => $userid]) ||
                $DB->record_exists('local_privacyscanner_deep', ['userid' => $userid]) ||
                $DB->record_exists('local_privacyscanner_rating', ['userid' => $userid]) ||
                $DB->record_exists('local_privacyscanner_feedback', ['userid' => $userid]) ||
                $DB->record_exists('local_privacyscanner_export', ['userid' => $userid])
        ) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Users in context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_scan} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_cscan} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_deep} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_rating} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_feedback} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_privacyscanner_export} WHERE userid > 0', []);
    }

    /**
     * Export user data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel != CONTEXT_SYSTEM) {
                continue;
            }
            $data = [];
            $tables = ['local_privacyscanner_scan' => 'system', 'local_privacyscanner_cscan' => 'course',
                'local_privacyscanner_deep' => 'deep'];
            foreach ($tables as $table => $kind) {
                $scans = $DB->get_records(
                    $table,
                    ['userid' => $contextlist->get_user()->id],
                    'timestarted ASC',
                    'id, timestarted, timefinished'
                );
                foreach ($scans as $scan) {
                    $data[] = (object)[
                        'kind' => $kind,
                        'scanid' => $scan->id,
                        'timestarted' => transform::datetime($scan->timestarted),
                        'timefinished' => $scan->timefinished ? transform::datetime($scan->timefinished) : '-',
                    ];
                }
            }
            $overrides = $DB->get_records(
                'local_privacyscanner_rating',
                ['userid' => $contextlist->get_user()->id],
                'timemodified ASC',
                'id, kind, itemkey, findingkey, accepted, comment, timemodified'
            );
            foreach ($overrides as $o) {
                $data[] = (object)[
                    'kind' => 'rating_' . $o->kind,
                    'item' => $o->itemkey . ($o->findingkey !== '' ? ' / ' . $o->findingkey : ''),
                    'accepted' => transform::yesno($o->accepted),
                    'comment' => (string)$o->comment,
                    'timemodified' => transform::datetime($o->timemodified),
                ];
            }
            $feedback = $DB->get_records(
                'local_privacyscanner_feedback',
                ['userid' => $contextlist->get_user()->id],
                'timemodified ASC',
                'id, kind, itemkey, findingkey, verdict, expected, comment, timemodified'
            );
            foreach ($feedback as $o) {
                $data[] = (object)[
                    'kind' => 'feedback_' . $o->kind,
                    'item' => $o->itemkey . ($o->findingkey !== '' ? ' / ' . $o->findingkey : ''),
                    'verdict' => $o->verdict,
                    'expected' => $o->expected,
                    'comment' => (string)$o->comment,
                    'timemodified' => transform::datetime($o->timemodified),
                ];
            }
            $exports = $DB->get_records(
                'local_privacyscanner_export',
                ['userid' => $contextlist->get_user()->id],
                'timecreated ASC'
            );
            foreach ($exports as $e) {
                $data[] = (object)[
                    'kind' => 'export_' . $e->kind,
                    'scanid' => $e->scanid,
                    'format' => $e->format,
                    'timecreated' => transform::datetime($e->timecreated),
                ];
                writer::with_context($context)->export_area_files(
                    [get_string('pluginname', 'local_privacyscanner')],
                    'local_privacyscanner',
                    \local_privacyscanner\export_job::FILEAREA,
                    (int)$e->id
                );
            }
            if ($data) {
                writer::with_context($context)->export_data(
                    [get_string('pluginname', 'local_privacyscanner')],
                    (object)['scans' => $data]
                );
            }
        }
    }

    /**
     * Anonymise all users in context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->set_field_select('local_privacyscanner_scan', 'userid', 0, 'userid > 0');
            $DB->set_field_select('local_privacyscanner_cscan', 'userid', 0, 'userid > 0');
            $DB->set_field_select('local_privacyscanner_deep', 'userid', 0, 'userid > 0');
            $DB->set_field_select('local_privacyscanner_rating', 'userid', 0, 'userid > 0');
            $DB->set_field_select('local_privacyscanner_feedback', 'userid', 0, 'userid > 0');
            // Exports are personal files of the requesting person: deleted.
            foreach ($DB->get_fieldset_select('local_privacyscanner_export', 'id', 'userid > 0') as $id) {
                \local_privacyscanner\export_job::delete((int)$id);
            }
        }
    }

    /**
     * Anonymise one user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                $DB->set_field('local_privacyscanner_scan', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
                $DB->set_field('local_privacyscanner_cscan', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
                $DB->set_field('local_privacyscanner_deep', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
                $DB->set_field('local_privacyscanner_rating', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
                $DB->set_field('local_privacyscanner_feedback', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
                unset_user_preference(\local_privacyscanner\acknowledgement::PREFERENCE, $contextlist->get_user()->id);
                foreach (
                    $DB->get_fieldset_select(
                        'local_privacyscanner_export',
                        'id',
                        'userid = :userid',
                        ['userid' => $contextlist->get_user()->id]
                    ) as $id
                ) {
                    \local_privacyscanner\export_job::delete((int)$id);
                }
            }
        }
    }

    /**
     * Anonymise several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        $ids = $userlist->get_userids();
        if (!$ids) {
            return;
        }
        [$sql, $params] = $DB->get_in_or_equal($ids);
        $DB->set_field_select('local_privacyscanner_scan', 'userid', 0, 'userid ' . $sql, $params);
        $DB->set_field_select('local_privacyscanner_cscan', 'userid', 0, 'userid ' . $sql, $params);
        $DB->set_field_select('local_privacyscanner_deep', 'userid', 0, 'userid ' . $sql, $params);
        $DB->set_field_select('local_privacyscanner_rating', 'userid', 0, 'userid ' . $sql, $params);
        $DB->set_field_select('local_privacyscanner_feedback', 'userid', 0, 'userid ' . $sql, $params);
        foreach ($ids as $userid) {
            unset_user_preference(\local_privacyscanner\acknowledgement::PREFERENCE, $userid);
        }
        foreach ($DB->get_fieldset_select('local_privacyscanner_export', 'id', 'userid ' . $sql, $params) as $id) {
            \local_privacyscanner\export_job::delete((int)$id);
        }
    }

    /**
     * Export the user preferences of the plugin.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        $time = \local_privacyscanner\acknowledgement::time($userid);
        if ($time) {
            writer::export_user_preference(
                'local_privacyscanner',
                \local_privacyscanner\acknowledgement::PREFERENCE,
                transform::datetime($time),
                get_string('privacy:metadata:preference:acknowledged', 'local_privacyscanner')
            );
        }
    }
}
