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
 * Scans all courses for external data flows.
 *
 * Analysed are the course and section summaries, the descriptions and contents of all activities,
 * questions, HTML blocks, URL and external tool (LTI) activities, external SCORM packages,
 * BigBlueButton, paid enrolments and the use of additional plugins with external data flows.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_scanner {
    /** @var array Course data keyed by course id. */
    protected $courses = [];
    /** @var array Course context id => course id. */
    protected $coursectx = [];
    /** @var array Context id => course id cache for nested contexts. */
    protected $ctxcache = [];
    /** @var array Latest system scan: component => [flowstatus, source]. */
    protected $systemflows = [];
    /** @var bool Whether the system flows are available. */
    protected $hassystemscan = false;
    /** @var string[] Domains that are embedded automatically by the media filter. */
    protected $autoembed = [];
    /** @var bool Include user generated content. */
    protected $usercontent = true;
    /** @var array Module name cache. */
    protected $modnames = [];
    /** @var int Start of the scan (reference time of the reach). */
    protected $now = 0;
    /** @var array Location URLs of activities and sections that participants cannot see (hidden). */
    protected $hiddenurls = [];
    /** @var array Course id => true where the multimedia filter turns media links into players. */
    protected $mediafilter = [];
    /** @var string Basis of the person counts (access, enrolment or none). */
    protected $personbasis = 'none';

    /** @var string[] Tag => kind of reference. */
    public const TAGKINDS = [
        'script' => 'script', 'iframe' => 'embed', 'frame' => 'embed', 'embed' => 'embed', 'object' => 'embed',
        'img' => 'resource', 'video' => 'resource', 'audio' => 'resource', 'source' => 'resource',
        'track' => 'resource', 'link' => 'resource', 'input' => 'resource', 'form' => 'form', 'a' => 'link',
        'area' => 'link',
    ];

    /** @var string Markers of content that is loaded only after consent (two-click solutions, consent managers). */
    public const CONSENTMARKERS = '~consent|cookie|klaro|cmplz|borlabs|usercentrics|cookiebot|data-category|' .
        'two-?click|zwei-?klick|2-?klick|opt-?in~i';

    /** @var string[] Modules analysed by dedicated handlers (not by their system scan rating). */
    public const HANDLEDMODULES = ['url', 'lti', 'scorm', 'bigbluebuttonbn'];

    /**
     * Constructor.
     */
    public function __construct() {
        $cfg = get_config('local_privacyscanner');
        $this->usercontent = !isset($cfg->courseusercontent) || !empty($cfg->courseusercontent);
        rules::reset_caches();
    }

    /**
     * Run a course scan and store the results.
     *
     * @param callable|null $progress function(int $done, int $total, string $step)
     * @param int $userid User who started the scan (0 = system/CLI).
     * @return int Scan id.
     */
    public function run(?callable $progress = null, int $userid = 0): int {
        global $DB;

        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);

        $scan = (object)[
            'userid' => $userid,
            'timestarted' => time(),
            'timefinished' => 0,
            'flowstatus' => 0,
            'coursecount' => 0,
            'summary' => '',
        ];
        $scan->id = $DB->insert_record('local_privacyscanner_cscan', $scan);
        $this->now = (int)$scan->timestarted;

        $steps = [
            'courses' => 'load_courses',
            'system' => 'load_system_flows',
            'summaries' => 'scan_summaries',
            'intros' => 'scan_intros',
            'contents' => 'scan_contents',
            'questions' => 'scan_questions',
            'blocks' => 'scan_blocks',
            'url' => 'scan_url',
            'lti' => 'scan_lti',
            'scorm' => 'scan_scorm',
            'bigbluebuttonbn' => 'scan_bigbluebutton',
            'enrol' => 'scan_enrol',
            'access' => 'scan_access',
            'modules' => 'scan_module_usage',
        ];
        $total = count($steps) + 1;
        $i = 0;
        foreach ($steps as $step => $method) {
            $i++;
            if ($progress) {
                $progress($i, $total, get_string('cstep_' . $step, 'local_privacyscanner'));
            }
            try {
                $this->$method();
            } catch (\Throwable $e) {
                foreach ($this->courses as $id => $unused) {
                    $this->courses[$id]['extra'][] = ['c' => 'scan_error', 's' => status::WARN, 'a' => 'flow',
                        'p' => $step . ': ' . $e->getMessage()];
                }
            }
        }
        if ($progress) {
            $progress($total, $total, get_string('cstep_store', 'local_privacyscanner'));
        }

        $summary = course_summary::empty();
        foreach ($this->courses as $courseid => $c) {
            $rec = $this->build_result($scan->id, $courseid, $c);
            $DB->insert_record('local_privacyscanner_cresult', $rec);
            course_summary::add($summary, $rec);
        }
        $summary['hassystemscan'] = $this->hassystemscan;
        $summary['personbasis'] = $this->personbasis;
        course_summary::finish($summary, $scan);

        $scan->timefinished = time();
        $scan->flowstatus = $summary['visible']['flowmax'];
        $scan->coursecount = count($this->courses);
        $scan->summary = json_encode($summary);
        $DB->update_record('local_privacyscanner_cscan', $scan);

        self::cleanup_history();
        return (int)$scan->id;
    }

    /**
     * Delete old course scans beyond the configured history size.
     */
    public static function cleanup_history(): void {
        global $DB;
        $keep = (int)get_config('local_privacyscanner', 'keephistory');
        if ($keep <= 0) {
            return;
        }
        $ids = $DB->get_fieldset_sql('SELECT id FROM {local_privacyscanner_cscan} ORDER BY timestarted DESC, id DESC');
        foreach (array_slice($ids, $keep) as $id) {
            self::delete_scan((int)$id);
        }
    }

    /**
     * Delete a course scan with its results.
     *
     * @param int $scanid
     */
    public static function delete_scan(int $scanid): void {
        global $DB;
        $DB->delete_records('local_privacyscanner_cresult', ['scanid' => $scanid]);
        $DB->delete_records('local_privacyscanner_cscan', ['id' => $scanid]);
    }

    /**
     * Load all courses, their contexts, participants and activity counts.
     */
    protected function load_courses(): void {
        global $DB, $CFG;
        $sql = 'SELECT c.id, c.fullname, c.shortname, c.category, c.visible, c.startdate, c.enddate, c.summary,
                       cc.name AS categoryname, cc.visible AS catvisible
                  FROM {course} c
             LEFT JOIN {course_categories} cc ON cc.id = c.category
                 WHERE c.id <> :siteid';
        $rs = $DB->get_recordset_sql($sql, ['siteid' => SITEID]);
        foreach ($rs as $c) {
            $this->courses[(int)$c->id] = [
                'fullname' => $c->fullname,
                'shortname' => $c->shortname,
                'categoryid' => (int)$c->category,
                'categoryname' => (string)$c->categoryname,
                'visible' => (int)$c->visible,
                'catvisible' => $c->catvisible === null ? 1 : (int)$c->catvisible,
                'startdate' => (int)$c->startdate,
                'enddate' => (int)$c->enddate,
                'persons' => 0,
                'summary' => (string)$c->summary,
                'participants' => 0,
                'activities' => 0,
                'modules' => [],
                'refs' => [],
                'lti' => [],
                'extra' => [],
                'texts' => 0,
            ];
        }
        $rs->close();

        $rs = $DB->get_recordset('context', ['contextlevel' => CONTEXT_COURSE], '', 'id, instanceid');
        foreach ($rs as $ctx) {
            $this->coursectx[(int)$ctx->id] = (int)$ctx->instanceid;
        }
        $rs->close();

        $rs = $DB->get_recordset_sql('SELECT e.courseid, COUNT(DISTINCT ue.userid) AS cnt
                                        FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid
                                    GROUP BY e.courseid');
        foreach ($rs as $r) {
            if (isset($this->courses[(int)$r->courseid])) {
                $this->courses[(int)$r->courseid]['participants'] = (int)$r->cnt;
            }
        }
        $rs->close();

        // People who used the course in the reference period (see reach).
        [$persons, $this->personbasis] = reach::course_persons(reach::since($this->now ?: time()));
        foreach ($persons as $courseid => $count) {
            if (isset($this->courses[$courseid])) {
                $this->courses[$courseid]['persons'] = $count;
            }
        }

        $rs = $DB->get_recordset_sql('SELECT cm.course, m.name, COUNT(1) AS cnt
                                        FROM {course_modules} cm
                                        JOIN {modules} m ON m.id = cm.module
                                       WHERE cm.deletioninprogress = 0
                                    GROUP BY cm.course, m.name');
        foreach ($rs as $r) {
            if (isset($this->courses[(int)$r->course])) {
                $this->courses[(int)$r->course]['modules'][$r->name] = (int)$r->cnt;
                $this->courses[(int)$r->course]['activities'] += (int)$r->cnt;
            }
        }
        $rs->close();

        // Activities and sections that participants cannot see: their content only reaches editing roles.
        $rs = $DB->get_recordset_sql('SELECT cm.id, cm.visible, cs.visible AS sectionvisible, cs.id AS sectionid
                                        FROM {course_modules} cm
                                        JOIN {course_sections} cs ON cs.id = cm.section
                                       WHERE cm.deletioninprogress = 0 AND (cm.visible = 0 OR cs.visible = 0)');
        foreach ($rs as $r) {
            $this->hiddenurls['cm' . $r->id] = true;
        }
        $rs->close();
        foreach ($DB->get_fieldset_select('course_sections', 'id', 'visible = 0') as $sectionid) {
            $this->hiddenurls['section' . $sectionid] = true;
        }

        // Media links (YouTube, Vimeo) are turned into embedded players by the multimedia filter – where it is active.
        require_once($CFG->libdir . '/filterlib.php');
        $global = (int)$DB->get_field('filter_active', 'active', ['filter' => 'mediaplugin',
            'contextid' => \context_system::instance()->id]);
        $local = $DB->get_records_sql_menu('SELECT ctx.instanceid, fa.active
                                              FROM {filter_active} fa
                                              JOIN {context} ctx ON ctx.id = fa.contextid AND ctx.contextlevel = :level
                                             WHERE fa.filter = :filter', ['level' => CONTEXT_COURSE, 'filter' => 'mediaplugin']);
        foreach ($this->courses as $courseid => $unused) {
            $state = isset($local[$courseid]) ? (int)$local[$courseid] : $global;
            if ($global !== TEXTFILTER_DISABLED && $state === TEXTFILTER_ON) {
                $this->mediafilter[$courseid] = true;
            }
        }
        if (filter_is_enabled('mediaplugin')) {
            $players = \core\plugininfo\media::get_enabled_plugins() ?: [];
            if (isset($players['youtube'])) {
                $this->autoembed = array_merge($this->autoembed, ['youtube.com', 'youtu.be']);
            }
            if (isset($players['vimeo'])) {
                $this->autoembed[] = 'vimeo.com';
            }
        }
    }

    /**
     * Load the data flow ratings of the latest system scan.
     */
    protected function load_system_flows(): void {
        global $DB;
        $scanid = $DB->get_field_sql('SELECT MAX(id) FROM {local_privacyscanner_scan} WHERE timefinished > 0');
        if (!$scanid) {
            return;
        }
        $this->hassystemscan = true;
        $fields = 'id, component, source, privacystatus, flowstatus, details';
        $rs = $DB->get_recordset('local_privacyscanner_result', ['scanid' => $scanid], '', $fields);
        foreach ($rs as $r) {
            // Manual ratings of the system scan are respected.
            overrides::apply('system', $r);
            $flow = (int)$r->flowstatus;
            if ($flow > 0 && $r->source === 'addon') {
                $flow = min($flow, self::transfer_status(json_decode((string)$r->details, true)['findings'] ?? []));
            }
            $this->systemflows[$r->component] = [$flow, $r->source];
        }
        $rs->close();
    }

    /**
     * Traffic light of the actual transfers of a component, as passed on to the courses that use it.
     *
     * Only findings that show a transfer count: addresses that are requested, loaded or sent to, known services,
     * SDKs and transfers declared in the Privacy API. Addresses that are only mentioned (licence notes, links to
     * documentation) and code that could open connections in general remain with the component in the system-wide
     * scan; otherwise every course would be rated for them again.
     *
     * @param array $findings
     * @return int
     */
    public static function transfer_status(array $findings): int {
        $max = status::OK;
        foreach ($findings as $f) {
            if (!risk::counts($f) || ($f['a'] ?? '') !== 'flow') {
                continue;
            }
            if (risk::is_address($f)) {
                if (in_array($f['p']['use'] ?? 'unknown', ['reference', 'link'], true)) {
                    continue;
                }
            } else if (!in_array($f['c'], ['known_service', 'sdk', 'external_declared', 'lti', 'lti_personal'], true)) {
                continue;
            }
            $max = max($max, (int)$f['s']);
        }
        return $max;
    }

    /**
     * Localised name of an activity module.
     *
     * @param string $modname
     * @return string
     */
    protected function modname(string $modname): string {
        if (!isset($this->modnames[$modname])) {
            $sm = get_string_manager();
            $this->modnames[$modname] = $sm->string_exists('modulename', 'mod_' . $modname) ?
                get_string('modulename', 'mod_' . $modname) : $modname;
        }
        return $this->modnames[$modname];
    }

    /**
     * Map module instance id => course module id.
     *
     * @param string $modname
     * @return array
     */
    protected function cm_map(string $modname): array {
        global $DB;
        $sql = 'SELECT cm.instance, cm.id
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE m.name = :modname AND cm.deletioninprogress = 0';
        return $DB->get_records_sql_menu($sql, ['modname' => $modname]);
    }

    /**
     * Location label and URL of an activity.
     *
     * @param string $modname
     * @param string $name
     * @param int $cmid
     * @param string $sub Optional sub item (chapter, post, ...).
     * @return array [label, url]
     */
    protected function activity_location(string $modname, string $name, int $cmid, string $sub = ''): array {
        $label = get_string('loc_activity', 'local_privacyscanner', (object)[
            'type' => $this->modname($modname),
            'name' => format_string($name, true, ['escape' => false]),
        ]);
        if ($sub !== '') {
            $label .= ' – ' . \core_text::substr(format_string($sub, true, ['escape' => false]), 0, 60);
        }
        return [$label, '/mod/' . $modname . '/view.php?id=' . $cmid];
    }

    /**
     * Is a location (activity, section) hidden from participants?
     *
     * @param array $location [label, url]
     * @return bool
     */
    protected function is_hidden(array $location): bool {
        $url = (string)($location[1] ?? '');
        if (preg_match('~^/mod/\w+/view\.php\?id=(\d+)~', $url, $m)) {
            return isset($this->hiddenurls['cm' . $m[1]]);
        }
        if (preg_match('~^/course/editsection\.php\?id=(\d+)~', $url, $m)) {
            return isset($this->hiddenurls['section' . $m[1]]);
        }
        return false;
    }

    /**
     * Find the course of a context (course, module or block context inside a course).
     *
     * @param int $contextid
     * @return int|null
     */
    protected function course_of_context(int $contextid): ?int {
        global $DB;
        if (isset($this->coursectx[$contextid])) {
            return $this->coursectx[$contextid];
        }
        if (!array_key_exists($contextid, $this->ctxcache)) {
            $this->ctxcache[$contextid] = null;
            $path = $DB->get_field('context', 'path', ['id' => $contextid]);
            if ($path) {
                foreach (explode('/', trim($path, '/')) as $id) {
                    if (isset($this->coursectx[(int)$id])) {
                        $this->ctxcache[$contextid] = $this->coursectx[(int)$id];
                        break;
                    }
                }
            }
        }
        return $this->ctxcache[$contextid];
    }

    /**
     * Register a reference to an external host.
     *
     * @param int $courseid
     * @param string $kind script|embed|resource|form|link|autoembed
     * @param string $url
     * @param array $location [label, url]
     */
    protected function add_ref(int $courseid, string $kind, string $url, array $location): void {
        if (!isset($this->courses[$courseid])) {
            return;
        }
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '' || !rules::plausible_host($host)) {
            return;
        }
        [$level, $cat] = rules::classify_domain($host);
        if ($level === rules::IGNORE) {
            return;
        }
        $host = preg_replace('/^www\./', '', $host);
        // Google services that can only be distinguished by their path.
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (preg_match('/(^|\.)google\.[a-z.]+$/', $host)) {
            if (strpos($path, '/maps') === 0) {
                [$level, $cat] = [status::CRIT, 'maps'];
            } else if (strpos($path, '/recaptcha') === 0) {
                [$level, $cat] = [status::CRIT, 'captcha'];
            }
        }
        // Social networks: a link is harmless, but content loaded from them (images, frames, scripts) reaches the network;
        // the Meta pixel (facebook.com/tr) is tracking.
        if ($cat === 'sociallink' && $kind !== 'link') {
            [$level, $cat] = [status::CRIT, 'social'];
        }
        if (preg_match('/(^|\.)facebook\.com$/', $host) && preg_match('~^/tr/?$~', $path)) {
            [$level, $cat] = [status::CRIT, 'tracking'];
        }
        if ($kind === 'link' && isset($this->mediafilter[$courseid])) {
            foreach ($this->autoembed as $d) {
                if ($host === $d || substr($host, -strlen($d) - 1) === '.' . $d) {
                    $kind = 'autoembed';
                    break;
                }
            }
        }
        // Privacy-friendly mode of video platforms (no cookies before playback, "do not track").
        $mode = '';
        if ($cat === 'video' && ($host === 'youtube-nocookie.com' || preg_match('~[?&]dnt=(1|true)\b~i', $url))) {
            $mode = 'privacy';
        }
        // Risk = recipient × usage of the reference; the traffic light follows from the risk.
        $sev = risk::status(risk::recipient($cat) * risk::usage(risk::COURSEUSAGE['ref_' . $kind] ?? 'unknown', $cat) *
            ($mode === 'privacy' ? risk::PRIVACYMODE : 1.0));
        $key = $kind . '|' . $host . '|' . $mode;
        $refs =& $this->courses[$courseid]['refs'];
        if (!isset($refs[$key])) {
            $refs[$key] = ['kind' => $kind, 'domain' => $host, 'level' => $level, 'cat' => $cat, 'sev' => $sev,
                'count' => 0, 'visible' => 0, 'mode' => $mode, 'locations' => []];
        }
        $refs[$key]['count']++;
        if (!$this->is_hidden($location)) {
            $refs[$key]['visible']++;
        }
        if (count($refs[$key]['locations']) < 10 && !in_array($location, $refs[$key]['locations'], true)) {
            $refs[$key]['locations'][] = $location;
        }
    }

    /**
     * Analyse a HTML text for external references.
     *
     * @param int $courseid
     * @param string|null $text
     * @param array $location [label, url]
     */
    public function analyse_text(int $courseid, ?string $text, array $location): void {
        if ($text === null || $text === '' || !isset($this->courses[$courseid])) {
            return;
        }
        $this->courses[$courseid]['texts']++;
        if (strpos($text, '//') === false) {
            return;
        }
        // Tags with URL attributes.
        if (preg_match_all('~<(\w+)\b([^>]*)>~s', $text, $tags, PREG_SET_ORDER)) {
            foreach ($tags as $tag) {
                $name = strtolower($tag[1]);
                if (!isset(self::TAGKINDS[$name])) {
                    continue;
                }
                // Real URL attributes only (not data-src etc.).
                $hasurl = preg_match_all(
                    '~(?<![\w-])(src|href|data|poster|action|srcset)\s*=\s*(["\']?)([^"\'\s>]+)\2~i',
                    $tag[2],
                    $attrs,
                    PREG_SET_ORDER
                );
                $kind = self::TAGKINDS[$name];
                if (
                    in_array($kind, ['script', 'embed', 'resource'], true) &&
                    preg_match('~\bdata-src\s*=\s*(["\']?)((?:https?:)?//[^"\'\s>]+)\1~i', $tag[2], $deferred) &&
                    preg_match(self::CONSENTMARKERS, $tag[2])
                ) {
                    // Loaded only after consent (two-click solution, consent manager): no automatic transfer.
                    $this->add_ref($courseid, 'consent', html_entity_decode($deferred[2]), $location);
                }
                if (!$hasurl) {
                    continue;
                }
                if ($name === 'link' && !preg_match('~rel\s*=\s*["\']?[^"\'>]*(stylesheet|preload|prefetch|icon)~i', $tag[2])) {
                    $kind = 'link';
                }
                foreach ($attrs as $attr) {
                    if (preg_match('~^(?:https?:)?//~i', $attr[3])) {
                        $this->add_ref($courseid, $kind, html_entity_decode($attr[3]), $location);
                    }
                }
            }
        }
        // CSS references (style attributes / style elements).
        if (preg_match_all('~(?:url\(\s*["\']?|@import\s+["\'])((?:https?:)?//[^"\')\s]+)~i', $text, $m)) {
            foreach ($m[1] as $url) {
                $this->add_ref($courseid, 'resource', html_entity_decode($url), $location);
            }
        }
        // Plain text URLs: only relevant if the media filter turns them into players.
        if ($this->autoembed && isset($this->mediafilter[$courseid])) {
            $plain = strip_tags(preg_replace('~<a\b[^>]*>.*?</a>~is', ' ', $text));
            if (preg_match_all('~https?://[^\s<>"\']+~i', $plain, $m)) {
                foreach ($m[0] as $url) {
                    $this->add_ref($courseid, 'link', html_entity_decode($url), $location);
                }
            }
        }
    }

    /**
     * Scan a record set of texts.
     *
     * @param string $sql Must return courseid and the given fields.
     * @param array $params
     * @param string[] $fields
     * @param callable $locate function(\stdClass $record): ?array returning [label, url] or null to skip.
     */
    protected function scan_sql(string $sql, array $params, array $fields, callable $locate): void {
        global $DB;
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $r) {
            $courseid = (int)$r->courseid;
            if (!isset($this->courses[$courseid])) {
                continue;
            }
            $location = $locate($r);
            if ($location === null) {
                continue;
            }
            foreach ($fields as $field) {
                $this->analyse_text($courseid, $r->$field ?? null, $location);
            }
        }
        $rs->close();
    }

    /**
     * Does a table with the given fields exist?
     *
     * @param string $table
     * @param string[] $fields
     * @return bool
     */
    protected function table_has(string $table, array $fields = []): bool {
        global $DB;
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists($table)) {
            return false;
        }
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Course and section summaries.
     */
    protected function scan_summaries(): void {
        foreach ($this->courses as $courseid => $c) {
            $this->analyse_text($courseid, $c['summary'], [get_string('loc_coursesummary', 'local_privacyscanner'),
                '/course/edit.php?id=' . $courseid]);
            unset($this->courses[$courseid]['summary']);
        }
        $this->scan_sql(
            'SELECT id, course AS courseid, section, name, summary FROM {course_sections}',
            [],
            ['summary'],
            function ($r) {
                return [get_string('loc_section', 'local_privacyscanner', $r->name !== null && $r->name !== '' ?
                    format_string($r->name, true, ['escape' => false]) : $r->section), '/course/editsection.php?id=' . $r->id];
            }
        );
    }

    /**
     * Descriptions (intro) of all activities, including additional activity modules.
     */
    protected function scan_intros(): void {
        global $DB;
        foreach ($DB->get_records('modules', null, 'name', 'id, name') as $mod) {
            if (!$this->table_has($mod->name, ['course', 'name', 'intro'])) {
                continue;
            }
            $cms = $this->cm_map($mod->name);
            if (!$cms) {
                continue;
            }
            $modname = $mod->name;
            $fields = ['intro'];
            // Activity instructions of assignments (since Moodle 4.0).
            if ($modname === 'assign' && $this->table_has('assign', ['activity'])) {
                $fields[] = 'activity';
            }
            $sql = 'SELECT id, course AS courseid, name, ' . implode(', ', $fields) . ' FROM {' . $modname . '}';
            $this->scan_sql($sql, [], $fields, function ($r) use ($cms, $modname) {
                return isset($cms[$r->id]) ? $this->activity_location($modname, $r->name, (int)$cms[$r->id]) : null;
            });
        }
    }

    /**
     * Contents of core activities (pages, books, lessons and optionally user generated content).
     */
    protected function scan_contents(): void {
        $sources = [
            ['page', 'SELECT p.id AS instanceid, p.course AS courseid, p.name, p.content AS text, \'\' AS sub
                        FROM {page} p', false],
            ['book', 'SELECT b.id AS instanceid, b.course AS courseid, b.name, bc.content AS text, bc.title AS sub
                        FROM {book_chapters} bc JOIN {book} b ON b.id = bc.bookid', false],
            ['lesson', 'SELECT l.id AS instanceid, l.course AS courseid, l.name, lp.contents AS text, lp.title AS sub
                          FROM {lesson_pages} lp JOIN {lesson} l ON l.id = lp.lessonid', false],
            ['glossary', 'SELECT g.id AS instanceid, g.course AS courseid, g.name, ge.definition AS text, ge.concept AS sub
                            FROM {glossary_entries} ge JOIN {glossary} g ON g.id = ge.glossaryid', true],
            ['wiki', 'SELECT w.id AS instanceid, w.course AS courseid, w.name, wp.cachedcontent AS text, wp.title AS sub
                        FROM {wiki_pages} wp
                        JOIN {wiki_subwikis} ws ON ws.id = wp.subwikiid
                        JOIN {wiki} w ON w.id = ws.wikiid', true],
            ['forum', 'SELECT f.id AS instanceid, f.course AS courseid, f.name, fp.message AS text, fp.subject AS sub
                         FROM {forum_posts} fp
                         JOIN {forum_discussions} fd ON fd.id = fp.discussion
                         JOIN {forum} f ON f.id = fd.forum', true],
            ['data', 'SELECT d.id AS instanceid, d.course AS courseid, d.name, dc.content AS text, \'\' AS sub
                        FROM {data_content} dc
                        JOIN {data_records} dr ON dr.id = dc.recordid
                        JOIN {data} d ON d.id = dr.dataid', true],
        ];
        foreach ($sources as [$modname, $sql, $isusercontent]) {
            if ($isusercontent && !$this->usercontent) {
                continue;
            }
            if (!$this->table_has($modname)) {
                continue;
            }
            $cms = $this->cm_map($modname);
            if (!$cms) {
                continue;
            }
            $this->scan_sql($sql, [], ['text'], function ($r) use ($cms, $modname) {
                return isset($cms[$r->instanceid]) ?
                    $this->activity_location($modname, $r->name, (int)$cms[$r->instanceid], (string)$r->sub) : null;
            });
        }
    }

    /**
     * Question texts in course and activity question banks.
     */
    protected function scan_questions(): void {
        global $DB;
        if (!$this->table_has('question_bank_entries')) {
            return;
        }
        $sql = 'SELECT q.id, q.name, q.questiontext, q.generalfeedback, qc.contextid
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid';
        $rs = $DB->get_recordset_sql($sql);
        foreach ($rs as $q) {
            $courseid = $this->course_of_context((int)$q->contextid);
            if ($courseid === null) {
                continue;
            }
            $location = [get_string('loc_question', 'local_privacyscanner', format_string($q->name, true, ['escape' => false])),
                '/question/bank/previewquestion/preview.php?id=' . $q->id];
            $this->analyse_text($courseid, $q->questiontext, $location);
            $this->analyse_text($courseid, $q->generalfeedback, $location);
        }
        $rs->close();
    }

    /**
     * HTML blocks and additional blocks with external data flows.
     */
    protected function scan_blocks(): void {
        global $DB;
        $rs = $DB->get_recordset('block_instances', null, '', 'id, blockname, parentcontextid, configdata');
        foreach ($rs as $bi) {
            $courseid = $this->course_of_context((int)$bi->parentcontextid);
            if ($courseid === null || !isset($this->courses[$courseid])) {
                continue;
            }
            $location = [get_string('loc_block', 'local_privacyscanner', $bi->blockname), '/course/view.php?id=' . $courseid];
            if ($bi->blockname === 'html' && !empty($bi->configdata)) {
                $config = unserialize_object(base64_decode($bi->configdata));
                if (isset($config->text)) {
                    $this->analyse_text($courseid, (string)$config->text, $location);
                }
            }
            [$flow, $source] = $this->systemflows['block_' . $bi->blockname] ?? [0, ''];
            if ($flow > 0 && $source === 'addon') {
                $this->courses[$courseid]['extra'][] = ['c' => 'block_flow', 's' => $flow, 'a' => 'flow',
                    'p' => ['name' => 'block_' . $bi->blockname, 'status' => status::flow_label($flow)], 'l' => [$location]];
            }
        }
        $rs->close();
    }

    /**
     * URL activities (embedded or linked).
     */
    protected function scan_url(): void {
        if (!$this->table_has('url', ['externalurl', 'display'])) {
            return;
        }
        $cms = $this->cm_map('url');
        global $DB;
        $rs = $DB->get_recordset('url', null, '', 'id, course, name, externalurl, display');
        foreach ($rs as $r) {
            if (!isset($cms[$r->id])) {
                continue;
            }
            // Display 1 = embed, 2 = in frame (resourcelib constants).
            $kind = in_array((int)$r->display, [1, 2], true) ? 'embed' : 'link';
            $this->add_ref(
                (int)$r->course,
                $kind,
                (string)$r->externalurl,
                $this->activity_location('url', $r->name, (int)$cms[$r->id])
            );
        }
        $rs->close();
    }

    /**
     * External tools (LTI).
     */
    protected function scan_lti(): void {
        global $DB;
        if (!$this->table_has('lti')) {
            return;
        }
        $cms = $this->cm_map('lti');
        $types = $DB->get_records('lti_types', null, '', 'id, name, baseurl');
        $typeconfig = [];
        $rs = $DB->get_recordset_select(
            'lti_types_config',
            "name IN ('sendname', 'sendemailaddr')",
            null,
            '',
            'id, typeid, name, value'
        );
        foreach ($rs as $tc) {
            $typeconfig[(int)$tc->typeid][$tc->name] = (int)$tc->value;
        }
        $rs->close();

        $rs = $DB->get_recordset('lti', null, '', 'id, course, name, typeid, toolurl, securetoolurl, ' .
            'instructorchoicesendname, instructorchoicesendemailaddr');
        foreach ($rs as $l) {
            if (!isset($cms[$l->id]) || !isset($this->courses[(int)$l->course])) {
                continue;
            }
            $url = $l->securetoolurl ?: $l->toolurl;
            $typeid = (int)$l->typeid;
            if (!$url && $typeid && isset($types[$typeid])) {
                $url = $types[$typeid]->baseurl;
            }
            $host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
            // Value 1 = always, 2 = delegate to teacher, 0 = never.
            $send = function (string $what, $instancevalue) use ($typeid, $typeconfig) {
                $value = $typeid ? ($typeconfig[$typeid][$what] ?? 2) : 2;
                return $value == 1 || ($value == 2 && !empty($instancevalue));
            };
            $name = $send('sendname', $l->instructorchoicesendname);
            $email = $send('sendemailaddr', $l->instructorchoicesendemailaddr);
            [$level, $cat] = $host ? rules::classify_domain($host) : [status::WARN, 'unknown'];
            if ($level === rules::IGNORE) {
                $sev = status::OK;
            } else {
                $sev = $level >= status::CRIT ? status::CRIT : status::WARN;
            }
            $personal = [];
            if ($name) {
                $personal[] = get_string('lti_name', 'local_privacyscanner');
            }
            if ($email) {
                $personal[] = get_string('lti_email', 'local_privacyscanner');
            }
            $this->courses[(int)$l->course]['lti'][] = [
                'name' => $l->name, 'host' => $host, 'sev' => $sev, 'cat' => $level === rules::IGNORE ? 'ignore' : $cat,
                'tool' => $typeid && isset($types[$typeid]) ? $types[$typeid]->name : '',
                'personal' => $personal,
                'location' => $this->activity_location('lti', $l->name, (int)$cms[$l->id]),
            ];
        }
        $rs->close();
    }

    /**
     * SCORM packages loaded from external sources.
     */
    protected function scan_scorm(): void {
        global $DB;
        if (!$this->table_has('scorm', ['scormtype', 'reference'])) {
            return;
        }
        $cms = $this->cm_map('scorm');
        $rs = $DB->get_recordset_select('scorm', "scormtype <> 'local'", null, '', 'id, course, name, scormtype, reference');
        foreach ($rs as $s) {
            if (isset($cms[$s->id])) {
                $this->add_ref(
                    (int)$s->course,
                    'embed',
                    (string)$s->reference,
                    $this->activity_location('scorm', $s->name, (int)$cms[$s->id])
                );
            }
        }
        $rs->close();
    }

    /**
     * BigBlueButton activities (data flow to the configured server).
     */
    protected function scan_bigbluebutton(): void {
        global $CFG;
        $server = '';
        if (class_exists('\mod_bigbluebuttonbn\local\config')) {
            try {
                $server = (string)\mod_bigbluebuttonbn\local\config::get('server_url');
            } catch (\Throwable $e) {
                $server = '';
            }
        }
        if ($server === '' && !empty($CFG->bigbluebuttonbn_server_url)) {
            $server = $CFG->bigbluebuttonbn_server_url;
        }
        $host = strtolower((string)parse_url($server, PHP_URL_HOST));
        [$level] = $host ? rules::classify_domain($host) : [status::WARN];
        $sev = $level === rules::IGNORE ? status::OK : ($level >= status::CRIT ? status::CRIT : status::WARN);
        foreach ($this->courses as $courseid => $c) {
            if (!empty($c['modules']['bigbluebuttonbn'])) {
                $this->courses[$courseid]['extra'][] = ['c' => 'bigbluebutton', 's' => $sev, 'a' => 'flow',
                    'p' => ['count' => $c['modules']['bigbluebuttonbn'], 'host' => $host ?: '-']];
            }
        }
    }

    /**
     * Paid enrolments (payment providers).
     */
    protected function scan_enrol(): void {
        global $DB;
        $rs = $DB->get_recordset_select('enrol', "status = 0 AND enrol IN ('paypal', 'fee')", null, '', 'id, courseid, enrol');
        foreach ($rs as $e) {
            if (isset($this->courses[(int)$e->courseid])) {
                $this->courses[(int)$e->courseid]['extra'][] = ['c' => 'enrol_payment', 's' => status::WARN, 'a' => 'flow',
                    'p' => get_string('pluginname', 'enrol_' . $e->enrol),
                    'l' => [[get_string('loc_enrol', 'local_privacyscanner'), '/enrol/instances.php?id=' . $e->courseid]]];
            }
        }
        $rs->close();
    }

    /**
     * People whose contributions in a course are visible to other participants (forum posts, glossary entries,
     * database entries, wiki pages): course id => number of authors.
     *
     * @return int[]
     */
    protected function content_authors(): array {
        global $DB;
        $queries = [
            'forum' => 'SELECT DISTINCT f.course AS courseid, p.userid
                          FROM {forum_posts} p
                          JOIN {forum_discussions} fd ON fd.id = p.discussion
                          JOIN {forum} f ON f.id = fd.forum
                         WHERE f.type <> \'news\'',
            'glossary' => 'SELECT DISTINCT g.course AS courseid, ge.userid
                             FROM {glossary_entries} ge
                             JOIN {glossary} g ON g.id = ge.glossaryid',
            'data' => 'SELECT DISTINCT d.course AS courseid, dr.userid
                         FROM {data_records} dr
                         JOIN {data} d ON d.id = dr.dataid',
            'wiki' => 'SELECT DISTINCT w.course AS courseid, wp.userid
                         FROM {wiki_pages} wp
                         JOIN {wiki_subwikis} ws ON ws.id = wp.subwikiid
                         JOIN {wiki} w ON w.id = ws.wikiid',
        ];
        $authors = [];
        foreach ($queries as $mod => $sql) {
            if (!$this->table_has($mod)) {
                continue;
            }
            $rs = $DB->get_recordset_sql($sql);
            foreach ($rs as $r) {
                if (isset($this->courses[(int)$r->courseid])) {
                    $authors[(int)$r->courseid][(int)$r->userid] = true;
                }
            }
            $rs->close();
        }
        return array_map('count', $authors);
    }

    /**
     * Access to the courses: guest access, self enrolment without key, overrides for guests or all logged-in people,
     * privileged roles of the guest account. Relevant above all where contributions of participants are visible.
     */
    protected function scan_access(): void {
        global $DB, $CFG;
        $authors = $this->content_authors();
        $anonymous = access_scanner::anonymous_guests();
        $openregistration = !empty($CFG->registerauth) && trim((string)($CFG->allowemailaddresses ?? '')) === '';
        $guestenabled = enrol_is_enabled('guest');
        $selfenabled = enrol_is_enabled('self');
        $now = $this->now ?: time();
        $add = function (int $courseid, string $code, int $sev, array $params, array $location) {
            $this->courses[$courseid]['extra'][] = ['c' => $code, 's' => $sev, 'a' => $sev > 0 ? 'access' : 'info',
                'p' => $params, 'l' => [$location]];
        };
        $enrolloc = function (int $courseid) {
            return [get_string('loc_enrol', 'local_privacyscanner'), '/enrol/instances.php?id=' . $courseid];
        };
        foreach ($this->courses as $courseid => $c) {
            $this->courses[$courseid]['authors'] = $authors[$courseid] ?? 0;
        }

        // Guest access and self enrolment of visible courses.
        $rs = $DB->get_recordset_select(
            'enrol',
            "status = 0 AND enrol IN ('guest', 'self')",
            null,
            '',
            'id, courseid, enrol, password, customint6, enrolstartdate, enrolenddate'
        );
        foreach ($rs as $e) {
            $courseid = (int)$e->courseid;
            if (!isset($this->courses[$courseid])) {
                continue;
            }
            $c = $this->courses[$courseid];
            if (!$c['visible'] || !$c['catvisible']) {
                // Hidden courses cannot be entered by guests or by self enrolment.
                continue;
            }
            $n = (int)($c['authors'] ?? 0);
            $params = ['authors' => $n];
            if ($e->enrol === 'guest' && $guestenabled) {
                if ((string)$e->password !== '') {
                    $add($courseid, 'access_guest_password', $n ? status::WARN : status::OK, $params, $enrolloc($courseid));
                } else if ($anonymous) {
                    $add(
                        $courseid,
                        $n ? 'access_guest_public' : 'access_guest_open',
                        $n ? status::CRIT : status::OK,
                        $params,
                        $enrolloc($courseid)
                    );
                } else {
                    $add(
                        $courseid,
                        $n ? 'access_guest_registered' : 'access_guest_open',
                        $n ? status::WARN : status::OK,
                        $params,
                        $enrolloc($courseid)
                    );
                }
            } else if ($e->enrol === 'self' && $selfenabled && (string)$e->password === '' && (int)$e->customint6 === 1) {
                $open = (!$e->enrolstartdate || $e->enrolstartdate <= $now) && (!$e->enrolenddate || $e->enrolenddate > $now);
                if (!$open) {
                    continue;
                }
                $code = $openregistration ? 'access_self_public' : 'access_self_registered';
                $add($courseid, $code, $n ? status::WARN : status::OK, $params, $enrolloc($courseid));
            }
        }
        $rs->close();

        // Overrides that give guests, all logged-in people or front page visitors risky capabilities in a course.
        foreach (access_scanner::open_roles() as $key => [$roleid, $archetype]) {
            $rs = $DB->get_recordset_sql(
                'SELECT DISTINCT rc.contextid
                                            FROM {role_capabilities} rc
                                            JOIN {context} ctx ON ctx.id = rc.contextid
                                           WHERE rc.roleid = :roleid AND rc.permission = :allow
                                                 AND ctx.contextlevel IN (:course, :module, :block)',
                ['roleid' => $roleid, 'allow' => CAP_ALLOW, 'course' => CONTEXT_COURSE, 'module' => CONTEXT_MODULE,
                'block' => CONTEXT_BLOCK]
            );
            foreach ($rs as $r) {
                $courseid = $this->course_of_context((int)$r->contextid);
                if (!$courseid || !isset($this->courses[$courseid])) {
                    continue;
                }
                $caps = access_scanner::risky_caps($roleid, $archetype, (int)$r->contextid);
                $list = $key === 'user' ? $caps['severe'] : array_merge($caps['severe'], $caps['personal']);
                if ($list) {
                    $add(
                        $courseid,
                        'access_override_caps',
                        access_scanner::severity($list, $key),
                        ['role' => role_get_name(
                            $DB->get_record('role', ['id' => $roleid]),
                            null,
                            ROLENAME_ORIGINAL
                        ), 'caps' => access_scanner::cap_list($list), 'count' => count($list)],
                        [get_string('access_loc_permissions', 'local_privacyscanner'),
                        '/admin/roles/permissions.php?contextid=' . $r->contextid]
                    );
                }
            }
            $rs->close();
        }

        // Privileged roles of the guest account in courses.
        $guest = (int)($CFG->siteguest ?? 0);
        if ($guest) {
            [$insql, $params] = $DB->get_in_or_equal(access_scanner::PRIVILEGED, SQL_PARAMS_NAMED);
            $params['guest'] = $guest;
            $rs = $DB->get_recordset_sql("SELECT ra.id, ra.contextid, r.shortname
                                            FROM {role_assignments} ra
                                            JOIN {role} r ON r.id = ra.roleid
                                           WHERE ra.userid = :guest AND r.archetype $insql", $params);
            foreach ($rs as $ra) {
                $courseid = $this->course_of_context((int)$ra->contextid);
                if ($courseid && isset($this->courses[$courseid])) {
                    $add(
                        $courseid,
                        'access_guest_admin',
                        status::CRIT,
                        ['role' => $ra->shortname],
                        [get_string('access_loc_roles', 'local_privacyscanner'),
                        '/admin/roles/assign.php?contextid=' . $ra->contextid]
                    );
                }
            }
            $rs->close();
        }

        // Visibility (information only).
        foreach ($this->courses as $courseid => $c) {
            if (!$c['visible'] || !$c['catvisible']) {
                $this->courses[$courseid]['extra'][] = ['c' => 'access_hidden', 's' => status::OK, 'a' => 'info',
                    'p' => ['persons' => $c['persons']]];
            } else if ($c['enddate'] && $c['enddate'] < $now) {
                $this->courses[$courseid]['extra'][] = ['c' => 'access_ended', 's' => status::OK, 'a' => 'info',
                    'p' => ['date' => userdate($c['enddate'], get_string('strftimedatefullshort', 'langconfig')),
                        'persons' => $c['persons']]];
            }
        }
    }

    /**
     * Use of additional activity modules rated with external data flows in the latest system scan.
     */
    protected function scan_module_usage(): void {
        foreach ($this->courses as $courseid => $c) {
            foreach ($c['modules'] as $modname => $count) {
                if (in_array($modname, self::HANDLEDMODULES, true)) {
                    continue;
                }
                [$flow, $source] = $this->systemflows['mod_' . $modname] ?? [0, ''];
                if ($flow > 0 && $source === 'addon') {
                    $this->courses[$courseid]['extra'][] = ['c' => 'module_flow', 's' => $flow, 'a' => 'flow',
                        'p' => ['name' => $this->modname($modname), 'component' => 'mod_' . $modname, 'count' => $count,
                            'status' => status::flow_label($flow)]];
                }
            }
        }
    }

    /**
     * Build the result record of a course.
     *
     * @param int $scanid
     * @param int $courseid
     * @param array $c
     * @return \stdClass
     */
    protected function build_result(int $scanid, int $courseid, array $c): \stdClass {
        $findings = [];
        $domains = [];
        $embeds = 0;
        uasort($c['refs'], function ($a, $b) {
            return [$b['sev'], $b['count']] <=> [$a['sev'], $a['count']];
        });
        foreach ($c['refs'] as $ref) {
            $f = ['c' => 'ref_' . $ref['kind'], 's' => $ref['sev'], 'a' => $ref['sev'] > 0 ? 'flow' : 'info',
                'p' => ['domain' => $ref['domain'], 'cat' => $ref['cat'], 'count' => $ref['count']],
                'l' => $ref['locations']];
            if ($ref['mode'] !== '') {
                $f['p']['mode'] = $ref['mode'];
            }
            if ($ref['visible'] === 0 && $ref['sev'] > 0) {
                // Only in hidden activities or sections: participants do not load it (only potential).
                $f['x'] = 1;
                $f['xr'] = 'hiddencontent';
            }
            $findings[] = $f;
            if ($ref['kind'] !== 'link' && $ref['kind'] !== 'consent') {
                $embeds += $ref['count'];
                if (!isset($domains[$ref['domain']])) {
                    $domains[$ref['domain']] = ['level' => $ref['level'], 'cat' => $ref['cat'], 'count' => 0,
                        'kinds' => []];
                }
                $domains[$ref['domain']]['count'] += $ref['count'];
                $domains[$ref['domain']]['kinds'][$ref['kind']] = true;
            }
        }
        foreach ($c['lti'] as $lti) {
            $code = $lti['personal'] ? 'lti_personal' : 'lti';
            $findings[] = ['c' => $code, 's' => $lti['sev'], 'a' => $lti['sev'] > 0 ? 'flow' : 'info',
                'p' => ['name' => $lti['name'], 'host' => $lti['host'] ?: '-', 'cat' => $lti['cat'],
                    'personal' => implode(', ', $lti['personal'])],
                'l' => [$lti['location']]];
        }
        foreach ($c['extra'] as $extra) {
            $findings[] = $extra;
        }
        foreach ($findings as &$f) {
            // Data flows that only occur in hidden activities or sections are only potential.
            if ($f['a'] === 'flow' && empty($f['x']) && !empty($f['l']) && strpos($f['c'], 'ref_') !== 0) {
                $hidden = true;
                foreach ($f['l'] as $loc) {
                    if (!is_array($loc) || !$this->is_hidden($loc)) {
                        $hidden = false;
                        break;
                    }
                }
                if ($hidden) {
                    $f['x'] = 1;
                    $f['xr'] = 'hiddencontent';
                }
            }
        }
        unset($f);
        if (!$this->hassystemscan) {
            $findings[] = ['c' => 'nosystemscan', 's' => status::OK, 'a' => 'info', 'p' => null];
        }
        usort($findings, function ($a, $b) {
            return $b['s'] <=> $a['s'];
        });
        $flow = status::OK;
        $access = status::OK;
        foreach ($findings as $f) {
            if (!empty($f['x'])) {
                continue;
            }
            if ($f['a'] === 'flow') {
                $flow = max($flow, (int)$f['s']);
            } else if ($f['a'] === 'access') {
                $access = max($access, (int)$f['s']);
            }
        }
        foreach ($domains as &$domain) {
            $domain['kinds'] = array_keys($domain['kinds']);
        }
        unset($domain);
        $details = [
            'findings' => $findings,
            'domains' => $domains,
            'modules' => $c['modules'],
            'stats' => ['texts' => $c['texts'], 'usercontent' => $this->usercontent, 'autoembed' => $this->autoembed],
            'access' => ['authors' => (int)($c['authors'] ?? 0), 'catvisible' => (int)$c['catvisible'],
                'enddate' => (int)$c['enddate'], 'personbasis' => $this->personbasis],
        ];
        return (object)[
            'scanid' => $scanid,
            'courseid' => $courseid,
            'coursename' => \core_text::substr($c['fullname'], 0, 254),
            'shortname' => \core_text::substr($c['shortname'], 0, 254),
            'categoryid' => $c['categoryid'],
            'categoryname' => \core_text::substr($c['categoryname'], 0, 254),
            'visible' => $c['visible'],
            'startdate' => $c['startdate'],
            'participants' => $c['participants'],
            'persons' => (int)$c['persons'],
            'activities' => $c['activities'],
            'embeds' => $embeds,
            'domaincount' => count($domains),
            'lticount' => count($c['lti']),
            'privacystatus' => $access,
            'flowstatus' => $flow,
            'findingscount' => risk::count($findings),
            'risk' => risk::load($findings),
            'score' => score::compute(max($flow, $access), risk::load($findings)),
            'details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ];
    }
}
