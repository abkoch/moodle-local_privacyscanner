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
 * Deep scan of a single component (PRO).
 *
 * 1. Extended code analysis: all files that can run in production (including third-party libraries, built
 *    JavaScript, JSON, SVG and XML), without file limits.
 * 2. Hidden addresses: literal strings that are encoded or split are decoded (see deobfuscator); nothing is executed.
 * 3. Configured targets: host names in the stored settings of the component (read only; values are not shown).
 * 4. Role simulation: the page output code of the component (output hooks, legacy page callbacks, block content,
 *    text filters) is executed for a guest, an authenticated user, a student, a teacher and a manager. This is code that
 *    Moodle runs on every page view anyway. Everything happens inside a database transaction that is always rolled
 *    back; temporary users and role assignments only exist inside it. During the simulation e-mails are disabled and
 *    connections through Moodle's HTTP client are routed to a non-existing local proxy, so no data leaves the server.
 *    The number of rows of central tables is compared before and after the simulation.
 *
 * Results are shown separately on the component page and do not change the regular rating.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class deepscan {
    /** @var string[] Simulated roles: key => role archetype ('' = no role assignment). */
    public const ROLES = [
        'guest' => '',
        'user' => '',
        'student' => 'student',
        'teacher' => 'editingteacher',
        'manager' => 'manager',
    ];

    /** @var string[] Output hooks whose callbacks of the component are executed. */
    public const HOOKS = [
        '\core\hook\output\before_http_headers',
        '\core\hook\output\before_standard_head_html_generation',
        '\core\hook\output\before_standard_top_of_body_html_generation',
        '\core\hook\output\after_standard_main_region_html_generation',
        '\core\hook\output\before_standard_footer_html_generation',
        '\core\hook\output\before_footer_html_generation',
    ];

    /** @var string[] Legacy lib.php page callbacks. */
    public const CALLBACKS = ['before_http_headers', 'before_standard_html_head', 'before_standard_top_of_body_html',
        'before_footer'];

    /** @var string[] Tables whose row counts are compared before and after the simulation. */
    public const CHECKTABLES = ['user', 'role_assignments', 'block_instances', 'logstore_standard_log', 'task_adhoc',
        'notifications', 'messages', 'config', 'config_plugins', 'files', 'sessions'];

    /** @var string Sample text for text filters during the current simulation (see filter_sample()). */
    protected static $filtersample = '';

    /** @var \stdClass|null Real user during a running simulation (restored on shutdown after a fatal error). */
    protected static $saveduser = null;

    /** @var int Number of deep scans kept per component. */
    public const KEEP = 5;

    /**
     * Run a deep scan of a component and store the result.
     *
     * @param string $component
     * @param int $userid User who started the scan.
     * @return int Id of the stored result.
     */
    public static function run(string $component, int $userid): int {
        global $DB;
        \core_php_time_limit::raise(900);
        raise_memory_limit(MEMORY_HUGE);

        $scanner = new scanner();
        $c = null;
        foreach ($scanner->get_components() as $candidate) {
            if ($candidate['component'] === $component) {
                $c = $candidate;
                break;
            }
        }
        if (!$c) {
            throw new \moodle_exception('invalidcomponent', 'local_privacyscanner', '', $component);
        }
        $std = $c['source'] !== 'addon';
        $started = time();
        $normal = $scanner->analyse($c);

        $deepscanner = new scanner();
        $deepscanner->get_components();
        $deepscanner->set_deep(true);
        $deep = $deepscanner->analyse($c);

        $d = [
            'component' => $component,
            'displayname' => $c['displayname'],
            'source' => $c['source'],
            'normal' => ['privacystatus' => $normal['privacystatus'], 'flowstatus' => $normal['flowstatus'],
                'files' => $normal['details']['stats']['files']],
            'deep' => ['privacystatus' => $deep['privacystatus'], 'flowstatus' => $deep['flowstatus'],
                'files' => $deep['details']['stats']['files'], 'skipped' => $deep['details']['stats']['skipped']],
            'findings' => [],
            // Explicit acceptance of the remaining risks (web form checkbox or CLI option --accept-risk).
            'riskaccepted' => ['userid' => $userid, 'time' => $started],
        ];
        $add = function (string $code, int $sev, array $params, array $locations = []) use (&$d) {
            $f = ['c' => $code, 's' => $sev, 'a' => $sev > 0 ? 'flow' : 'info', 'p' => $params];
            if ($locations) {
                $f['l'] = $locations;
            }
            $d['findings'][] = $f;
        };

        // 1. Extended code analysis: addresses and patterns that the regular scan did not see.
        $ndomains = $normal['details']['domains'];
        foreach ($deep['details']['domains'] as $domain => $info) {
            $risk = risk::recipient($info['cat']) * risk::usage($info['use'], $info['cat']);
            $params = ['domain' => $domain, 'cat' => $info['cat'], 'use' => $info['use'], 'count' => $info['count']];
            if (!isset($ndomains[$domain])) {
                $add('deep_domain', risk::status($risk, $std), $params, $info['locations']);
            } else if (risk::usage($info['use']) > risk::usage($ndomains[$domain]['use'] ?? 'reference')) {
                $params['before'] = $ndomains[$domain]['use'] ?? 'reference';
                $add('deep_stronger', risk::status($risk, $std), $params, $info['locations']);
            }
        }
        foreach ($deep['details']['patterns'] as $code => $info) {
            if (
                !isset($normal['details']['patterns'][$code]) && in_array($code, ['risk_obfuscation', 'risk_eval', 'risk_exec',
                    'js_beacon', 'risk_fingerprint', 'html_recaptcha'], true)
            ) {
                $add(
                    'deep_pattern',
                    $code === 'risk_obfuscation' || $code === 'js_beacon' ? status::CRIT : status::WARN,
                    ['pattern' => $code, 'count' => $info['count']],
                    $info['locations']
                );
            }
        }

        // 2. Hidden addresses.
        $seen = [];
        foreach ($deep['details']['decoded'] as $entry) {
            [$level, $cat] = rules::classify_domain($entry['host']);
            if ($level === rules::IGNORE && $cat !== 'allowed') {
                continue;
            }
            $key = $entry['host'] . '|' . $entry['method'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            // Hiding an address is suspicious in itself: at least orange unless the domain is allowed.
            $sev = $cat === 'allowed' ? status::OK :
                max(status::WARN, risk::status(risk::recipient($cat) * risk::usage('reference', $cat)));
            $add(
                'deep_decoded',
                $sev,
                ['domain' => $entry['host'], 'cat' => $cat, 'method' => $entry['method']],
                [[$entry['file'], $entry['line']]]
            );
        }

        // 3. Configured targets.
        foreach (self::config_targets($component) as [$setting, $host]) {
            [$level, $cat] = rules::classify_domain($host);
            if ($level === rules::IGNORE && $cat !== 'allowed') {
                continue;
            }
            $sev = $cat === 'allowed' ? status::OK : risk::status(risk::recipient($cat) * risk::usage('request', $cat), $std);
            $add('deep_config', $sev, ['domain' => $host, 'cat' => $cat, 'setting' => $setting]);
        }

        // 4. Role simulation.
        $d['simulation'] = self::simulate($c);
        $known = $deep['details']['domains'] + ($deep['details']['allowed'] ?? []);
        foreach ($d['simulation']['hosts'] ?? [] as $host => $info) {
            $params = ['domain' => $host, 'cat' => $info['cat'], 'use' => $info['use'], 'roles' => implode(', ', $info['roles'])];
            if (isset($known[$host]) && risk::usage($info['use']) <= risk::usage($known[$host]['use'] ?? 'reference')) {
                // Already found by the code analysis: the simulation confirms it.
                $add('deep_confirmed', status::OK, $params);
                continue;
            }
            $sev = $info['cat'] === 'allowed' ? status::OK :
                risk::status(risk::recipient($info['cat']) * risk::usage($info['use'], $info['cat']), $std);
            $add('deep_runtime', $sev, $params);
        }

        usort($d['findings'], function ($a, $b) {
            return $b['s'] <=> $a['s'];
        });
        $count = count(array_filter($d['findings'], function ($f) {
            return $f['s'] > 0;
        }));
        $worst = 0;
        foreach ($d['findings'] as $f) {
            $worst = max($worst, (int)$f['s']);
        }
        $id = $DB->insert_record('local_privacyscanner_deep', (object)[
            'component' => $component,
            'userid' => $userid,
            'timestarted' => $started,
            'timefinished' => time(),
            'status' => $worst,
            'findingscount' => $count,
            'details' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ]);
        self::cleanup($component);
        return $id;
    }

    /**
     * Keep only the latest deep scans of a component.
     *
     * @param string $component
     */
    protected static function cleanup(string $component): void {
        global $DB;
        $ids = array_keys($DB->get_records('local_privacyscanner_deep', ['component' => $component], 'id DESC', 'id'));
        $old = array_slice($ids, self::KEEP);
        if ($old) {
            $DB->delete_records_list('local_privacyscanner_deep', 'id', $old);
        }
    }

    /**
     * Host names in the stored settings of a component. Only host and setting name are returned, never the value.
     *
     * @param string $component
     * @return array of [setting, host]
     */
    public static function config_targets(string $component): array {
        global $DB;
        $records = $DB->get_records('config_plugins', ['plugin' => $component], 'name', 'id, name, value');
        $out = [];
        foreach ($records as $r) {
            $ownlists = ['ignoredomains', 'moderatedomains', 'criticaldomains'];
            if ($component === 'local_privacyscanner' && in_array($r->name, $ownlists, true)) {
                // The scanner's own domain lists are classifications, not servers that are contacted.
                continue;
            }
            $value = trim((string)$r->value);
            if ($value === '' || strlen($value) > 65535) {
                continue;
            }
            $hosts = deobfuscator::hosts($value);
            // A bare host name only counts in settings whose name indicates a server address (not e.g. an app id).
            if (
                !$hosts && preg_match('~url|host|server|domain|endpoint|site|api|proxy~i', $r->name) &&
                    preg_match('~^([a-z0-9][a-z0-9.-]*\.[a-z]{2,24})(?::\d+)?/?$~i', $value, $m)
            ) {
                $hosts = [strtolower($m[1])];
            }
            foreach ($hosts as $host) {
                if (rules::plausible_host($host)) {
                    $out[$r->name . '|' . $host] = [$r->name, $host];
                }
            }
        }
        return array_values($out);
    }

    /**
     * Callbacks of a component for the output hooks.
     *
     * @param string $component
     * @return array of [hookclass, callable]
     */
    public static function hook_callbacks(string $component): array {
        $out = [];
        if (!class_exists('\core\hook\manager')) {
            return $out;
        }
        $manager = \core\hook\manager::get_instance();
        foreach (self::HOOKS as $hook) {
            if (!class_exists($hook)) {
                continue;
            }
            foreach ($manager->get_callbacks_for_hook(ltrim($hook, '\\')) as $definition) {
                if (($definition['component'] ?? '') === $component && empty($definition['disabled'])) {
                    $out[] = [$hook, $definition['callback']];
                }
            }
        }
        return $out;
    }

    /**
     * Execute the page output code of a component for several roles, inside a transaction that is rolled back.
     *
     * @param array $c Component.
     * @return array ['status' => done|skipped|failed, 'reason', 'executed', 'roles', 'hosts', 'dbcheck']
     */
    public static function simulate(array $c): array {
        global $DB, $CFG, $USER, $PAGE, $OUTPUT;
        $component = $c['component'];
        $result = ['status' => 'skipped', 'reason' => '', 'executed' => [], 'roles' => [], 'hosts' => [], 'dbcheck' => []];

        $hooks = self::hook_callbacks($component);
        $callbacks = [];
        if ($c['source'] !== 'core') {
            foreach (self::CALLBACKS as $name) {
                if (component_callback_exists($component, $name)) {
                    $callbacks[] = $name;
                }
            }
        }
        $isblock = $c['type'] === 'block';
        $filterclass = $c['type'] === 'filter' ? self::filter_class($c['name']) : null;
        self::$filtersample = $filterclass ? self::filter_sample() : '';
        foreach ($hooks as [$hook, $callback]) {
            $result['executed'][] = (is_string($callback) ? $callback : 'callback') . ' (' . $hook . ')';
        }
        foreach ($callbacks as $name) {
            $result['executed'][] = $component . '_' . $name . '()';
        }
        if ($isblock) {
            $result['executed'][] = 'block_' . $c['name'] . '::get_content()';
        }
        if ($filterclass) {
            $result['executed'][] = $filterclass . '::filter()';
        }
        if (!$result['executed']) {
            $result['reason'] = 'nooutput';
            return $result;
        }
        if ($DB->is_transaction_started()) {
            $result['reason'] = 'transaction';
            return $result;
        }

        $before = self::row_counts();
        $saved = ['user' => $USER, 'page' => $PAGE, 'output' => $OUTPUT];
        $savedcfg = [];
        $safecfg = ['noemailever' => true, 'proxyhost' => '127.0.0.1', 'proxyport' => 9, 'proxytype' => 'HTTP',
            'proxybypass' => '', 'proxyuser' => '', 'proxypassword' => ''];
        foreach ($safecfg as $key => $value) {
            $savedcfg[$key] = $CFG->$key ?? null;
            $CFG->$key = $value;
        }
        // If PHP stops with a fatal error during the simulation, the database rolls back the open transaction by itself;
        // this shutdown callback restores the real user before Moodle writes the session.
        self::$saveduser = $saved['user'];
        \core_shutdown_manager::register_function([self::class, 'restore_user_on_shutdown']);
        $transaction = $DB->start_delegated_transaction();
        try {
            $site = get_site();
            $sitecontext = \context_course::instance($site->id);
            $blockrecord = null;
            if ($isblock) {
                $blockrecord = (object)[
                    'blockname' => $c['name'], 'parentcontextid' => $sitecontext->id, 'showinsubcontexts' => 0,
                    'requiredbytheme' => 0, 'pagetypepattern' => 'site-index', 'subpagepattern' => null,
                    'defaultregion' => 'side-pre', 'defaultweight' => 0, 'configdata' => '', 'timecreated' => time(),
                    'timemodified' => time(),
                ];
                $blockrecord->id = $DB->insert_record('block_instances', $blockrecord);
            }
            foreach (self::ROLES as $role => $archetype) {
                self::require_transaction();
                $result['roles'][$role] = self::simulate_role(
                    $role,
                    $archetype,
                    $c,
                    $hooks,
                    $callbacks,
                    $blockrecord,
                    $filterclass,
                    $sitecontext
                );
            }
            $result['status'] = 'done';
        } catch (\Throwable $e) {
            $result['status'] = 'failed';
            $result['reason'] = get_class($e) . ': ' . $e->getMessage();
            if (!$DB->is_transaction_started()) {
                // The component's code ended the transaction (e.g. by a failing transaction of its own): the
                // simulation was stopped immediately.
                $result['reason'] = 'transactionlost';
            }
        } finally {
            try {
                $transaction->rollback(new \moodle_exception('deep_rollback', 'local_privacyscanner'));
            } catch (\Throwable $e) {
                // Expected: rollback() rethrows the given exception after rolling back.
                unset($e);
            }
            \core\session\manager::set_user($saved['user']);
            self::$saveduser = null;
            $PAGE = $saved['page'];
            $OUTPUT = $saved['output'];
            foreach ($savedcfg as $key => $value) {
                if ($value === null) {
                    unset($CFG->$key);
                } else {
                    $CFG->$key = $value;
                }
            }
            if (function_exists('accesslib_clear_all_caches')) {
                accesslib_clear_all_caches(false);
            }
        }
        $after = self::row_counts();
        foreach ($before as $table => $n) {
            $result['dbcheck'][$table] = $n === $after[$table];
        }

        // Addresses in the generated output.
        $hosts = [];
        foreach ($result['roles'] as $role => $info) {
            foreach ($info['hosts'] as $host => $hinfo) {
                if (!isset($hosts[$host])) {
                    $hosts[$host] = ['cat' => $hinfo['cat'], 'use' => $hinfo['use'], 'roles' => []];
                }
                if (risk::usage($hinfo['use']) > risk::usage($hosts[$host]['use'])) {
                    $hosts[$host]['use'] = $hinfo['use'];
                }
                $hosts[$host]['roles'][] = $role;
            }
        }
        $result['hosts'] = $hosts;
        return $result;
    }

    /**
     * Simulate one role.
     *
     * @param string $role
     * @param string $archetype
     * @param array $c
     * @param array $hooks
     * @param array $callbacks
     * @param \stdClass|null $blockrecord
     * @param string|null $filterclass
     * @param \context_course $sitecontext
     * @return array ['bytes' => int, 'hosts' => array, 'errors' => string[]]
     */
    protected static function simulate_role(
        string $role,
        string $archetype,
        array $c,
        array $hooks,
        array $callbacks,
        ?\stdClass $blockrecord,
        ?string $filterclass,
        \context_course $sitecontext
    ): array {
        global $DB, $CFG, $PAGE, $OUTPUT;
        $errors = [];
        if ($role === 'guest') {
            $user = guest_user();
        } else {
            $id = $DB->insert_record('user', (object)[
                'auth' => 'nologin', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
                'username' => 'local_privacyscanner_sim_' . $role . '_' . random_string(8), 'password' => '',
                'firstname' => 'Simulation', 'lastname' => $role, 'email' => 'simulation@invalid.invalid',
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            if ($archetype !== '') {
                $roles = get_archetype_roles($archetype);
                if ($roles) {
                    $context = $archetype === 'manager' ? \context_system::instance() : $sitecontext;
                    $DB->insert_record('role_assignments', (object)[
                        'roleid' => reset($roles)->id, 'contextid' => $context->id, 'userid' => $id,
                        'timemodified' => time(), 'modifierid' => 0, 'component' => '', 'itemid' => 0, 'sortorder' => 0,
                    ]);
                }
            }
            $user = get_complete_user_data('id', $id);
        }
        if (function_exists('accesslib_clear_all_caches')) {
            accesslib_clear_all_caches(false);
        }
        \core\session\manager::set_user($user);
        $PAGE = new \moodle_page();
        $PAGE->set_course(get_site());
        $PAGE->set_url('/');
        $PAGE->set_pagelayout('frontpage');
        $PAGE->set_pagetype('site-index');
        $OUTPUT = $PAGE->get_renderer('core');

        // Baseline: what an empty page of the same kind requests anyway (e.g. JavaScript of Moodle itself).
        $baseline = self::requirements_code($PAGE, $OUTPUT);

        $html = '';
        $level = ob_get_level();
        ob_start();
        try {
            foreach ($hooks as [$hookclass, $callback]) {
                try {
                    $hook = new $hookclass($OUTPUT);
                    call_user_func($callback, $hook);
                    if (method_exists($hook, 'get_output')) {
                        $html .= $hook->get_output();
                    }
                } catch (\Throwable $e) {
                    $errors[] = $hookclass . ': ' . $e->getMessage();
                }
                self::require_transaction();
            }
            foreach ($callbacks as $name) {
                try {
                    $html .= (string)component_callback($c['component'], $name, [], '');
                } catch (\Throwable $e) {
                    $errors[] = $name . ': ' . $e->getMessage();
                }
                self::require_transaction();
            }
            if ($blockrecord) {
                try {
                    $block = block_instance($c['name'], $blockrecord, $PAGE);
                    if ($block) {
                        $content = $block->get_content();
                        if ($content) {
                            $html .= (string)($content->text ?? '') . (string)($content->footer ?? '');
                            if (!empty($content->items)) {
                                $html .= implode(' ', array_map('strval', (array)$content->items));
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'block: ' . $e->getMessage();
                }
                self::require_transaction();
            }
            if ($filterclass) {
                try {
                    $filter = new $filterclass(\context_system::instance(), []);
                    $html .= (string)$filter->filter(self::$filtersample, []);
                } catch (\Throwable $e) {
                    $errors[] = 'filter: ' . $e->getMessage();
                }
                self::require_transaction();
            }
        } catch (\Throwable $e) {
            // Discard the output buffer of the simulation, then stop.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
        $html .= (string)ob_get_clean();
        // Addresses in attributes may be HTML-encoded (e.g. JSON in data-* attributes).
        $html .= "\n" . html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // JavaScript and CSS requested via the page requirements.
        $requirements = self::requirements_code($PAGE, $OUTPUT);

        // Addresses in the generated output (the sample text of filters is not counted).
        $scanner = new scanner();
        $d = ['domains' => [], 'allowed' => [], 'patterns' => []];
        $scanner->scan_source($html, 'html', 'simulation:' . $role, $d);
        $base = ['domains' => [], 'allowed' => [], 'patterns' => []];
        $scanner->scan_source($baseline, 'html', 'baseline', $base);
        $scanner->scan_source($requirements, 'html', 'simulation:' . $role, $d);
        foreach (['domains', 'allowed'] as $list) {
            foreach ($base[$list] as $host => $info) {
                if (
                    isset($d[$list][$host]) && risk::usage($d[$list][$host]['use']) <= risk::usage($info['use']) &&
                        $d[$list][$host]['count'] <= $info['count']
                ) {
                    unset($d[$list][$host]);
                }
            }
        }
        $sample = $filterclass ? array_map(function ($host) {
            return preg_replace('/^www\./', '', $host);
        }, deobfuscator::hosts(self::$filtersample)) : [];
        $hosts = [];
        foreach (['domains', 'allowed'] as $list) {
            foreach ($d[$list] as $host => $info) {
                if ($info['use'] === 'link' && in_array($host, $sample, true)) {
                    continue;
                }
                if (in_array($host, $sample, true) && $info['use'] === 'reference') {
                    continue;
                }
                $hosts[$host] = ['cat' => $info['cat'], 'use' => $info['use']];
            }
        }
        return ['bytes' => strlen($html), 'hosts' => $hosts, 'errors' => $errors];
    }

    /**
     * Stop the simulation if the protecting transaction no longer exists.
     *
     * @throws \moodle_exception
     */
    protected static function require_transaction(): void {
        global $DB;
        if (!$DB->is_transaction_started()) {
            throw new \moodle_exception('deep_transactionlost', 'local_privacyscanner');
        }
    }

    /**
     * Shutdown callback: restore the real user if the simulation was interrupted by a fatal error.
     */
    public static function restore_user_on_shutdown(): void {
        if (self::$saveduser !== null) {
            \core\session\manager::set_user(self::$saveduser);
            self::$saveduser = null;
        }
    }

    /**
     * HTML generated from the page requirements (JavaScript, CSS) of a page.
     *
     * @param \moodle_page $page
     * @param \renderer_base $output
     * @return string
     */
    protected static function requirements_code(\moodle_page $page, \renderer_base $output): string {
        $code = '';
        try {
            $code .= $page->requires->get_top_of_body_code($output);
        } catch (\Throwable $e) {
            unset($e);
        }
        try {
            $code .= $page->requires->get_end_code();
        } catch (\Throwable $e) {
            unset($e);
        }
        return $code;
    }

    /**
     * Sample text for text filters, built from what the enabled media players of this site can embed (no fixed list
     * of providers): one link per address marker of a player (e.g. a video platform) and links to media files on the
     * reserved example domain example.org, plus typical filter syntax (equations, glossary links, emoticons).
     *
     * @return string
     */
    public static function filter_sample(): string {
        $links = [];
        $extensions = [];
        try {
            $markers = explode('|', \core_media_manager::instance()->get_embeddable_markers());
        } catch (\Throwable $e) {
            $markers = [];
        }
        foreach ($markers as $marker) {
            $marker = stripslashes(trim($marker));
            if (preg_match('~^\.[a-z0-9]{2,5}$~i', $marker)) {
                $extensions[] = $marker;
            } else if (preg_match('~^[a-z0-9.-]+\.[a-z]{2,24}$~i', $marker)) {
                // Address marker of a player: typical URL forms (query id and numeric path).
                $links[] = 'https://' . $marker . '/watch?v=aqz-KE-bpKQ';
                $links[] = 'https://' . $marker . '/76979871';
            }
        }
        foreach (array_slice(array_unique($extensions), 0, 5) as $ext) {
            $links[] = 'https://media.example.org/sample' . $ext;
        }
        $links[] = 'https://www.example.org/doc.pdf';
        $html = '<p>';
        foreach ($links as $link) {
            $html .= '<a href="' . s($link) . '">' . s($link) . '</a> ';
        }
        $html .= '$$ x^2 + y^2 $$ \\( a+b \\) [[Glossary]] :-)</p><p><img src="https://www.example.org/image.png" alt=""></p>';
        return $html;
    }

    /**
     * Class of a text filter (namespaced since Moodle 4.5, legacy class before).
     *
     * @param string $name
     * @return string|null
     */
    public static function filter_class(string $name): ?string {
        global $CFG;
        $class = '\\filter_' . $name . '\\text_filter';
        if (class_exists($class)) {
            return $class;
        }
        $file = $CFG->dirroot . '/filter/' . $name . '/filter.php';
        if (file_exists($file)) {
            require_once($CFG->libdir . '/filterlib.php');
            require_once($file);
            if (class_exists('filter_' . $name)) {
                return 'filter_' . $name;
            }
        }
        return null;
    }

    /**
     * Number of rows of the tables compared before and after the simulation.
     *
     * @return int[]
     */
    protected static function row_counts(): array {
        global $DB;
        $dbman = $DB->get_manager();
        $out = [];
        foreach (self::CHECKTABLES as $table) {
            if ($dbman->table_exists($table)) {
                $out[$table] = $DB->count_records($table);
            }
        }
        return $out;
    }
}
