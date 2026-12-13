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
 * Reach: which share of the people using the platform encounters a component, and who uses which course.
 *
 * Basis are the people who used the platform in the reference period (default: 12 months, field lastaccess of the
 * user table) and the course accesses in that period (table user_lastaccess). Without such data (new or test sites)
 * the active enrolments and, without those, the courses themselves are used.
 *
 * Only database tables are read; nothing is changed.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reach {
    /** @var int Default reference period in days. */
    public const PERIOD = 365;

    /** @var float Share of editing roles among the people of a course (hidden activities, disabled modules). */
    public const EDITINGSHARE = 0.1;

    /** @var float Assumed reach of an enabled repository (only people who upload files use the file picker). */
    public const REPOSITORY = 0.3;

    /** @var int Start of the reference period. */
    protected $since;

    /** @var int|null Number of people active in the reference period. */
    protected $persons = null;

    /** @var array|null Feature => number of people (or courses) using it. */
    protected $features = null;

    /** @var string persons|courses Basis of the shares. */
    protected $basis = 'persons';

    /** @var int Size of the basis (people or courses). */
    protected $total = 0;

    /** @var array|null Components with page output on every page. */
    protected $universal = null;

    /**
     * Constructor.
     *
     * @param int $now Reference time (time of the scan).
     */
    public function __construct(int $now = 0) {
        $this->since = self::since($now ?: time());
    }

    /**
     * Start of the reference period.
     *
     * @param int $now
     * @return int
     */
    public static function since(int $now): int {
        $days = (int)get_config('local_privacyscanner', 'reachperiod');
        return $now - DAYSECS * ($days > 0 ? $days : self::PERIOD);
    }

    /**
     * Reference period in days.
     *
     * @return int
     */
    public static function period_days(): int {
        $days = (int)get_config('local_privacyscanner', 'reachperiod');
        return $days > 0 ? $days : self::PERIOD;
    }

    /**
     * Number of people who used the platform in the reference period (not the guest account, no deleted or suspended).
     *
     * @return int
     */
    public function persons(): int {
        global $DB, $CFG;
        if ($this->persons === null) {
            $this->persons = $DB->count_records_select(
                'user',
                'deleted = 0 AND suspended = 0 AND id <> :guest AND lastaccess >= :since',
                ['guest' => (int)($CFG->siteguest ?? 0), 'since' => $this->since]
            );
        }
        return $this->persons;
    }

    /**
     * Course relations: SQL returning (userid, courseid) pairs of the reference period, with the basis used.
     *
     * @param int $since
     * @return array [sql, params, basis] – basis: access (course accesses), enrolment (active enrolments) or none.
     */
    public static function relation_sql(int $since): array {
        global $DB, $CFG;
        $guest = (int)($CFG->siteguest ?? 0);
        $params = ['since' => $since, 'guest' => $guest];
        if ($DB->record_exists_select('user_lastaccess', 'timeaccess >= :since AND userid <> :guest', $params)) {
            return ['SELECT ul.userid, ul.courseid
                       FROM {user_lastaccess} ul
                       JOIN {user} u ON u.id = ul.userid AND u.deleted = 0 AND u.suspended = 0
                      WHERE ul.timeaccess >= :since AND ul.userid <> :guest
                   ORDER BY ul.userid', $params, 'access'];
        }
        $params = ['guest' => $guest, 'now1' => time(), 'now2' => time()];
        $sql = 'SELECT DISTINCT ue.userid, e.courseid
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid AND e.status = 0
                  JOIN {user} u ON u.id = ue.userid AND u.deleted = 0 AND u.suspended = 0
                 WHERE ue.status = 0 AND ue.userid <> :guest AND ue.timestart <= :now1
                       AND (ue.timeend = 0 OR ue.timeend > :now2)
              ORDER BY ue.userid';
        if ($DB->record_exists('user_enrolments', [])) {
            return [$sql, $params, 'enrolment'];
        }
        return ['', [], 'none'];
    }

    /**
     * Number of people per course in the reference period.
     *
     * @param int $since
     * @return array [courseid => count, basis]
     */
    public static function course_persons(int $since): array {
        global $DB;
        [$sql, $params, $basis] = self::relation_sql($since);
        $out = [];
        if ($sql === '') {
            return [$out, $basis];
        }
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $r) {
            $out[(int)$r->courseid] = ($out[(int)$r->courseid] ?? 0) + 1;
        }
        $rs->close();
        return [$out, $basis];
    }

    /**
     * Features of the courses: course id => [feature => true]. Features are components used in the course.
     *
     * @return array
     */
    protected function course_features(): array {
        global $DB, $CFG;
        $features = [];
        $add = function ($rs, string $prefix) use (&$features) {
            foreach ($rs as $r) {
                $features[(int)$r->courseid][$prefix . $r->name] = true;
            }
            $rs->close();
        };
        // Only activities participants can see (visible activity in a visible section).
        $add($DB->get_recordset_sql('SELECT DISTINCT cm.course AS courseid, m.name
                                       FROM {course_modules} cm
                                       JOIN {modules} m ON m.id = cm.module
                                       JOIN {course_sections} cs ON cs.id = cm.section
                                      WHERE cm.deletioninprogress = 0 AND cm.visible = 1 AND cs.visible = 1'), 'mod_');
        // Hidden activities (only editing roles see them).
        $add($DB->get_recordset_sql('SELECT DISTINCT cm.course AS courseid, m.name
                                       FROM {course_modules} cm
                                       JOIN {modules} m ON m.id = cm.module
                                       JOIN {course_sections} cs ON cs.id = cm.section
                                      WHERE cm.deletioninprogress = 0 AND (cm.visible = 0 OR cs.visible = 0)'), 'hiddenmod_');
        $add($DB->get_recordset_sql(
            'SELECT DISTINCT ctx.instanceid AS courseid, bi.blockname AS name
                                       FROM {block_instances} bi
                                       JOIN {context} ctx ON ctx.id = bi.parentcontextid AND ctx.contextlevel = :level',
            ['level' => CONTEXT_COURSE]
        ), 'block_');
        $add($DB->get_recordset_sql('SELECT DISTINCT courseid, enrol AS name FROM {enrol} WHERE status = 0'), 'enrol_');
        $add($DB->get_recordset_sql('SELECT DISTINCT ctx.instanceid AS courseid, fa.filter AS name
                                       FROM {filter_active} fa
                                       JOIN {context} ctx ON ctx.id = fa.contextid AND ctx.contextlevel = :level
                                      WHERE fa.active = 1', ['level' => CONTEXT_COURSE]), 'filter_');
        // Course and category themes are only used if the site allows them.
        if (!empty($CFG->allowcoursethemes)) {
            $add($DB->get_recordset_select(
                'course',
                "theme <> '' AND theme IS NOT NULL",
                null,
                '',
                'id AS courseid, theme AS name'
            ), 'theme_');
        }
        if (!empty($CFG->allowcategorythemes)) {
            $add($DB->get_recordset_sql("SELECT c.id AS courseid, cc.theme AS name
                                           FROM {course} c
                                           JOIN {course_categories} cc ON cc.id = c.category
                                          WHERE cc.theme <> '' AND cc.theme IS NOT NULL"), 'theme_');
        }
        $add($DB->get_recordset_select(
            'course',
            'id <> :siteid',
            ['siteid' => SITEID],
            '',
            'id AS courseid, format AS name'
        ), 'format_');
        // Question types reach the people in courses with quizzes, if questions of the type exist at all.
        $qtypes = $DB->get_fieldset_sql('SELECT DISTINCT qtype FROM {question}');
        foreach ($features as $courseid => $f) {
            if (isset($f['mod_quiz'])) {
                foreach ($qtypes as $qtype) {
                    $features[$courseid]['qtype_' . $qtype] = true;
                }
            }
        }
        return $features;
    }

    /**
     * Count the people (or, without person data, the courses) per feature.
     */
    protected function load_features(): void {
        global $DB;
        if ($this->features !== null) {
            return;
        }
        $coursefeatures = $this->course_features();
        $this->features = [];
        [$sql, $params, $basis] = self::relation_sql($this->since);
        if ($sql !== '') {
            $current = null;
            $seen = [];
            $users = 0;
            $counts = [];
            $flush = function () use (&$seen, &$counts) {
                foreach ($seen as $feature => $unused) {
                    $counts[$feature] = ($counts[$feature] ?? 0) + 1;
                }
            };
            $rs = $DB->get_recordset_sql($sql, $params);
            foreach ($rs as $r) {
                if ($r->userid !== $current) {
                    $flush();
                    $seen = [];
                    $current = $r->userid;
                    $users++;
                }
                $seen += $coursefeatures[(int)$r->courseid] ?? [];
            }
            $rs->close();
            $flush();
            if ($users > 0) {
                $this->features = $counts;
                $this->basis = $basis === 'access' ? 'persons' : 'enrolments';
                $this->total = $basis === 'access' ? max($users, $this->persons()) : $users;
                return;
            }
        }
        // No person data: share of the courses.
        $this->basis = 'courses';
        $this->total = $DB->count_records_select('course', 'id <> :siteid', ['siteid' => SITEID]);
        foreach ($coursefeatures as $f) {
            foreach ($f as $feature => $unused) {
                $this->features[$feature] = ($this->features[$feature] ?? 0) + 1;
            }
        }
    }

    /**
     * Components with output on every page (output hooks or legacy page callbacks).
     *
     * @return array component => true
     */
    protected function universal(): array {
        if ($this->universal !== null) {
            return $this->universal;
        }
        $this->universal = [];
        if (class_exists('\core\hook\manager')) {
            $manager = \core\hook\manager::get_instance();
            foreach (deepscan::HOOKS as $hook) {
                if (!class_exists($hook)) {
                    continue;
                }
                foreach ($manager->get_callbacks_for_hook(ltrim($hook, '\\')) as $definition) {
                    if (empty($definition['disabled']) && !empty($definition['component'])) {
                        $this->universal[$definition['component']] = true;
                    }
                }
            }
        }
        foreach (deepscan::CALLBACKS as $callback) {
            foreach (get_plugins_with_function($callback) as $type => $plugins) {
                foreach ($plugins as $name => $unused) {
                    $this->universal[$type . '_' . $name] = true;
                }
            }
        }
        return $this->universal;
    }

    /**
     * Share of the basis that uses a feature.
     *
     * @param string $feature
     * @return array [share, count]
     */
    protected function share(string $feature): array {
        $this->load_features();
        $count = (int)($this->features[$feature] ?? 0);
        return [$this->total > 0 ? min(1.0, $count / $this->total) : 0.0, $count];
    }

    /**
     * Reach of a component: the share of people for whom it is actually in effect.
     *
     * 0 means "only potential": the code is installed but does not reach anybody at the moment (disabled and nothing
     * of it is executed, enabled but not used, theme not in use). Disabled plugins can still be in effect: Moodle calls
     * event observers, hook callbacks and web service functions of disabled plugins too (see runtime).
     *
     * @param array $c Component info (component, type, name, source, enabled).
     * @param array $d Details of the analysis (runtime state).
     * @return array ['reach' => float 0–1, 'basis' => code, 'count' => int, 'total' => int]
     */
    public function component(array $c, array $d = []): array {
        global $DB, $CFG;
        $all = function (string $basis) {
            return ['reach' => 1.0, 'basis' => $basis, 'count' => 0, 'total' => 0];
        };
        $none = function (string $basis) {
            return ['reach' => 0.0, 'basis' => $basis, 'count' => 0, 'total' => 0];
        };
        $type = $c['type'];
        $name = $c['name'];
        if ($type === 'theme' && !in_array($c['source'], ['config', 'core'], true)) {
            // Hook callbacks of themes run on every page, even of themes not in use, but themes only act when they are in
            // use: renderers and layouts, and the callbacks of the usual themes check this themselves.
            return $this->theme($name);
        }
        if ($c['enabled'] === 0 || $c['enabled'] === '0') {
            if (($d['runtime']['state'] ?? '') === 'inactive' || empty($d['runtime'])) {
                return $none('disabled');
            }
            // Disabled, but parts of it are still executed.
            if (isset($this->universal()[$c['component']])) {
                return $all('disabledpages');
            }
            if ($type === 'mod') {
                // Existing activities of a disabled module remain accessible for teachers and administrators.
                [$share, $count] = $this->share('mod_' . $name);
                [$hidden, $hcount] = $this->share('hiddenmod_' . $name);
                $share = max($share, $hidden);
                $count = max($count, $hcount);
                if (!$count) {
                    return $none('disabled');
                }
                return ['reach' => $share * self::EDITINGSHARE, 'basis' => 'disabledmod', 'count' => $count,
                    'total' => $this->total, 'unit' => $this->basis];
            }
            return $all('disabledevents');
        }
        if (in_array($c['source'], ['config', 'core'], true)) {
            return $all($c['source'] === 'config' ? 'site' : 'core');
        }
        if (isset($this->universal()[$c['component']])) {
            return $all('pages');
        }
        $byshare = function (string $feature, string $basis) use ($none) {
            [$share, $count] = $this->share($feature);
            if ($count === 0) {
                // Hidden activities of this type: only editing roles encounter them.
                [$hidden, $hcount] = strpos($feature, 'mod_') === 0 ? $this->share('hidden' . $feature) : [0.0, 0];
                if ($hcount > 0) {
                    return ['reach' => $hidden * self::EDITINGSHARE, 'basis' => 'hiddenonly', 'count' => $hcount,
                        'total' => $this->total, 'unit' => $this->basis];
                }
                return $none('unused');
            }
            return ['reach' => $share, 'basis' => $basis, 'count' => $count, 'total' => $this->total, 'unit' => $this->basis];
        };
        $parent = \core_component::get_subtype_parent($type);
        if ($parent && strpos($parent, 'mod_') === 0) {
            // Subplugins of an activity (e.g. assignsubmission, quizaccess) reach the people of that activity.
            $result = $byshare($parent, 'subplugin');
            $result['parent'] = $parent;
            return $result;
        }
        switch ($type) {
            case 'mod':
                return $byshare('mod_' . $name, 'courses');
            case 'qtype':
                return $byshare('qtype_' . $name, 'quiz');
            case 'format':
                return $byshare('format_' . $name, 'format');
            case 'enrol':
                return $byshare('enrol_' . $name, 'enrolment');
            case 'block':
                $site = $DB->record_exists_sql(
                    'SELECT 1
                       FROM {block_instances} bi
                       JOIN {context} ctx ON ctx.id = bi.parentcontextid
                      WHERE bi.blockname = :name
                            AND (ctx.contextlevel = :sys OR (ctx.contextlevel = :course AND ctx.instanceid = :site))',
                    ['name' => $name, 'sys' => CONTEXT_SYSTEM, 'course' => CONTEXT_COURSE, 'site' => SITEID]
                );
                if ($site) {
                    return $all('siteblock');
                }
                $dashboards = $DB->count_records_sql(
                    'SELECT COUNT(DISTINCT ctx.instanceid)
                       FROM {block_instances} bi
                       JOIN {context} ctx ON ctx.id = bi.parentcontextid AND ctx.contextlevel = :user
                      WHERE bi.blockname = :name',
                    ['name' => $name, 'user' => CONTEXT_USER]
                );
                if ($dashboards && !$this->share('block_' . $name)[1]) {
                    $total = max(1, $this->persons());
                    return ['reach' => min(1.0, $dashboards / $total), 'basis' => 'dashboards', 'count' => $dashboards,
                        'total' => $total, 'unit' => 'persons'];
                }
                return $byshare('block_' . $name, 'blocks');
            case 'filter':
                $state = $DB->get_field('filter_active', 'active', ['filter' => $name,
                    'contextid' => \context_system::instance()->id]);
                return (int)$state === TEXTFILTER_ON ? $all('filteron') : $byshare('filter_' . $name, 'filtercourses');
            case 'auth':
                $count = $DB->count_records_select(
                    'user',
                    'deleted = 0 AND suspended = 0 AND auth = :auth AND lastaccess >= :since',
                    ['auth' => $name, 'since' => $this->since]
                );
                $total = $this->persons();
                if (!$count) {
                    return $none('unused');
                }
                return ['reach' => $total > 0 ? min(1.0, $count / $total) : 1.0, 'basis' => 'auth', 'count' => $count,
                    'total' => $total, 'unit' => 'persons'];
            case 'repository':
                return ['reach' => self::REPOSITORY, 'basis' => 'repository', 'count' => 0, 'total' => 0];
        }
        return $all('active');
    }

    /**
     * Reach of a theme: site theme, course and category themes (if allowed) and user themes (if allowed).
     *
     * @param string $name Theme name without prefix.
     * @return array
     */
    protected function theme(string $name): array {
        global $CFG, $DB;
        if (($CFG->theme ?? '') === $name) {
            return ['reach' => 1.0, 'basis' => 'sitetheme', 'count' => 0, 'total' => 0];
        }
        [$share, $count] = $this->share('theme_' . $name);
        if ($count > 0) {
            return ['reach' => $share, 'basis' => 'themecourses', 'count' => $count, 'total' => $this->total,
                'unit' => $this->basis];
        }
        if (!empty($CFG->allowuserthemes)) {
            $users = $DB->count_records_select(
                'user',
                'deleted = 0 AND theme = :theme AND lastaccess >= :since',
                ['theme' => $name, 'since' => $this->since]
            );
            if ($users) {
                $total = max(1, $this->persons());
                return ['reach' => min(1.0, $users / $total), 'basis' => 'userthemes', 'count' => $users,
                    'total' => $total, 'unit' => 'persons'];
            }
        }
        return ['reach' => 0.0, 'basis' => 'themeunused', 'count' => 0, 'total' => 0];
    }

    /**
     * Size of the basis: people (or enrolled people, or courses without person data).
     *
     * @return int
     */
    public function total(): int {
        $this->load_features();
        return $this->total;
    }

    /**
     * Basis of the shares (persons, enrolments or courses).
     *
     * @return string
     */
    public function basis(): string {
        $this->load_features();
        return $this->basis;
    }
}
