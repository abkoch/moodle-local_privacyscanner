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
 * Scans all Moodle components for privacy compliance and external data flows.
 *
 * The scan is heuristic: it combines the Privacy API declarations of each component,
 * its database schema (db/install.xml) and a static analysis of the source code.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scanner {
    /** @var bool Deep code scan for standard plugins. */
    protected $deepstandard;
    /** @var int Max. files per component. */
    protected $maxfiles;
    /** @var int Max. file size in bytes. */
    protected $maxsize;
    /** @var array Real paths of all plugin root dirs (to skip nested subplugins). */
    protected $roots = [];
    /** @var array Code patterns. */
    protected $patterns;
    /** @var bool Deep scan: all files that can run in production, no limits, decoding of hidden strings. */
    protected $deep = false;

    /** @var string[] Directory names skipped by the deep scan (code that never runs in production). */
    public const DEEPSKIPDIRS = ['.git', '.github', 'node_modules', 'tests', 'fixtures', 'behat', 'phpunit', '.idea',
        '.vscode'];

    /** @var string[] Additional file extensions of the deep scan. */
    public const DEEPEXTENSIONS = ['json', 'svg', 'xml', 'phtml', 'jsx', 'ts', 'vue'];

    /** @var int Max. file size of the deep scan in bytes. */
    public const DEEPMAXSIZE = 8388608;

    /** @var int Lines longer than this are treated as minified code. */
    public const MINIFIEDLINE = 1000;

    /** @var int Characters before and after an address that are examined in minified code. */
    public const MINIFIEDWINDOW = 1500;

    /** @var string[] Directory names never scanned. */
    public const SKIPDIRS = ['.git', '.github', 'node_modules', 'tests', 'fixtures', 'behat', 'lang', 'pix', 'vendor',
        'phpunit', '.idea', '.vscode', 'docs', 'doc', 'screenshots'];

    /** @var string[] Scanned file extensions. */
    public const EXTENSIONS = ['php', 'js', 'mjs', 'mustache', 'html', 'htm', 'css', 'scss', 'twig', 'tpl', 'inc'];

    /**
     * Constructor.
     */
    public function __construct() {
        $cfg = get_config('local_privacyscanner');
        $this->deepstandard = !isset($cfg->scanstandard) || !empty($cfg->scanstandard);
        $this->maxfiles = !empty($cfg->maxfiles) ? (int)$cfg->maxfiles : 3000;
        $this->maxsize = (!empty($cfg->maxfilesize) ? (int)$cfg->maxfilesize : 1024) * 1024;
        $this->patterns = rules::code_patterns();
        rules::reset_caches();
    }

    /**
     * Switch to the deep scan.
     *
     * @param bool $deep
     */
    public function set_deep(bool $deep): void {
        $this->deep = $deep;
    }

    /**
     * List all components (core subsystems and plugins).
     *
     * @return array
     */
    public function get_components(): array {
        global $CFG;
        $list = [];
        foreach (\core_component::get_core_subsystems() as $name => $dir) {
            $list[] = [
                'component' => 'core_' . $name,
                'type' => 'core',
                'name' => $name,
                'displayname' => 'core_' . $name,
                'dir' => $dir,
                'source' => 'core',
                'enabled' => null,
                'version' => null,
                'release' => $CFG->release,
            ];
        }
        $pm = \core_plugin_manager::instance();
        foreach ($pm->get_plugins() as $type => $plugins) {
            foreach ($plugins as $name => $pi) {
                if (empty($pi->rootdir) || !is_dir($pi->rootdir)) {
                    continue;
                }
                $enabled = null;
                try {
                    $enabled = $pi->is_enabled();
                } catch (\Throwable $e) {
                    $enabled = null;
                }
                $list[] = [
                    'component' => $pi->component,
                    'type' => $type,
                    'name' => $name,
                    'displayname' => (string)($pi->displayname ?? $pi->component),
                    'dir' => $pi->rootdir,
                    'source' => $pi->is_standard() ? 'standard' : 'addon',
                    'enabled' => $enabled === null ? null : (int)(bool)$enabled,
                    'version' => $pi->versiondisk,
                    'release' => $pi->release,
                ];
                $real = realpath($pi->rootdir);
                if ($real) {
                    $this->roots[$real] = true;
                }
            }
        }
        // Website configuration (content entered by administrators), analysed like a component.
        $list[] = config_scanner::component();
        // Roles and access settings, analysed like a component.
        $list[] = access_scanner::component();
        return $list;
    }

    /**
     * Run a full scan and store the results.
     *
     * @param callable|null $progress function(int $done, int $total, string $component)
     * @param int $userid User who started the scan (0 = system/CLI).
     * @return int Scan id.
     */
    public function run(?callable $progress = null, int $userid = 0): int {
        global $DB, $CFG;

        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);

        $components = $this->get_components();
        $scan = (object)[
            'userid' => $userid,
            'timestarted' => time(),
            'timefinished' => 0,
            'privacystatus' => 0,
            'flowstatus' => 0,
            'overallstatus' => 0,
            'componentcount' => count($components),
            'moodlerelease' => $CFG->release,
            'summary' => '',
        ];
        $scan->id = $DB->insert_record('local_privacyscanner_scan', $scan);

        $summary = summary::empty();
        $reach = new reach((int)$scan->timestarted);
        $total = count($components);
        $i = 0;
        $items = [];
        foreach ($components as $c) {
            $i++;
            if ($progress) {
                $progress($i, $total, $c['component']);
            }
            try {
                $res = $this->analyse($c);
            } catch (\Throwable $e) {
                $res = [
                    'privacystatus' => status::WARN,
                    'flowstatus' => status::OK,
                    'details' => ['findings' => [[
                        'c' => 'scan_error', 's' => status::WARN, 'a' => 'privacy', 'p' => $e->getMessage(),
                    ]]],
                ];
            }
            $d = $res['details'];
            try {
                $d['reach'] = $reach->component($c, $d);
            } catch (\Throwable $e) {
                $d['reach'] = ['reach' => 1.0, 'basis' => 'active', 'count' => 0, 'total' => 0];
            }
            $items[$c['component']] = ['c' => $c, 'res' => $res, 'd' => $d];
        }
        self::propagate($items);

        foreach ($items as ['c' => $c, 'res' => $res, 'd' => $d]) {
            $rec = (object)[
                'scanid' => $scan->id,
                'component' => $c['component'],
                'plugintype' => $c['type'],
                'displayname' => \core_text::substr($c['displayname'], 0, 255),
                'source' => $c['source'],
                'enabled' => $c['enabled'],
                'versiondisk' => $c['version'] === null ? null : (string)$c['version'],
                'pluginrelease' => $c['release'] === null ? null : \core_text::substr((string)$c['release'], 0, 100),
                'path' => $this->relpath($c['dir']),
                'privacystatus' => $res['privacystatus'],
                'flowstatus' => $res['flowstatus'],
                'privacyapi' => $d['privacyapi']['type'] ?? 'none',
                'personaltables' => count(array_filter($d['tables'] ?? [], function ($t) {
                    return !empty($t['personal']);
                })),
                'domaincount' => count($d['domains'] ?? []),
                'findingscount' => risk::count($d['findings'] ?? []),
                'risk' => risk::load($d['findings'] ?? []),
                'reach' => round((float)$d['reach']['reach'], 4),
                'score' => score::compute(max($res['privacystatus'], $res['flowstatus']), risk::load($d['findings'] ?? [])),
                'details' => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ];
            $DB->insert_record('local_privacyscanner_result', $rec);
            summary::add($summary, $rec);
        }

        $summary['reachbasis'] = $reach->basis();
        $summary['persons'] = $reach->total();
        $summary['period'] = reach::period_days();
        summary::finish($summary);
        $scan->timefinished = time();
        $scan->privacystatus = $summary['active']['privacymax'];
        $scan->flowstatus = $summary['active']['flowmax'];
        $scan->overallstatus = max($scan->privacystatus, $scan->flowstatus);
        $scan->summary = json_encode($summary);
        $DB->update_record('local_privacyscanner_scan', $scan);

        self::cleanup_history();
        return (int)$scan->id;
    }

    /**
     * Pass the state of parent and required plugins on to the components that depend on them.
     *
     * - A subplugin only runs inside its parent: it reaches at most the people of its parent, and if the parent is
     *   verifiably not in operation, its data flows are ruled out as well.
     * - A plugin cannot work without the plugins it requires: if one of them is verifiably not in operation, the data
     *   flows of the plugin are ruled out.
     * Repeated until nothing changes, because such chains can be longer (e.g. AI tool → AI manager).
     *
     * @param array $items component => ['c' => info, 'res' => result, 'd' => details] (by reference)
     */
    public static function propagate(array &$items): void {
        $links = [];
        foreach ($items as $name => $item) {
            $c = $item['c'];
            if (in_array($c['source'], ['config', 'core'], true)) {
                continue;
            }
            $parent = \core_component::get_subtype_parent((string)$c['type']);
            $required = [];
            try {
                $info = \core_plugin_manager::instance()->get_plugin_info($name);
                $required = $info ? array_keys($info->get_other_required_plugins()) : [];
            } catch (\Throwable $e) {
                $required = [];
            }
            $links[$name] = ['parent' => $parent && isset($items[$parent]) ? $parent : null,
                'required' => array_values(array_filter($required, function ($r) use ($items, $name) {
                    return $r !== $name && isset($items[$r]);
                }))];
        }
        $inactive = function (string $name) use (&$items): bool {
            return ($items[$name]['d']['runtime']['state'] ?? '') === 'inactive';
        };
        for ($round = 0; $round < 10; $round++) {
            $changed = false;
            foreach ($links as $name => $link) {
                $other = null;
                if ($link['parent'] && $inactive($link['parent'])) {
                    $other = [$link['parent'], true];
                } else {
                    foreach ($link['required'] as $r) {
                        if ($inactive($r)) {
                            $other = [$r, false];
                            break;
                        }
                    }
                }
                if ($other && runtime::inherit($items[$name]['d'], $other[0], $other[1])) {
                    $items[$name]['res'] = self::statuses($items[$name]['d']) + ['details' => null];
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }
        // Reach: subplugins of other plugins than activities (those are counted by their activities already).
        foreach ($links as $name => $link) {
            $parent = $link['parent'];
            if (!$parent || strpos($parent, 'mod_') === 0) {
                continue;
            }
            $own = (float)($items[$name]['d']['reach']['reach'] ?? 1.0);
            $theirs = $items[$parent]['d']['reach'] ?? null;
            if ($theirs !== null && (float)$theirs['reach'] < $own) {
                $items[$name]['d']['reach'] = ['basis' => 'subplugin', 'parent' => $parent] + $theirs;
                $items[$name]['d']['reach']['basis'] = (float)$theirs['reach'] > 0 ? 'subplugin' : 'parentunused';
            }
        }
    }

    /**
     * Traffic lights of a component from its findings; findings that are only potential (x) do not count.
     *
     * @param array $d
     * @return array ['privacystatus' => int, 'flowstatus' => int]
     */
    public static function statuses(array $d): array {
        $privacy = status::OK;
        $flow = status::OK;
        foreach ($d['findings'] ?? [] as $f) {
            if (!empty($f['x'])) {
                continue;
            }
            if ($f['a'] === 'privacy') {
                $privacy = max($privacy, (int)$f['s']);
            } else if ($f['a'] === 'flow') {
                $flow = max($flow, (int)$f['s']);
            }
        }
        return ['privacystatus' => $privacy, 'flowstatus' => $flow];
    }

    /**
     * Delete old scans beyond the configured history size.
     */
    public static function cleanup_history(): void {
        global $DB;
        $keep = (int)get_config('local_privacyscanner', 'keephistory');
        if ($keep <= 0) {
            return;
        }
        $ids = $DB->get_fieldset_sql('SELECT id FROM {local_privacyscanner_scan} ORDER BY timestarted DESC, id DESC');
        foreach (array_slice($ids, $keep) as $id) {
            self::delete_scan((int)$id);
        }
    }

    /**
     * Delete a scan with its results.
     *
     * @param int $scanid
     */
    public static function delete_scan(int $scanid): void {
        global $DB;
        $DB->delete_records('local_privacyscanner_result', ['scanid' => $scanid]);
        $DB->delete_records('local_privacyscanner_scan', ['id' => $scanid]);
    }

    /**
     * Path relative to the Moodle code root.
     *
     * @param string|null $dir
     * @return string
     */
    protected function relpath(?string $dir): string {
        global $CFG;
        if (!$dir) {
            return '';
        }
        $root = rtrim(str_replace('\\', '/', $CFG->dirroot), '/');
        $dir = str_replace('\\', '/', $dir);
        if (strpos($dir, $root) === 0) {
            $dir = substr($dir, strlen($root));
        }
        return $dir === '' ? '/' : $dir;
    }

    /**
     * Analyse one component.
     *
     * @param array $c Component info as returned by get_components().
     * @return array ['privacystatus' => int, 'flowstatus' => int, 'details' => array]
     */
    public function analyse(array $c): array {
        if ($c['component'] === config_scanner::COMPONENT) {
            return (new config_scanner())->analyse();
        }
        if ($c['component'] === access_scanner::COMPONENT) {
            return (new access_scanner())->analyse();
        }
        $std = $c['source'] !== 'addon';
        $d = [
            'privacyapi' => $this->privacy_api($c['component']),
            'tables' => [],
            'domains' => [],
            'allowed' => [],
            'patterns' => [],
            'sdks' => [],
            'thirdparty' => [],
            'services' => 0,
            'tasks' => 0,
            'settings' => [],
            'stats' => ['files' => 0, 'skipped' => 0, 'truncated' => false, 'deep' => false],
            'decoded' => [],
            'findings' => [],
        ];

        $dir = $c['dir'];
        if ($c['source'] !== 'core' && $dir && is_dir($dir)) {
            $d['tables'] = $this->parse_install_xml($dir);
            $d['services'] = $this->count_in_file($dir . '/db/services.php', '/[\'"]classname[\'"]\s*=>/');
            $d['tasks'] = $this->count_in_file($dir . '/db/tasks.php', '/[\'"]classname[\'"]\s*=>/');
            $d['settings'] = $this->settings_hints($dir);
            $d['sdks'] = $this->detect_sdks($dir);
            $d['thirdparty'] = $this->thirdparty_libs($dir);
            if (!$std || $this->deepstandard || $this->deep) {
                $this->scan_code($dir, $c['component'], $d);
                $d['stats']['deep'] = true;
            }
        }

        $this->evaluate($c, $d);

        // Potential rating according to the code, before the configuration check.
        $potential = ['privacy' => status::OK, 'flow' => status::OK];
        foreach ($d['findings'] as $f) {
            if (isset($potential[$f['a']])) {
                $potential[$f['a']] = max($potential[$f['a']], (int)$f['s']);
            }
        }
        $d['potential'] = $potential;
        runtime::apply($c, $d, $this->patterns);

        return self::statuses($d) + ['details' => $d];
    }

    /**
     * Inspect the Privacy API implementation of a component.
     *
     * @param string $component
     * @return array
     */
    protected function privacy_api(string $component): array {
        $r = [
            'type' => 'none',
            'class' => '',
            'interfaces' => [],
            'userdata' => false,
            'legacy' => false,
            'nullreason' => '',
            'tables' => [],
            'external' => [],
            'subsystems' => [],
            'plugintypes' => [],
            'prefs' => [],
            'error' => '',
        ];
        $class = $component . '\\privacy\\provider';
        if (!class_exists($class)) {
            return $r;
        }
        $r['class'] = '\\' . $class;
        $ifaces = class_implements($class) ?: [];
        $short = [];
        foreach ($ifaces as $i) {
            $i = ltrim($i, '\\');
            if (strpos($i, 'core_privacy\\local\\') === 0) {
                $short[] = substr($i, strlen('core_privacy\\local\\'));
            }
        }
        sort($short);
        $r['interfaces'] = array_values(array_unique($short));
        $has = function (string $iface) use ($ifaces): bool {
            return isset($ifaces['core_privacy\\local\\' . $iface]);
        };
        $r['userdata'] = $has('request\\core_user_data_provider') || $has('request\\core_userlist_provider')
            || $has('request\\user_preference_provider') || $has('request\\plugin\\subplugin_provider')
            || $has('request\\subsystem\\plugin_provider') || $has('request\\shared_userlist_provider')
            || $has('request\\plugin\\subsystem_provider');
        $r['legacy'] = method_exists($class, '_get_metadata') || method_exists($class, '_export_user_data');

        try {
            if ($has('metadata\\null_provider')) {
                $r['type'] = 'null';
                $r['nullreason'] = (string)$class::get_reason();
            } else if ($has('metadata\\provider')) {
                $r['type'] = 'metadata';
                $collection = new \core_privacy\local\metadata\collection($component);
                $collection = $class::get_metadata($collection);
                foreach ($collection->get_collection() as $item) {
                    $fields = [];
                    foreach ((array)$item->get_privacy_fields() as $field => $sid) {
                        $fields[$field] = (string)$sid;
                    }
                    $entry = ['name' => (string)$item->get_name(), 'fields' => $fields, 'summary' => (string)$item->get_summary()];
                    if ($item instanceof \core_privacy\local\metadata\types\database_table) {
                        $r['tables'][] = $entry;
                    } else if ($item instanceof \core_privacy\local\metadata\types\external_location) {
                        $r['external'][] = $entry;
                    } else if ($item instanceof \core_privacy\local\metadata\types\subsystem_link) {
                        $r['subsystems'][] = $entry;
                    } else if ($item instanceof \core_privacy\local\metadata\types\plugintype_link) {
                        $r['plugintypes'][] = $entry;
                    } else if ($item instanceof \core_privacy\local\metadata\types\user_preference) {
                        $r['prefs'][] = $entry;
                    }
                }
            } else {
                $r['type'] = 'incomplete';
            }
        } catch (\Throwable $e) {
            $r['error'] = $e->getMessage();
        }
        return $r;
    }

    /**
     * Parse db/install.xml and find personal-data-like fields.
     *
     * @param string $dir
     * @return array
     */
    protected function parse_install_xml(string $dir): array {
        $file = $dir . '/db/install.xml';
        if (!is_readable($file)) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$xml || !isset($xml->TABLES->TABLE)) {
            return [];
        }
        $regex = rules::personal_field_regex();
        $tables = [];
        foreach ($xml->TABLES->TABLE as $t) {
            $personal = [];
            $count = 0;
            if (isset($t->FIELDS->FIELD)) {
                foreach ($t->FIELDS->FIELD as $f) {
                    $count++;
                    $fn = (string)$f['NAME'];
                    if (preg_match($regex, $fn)) {
                        $personal[] = $fn;
                    }
                }
            }
            if (isset($t->KEYS->KEY)) {
                foreach ($t->KEYS->KEY as $k) {
                    if ((string)$k['REFTABLE'] === 'user') {
                        foreach (explode(',', (string)$k['FIELDS']) as $kf) {
                            $personal[] = trim($kf);
                        }
                    }
                }
            }
            $tables[] = [
                'name' => (string)$t['NAME'],
                'fields' => $count,
                'personal' => array_values(array_unique(array_filter($personal))),
            ];
        }
        return $tables;
    }

    /**
     * Count regex matches in a file.
     *
     * @param string $file
     * @param string $regex
     * @return int
     */
    protected function count_in_file(string $file, string $regex): int {
        if (!is_readable($file)) {
            return 0;
        }
        return (int)preg_match_all($regex, (string)file_get_contents($file));
    }

    /**
     * Find settings that look like credentials/endpoints of external services.
     *
     * @param string $dir
     * @return string[]
     */
    protected function settings_hints(string $dir): array {
        $found = [];
        $files = [$dir . '/settings.php'];
        foreach (glob($dir . '/classes/admin/*.php') ?: [] as $f) {
            $files[] = $f;
        }
        foreach ($files as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $code = (string)file_get_contents($file);
            if (
                preg_match_all('/admin_setting_\w+\s*\(\s*[\'"]([^\'"]*?(?:api_?key|secret|access_?token|auth_?token|' .
                    'endpoint|webhook|api_?url|server_?url|base_?url|host_?url|apiendpoint|client_?id))[\'"]/i', $code, $m)
            ) {
                foreach ($m[1] as $name) {
                    $found[] = $name;
                }
            }
        }
        return array_slice(array_values(array_unique($found)), 0, 15);
    }

    /**
     * Detect bundled third party SDKs (vendor dirs, composer.json).
     *
     * @param string $dir
     * @return array name => level
     */
    protected function detect_sdks(string $dir): array {
        $sdks = rules::sdks();
        $found = [];
        $vendors = [];
        foreach (glob($dir . '/{vendor,lib/vendor,classes/vendor,lib}/*', GLOB_ONLYDIR | GLOB_BRACE) ?: [] as $v) {
            $vendors[] = strtolower(basename($v));
        }
        if (is_readable($dir . '/composer.json')) {
            $json = json_decode((string)file_get_contents($dir . '/composer.json'), true);
            foreach (array_keys((array)($json['require'] ?? [])) as $pkg) {
                if (strpos($pkg, '/') !== false) {
                    $vendors[] = strtolower(strtok($pkg, '/'));
                }
            }
        }
        foreach (array_unique($vendors) as $v) {
            if (isset($sdks[$v])) {
                $found[$v] = $sdks[$v];
            }
        }
        return $found;
    }

    /**
     * Read thirdpartylibs.xml.
     *
     * @param string $dir
     * @return array
     */
    protected function thirdparty_libs(string $dir): array {
        $file = $dir . '/thirdpartylibs.xml';
        if (!is_readable($file)) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $libs = [];
        if ($xml && isset($xml->library)) {
            foreach ($xml->library as $lib) {
                $libs[] = [
                    'name' => (string)$lib->name,
                    'version' => (string)$lib->version,
                    'license' => (string)$lib->license,
                    'location' => (string)$lib->location,
                ];
            }
        }
        return $libs;
    }

    /**
     * Static code analysis of a component directory.
     *
     * @param string $dir
     * @param string $component
     * @param array $d Details (by reference).
     */
    protected function scan_code(string $dir, string $component, array &$d): void {
        $base = realpath($dir);
        if (!$base) {
            return;
        }
        $roots = $this->roots;
        $deep = $this->deep;
        $selfskip = $component === 'local_privacyscanner' ? ['classes/rules.php' => true] : [];
        $skipdirs = $deep ? self::DEEPSKIPDIRS : self::SKIPDIRS;
        $extensions = $deep ? array_merge(self::EXTENSIONS, self::DEEPEXTENSIONS) : self::EXTENSIONS;
        $maxfiles = $deep ? PHP_INT_MAX : $this->maxfiles;
        $maxsize = $deep ? self::DEEPMAXSIZE : $this->maxsize;
        $filter = function (\SplFileInfo $cur, $key, \RecursiveIterator $it) use ($base, $roots, $skipdirs, $extensions, $deep) {
            if ($it->hasChildren()) {
                $name = $cur->getFilename();
                if (in_array(strtolower($name), $skipdirs, true)) {
                    return false;
                }
                $rel = str_replace('\\', '/', substr($cur->getPathname(), strlen($base) + 1));
                if (!$deep && ($rel === 'amd/build' || $rel === 'yui/build')) {
                    return false;
                }
                $real = realpath($cur->getPathname());
                return !($real && isset($roots[$real]));
            }
            return in_array(strtolower($cur->getExtension()), $extensions, true);
        };
        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                $filter
            ));
        } catch (\Throwable $e) {
            return;
        }

        foreach ($iterator as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            if (isset($selfskip[$rel])) {
                continue;
            }
            if ($d['stats']['files'] >= $maxfiles) {
                $d['stats']['truncated'] = true;
                break;
            }
            if ($file->getSize() > $maxsize) {
                $d['stats']['skipped']++;
                continue;
            }
            $code = @file_get_contents($file->getPathname());
            if ($code === false) {
                continue;
            }
            $d['stats']['files']++;
            $ext = strtolower($file->getExtension());
            $this->scan_source($code, $ext, $rel, $d);
            if ($deep) {
                deobfuscator::collect($code, $rel, $d['decoded']);
            }
        }
    }

    /**
     * Analyse one source file.
     *
     * @param string $code
     * @param string $ext
     * @param string $rel Relative file name.
     * @param array $d Details (by reference).
     */
    public function scan_source(string $code, string $ext, string $rel, array &$d): void {
        if ($ext === 'php' || $ext === 'inc') {
            $code = self::strip_php_comments($code);
            $scopes = ['php', 'any'];
        } else if ($ext === 'js' || $ext === 'mjs') {
            $code = self::strip_c_comments($code, true);
            $scopes = ['js', 'any'];
        } else if ($ext === 'css' || $ext === 'scss') {
            $code = self::strip_c_comments($code, $ext === 'scss');
            $scopes = ['any'];
        } else {
            $code = preg_replace_callback('/\{\{!.*?\}\}|<!--.*?-->/s', function ($m) {
                return str_repeat("\n", substr_count($m[0], "\n"));
            }, $code);
            $scopes = ['js', 'any'];
        }

        // Language files only contain texts: code patterns are searched outside the string literals there, so that a text
        // such as "eval() in the code" is not mistaken for code (code outside the strings is still examined).
        $patterncode = $code;
        if (($ext === 'php') && strpos($rel, 'lang/') === 0) {
            $patterncode = self::blank_php_strings($code);
        }
        foreach ($this->patterns as $pcode => [$regex, , $scope]) {
            if (!in_array($scope, $scopes, true)) {
                continue;
            }
            if (preg_match_all($regex, $patterncode, $m, PREG_OFFSET_CAPTURE)) {
                if (!isset($d['patterns'][$pcode])) {
                    $d['patterns'][$pcode] = ['count' => 0, 'locations' => []];
                }
                $d['patterns'][$pcode]['count'] += count($m[0]);
                foreach ($m[0] as $hit) {
                    if (count($d['patterns'][$pcode]['locations']) >= 8) {
                        break;
                    }
                    $d['patterns'][$pcode]['locations'][] = [$rel, substr_count($code, "\n", 0, $hit[1]) + 1];
                }
            }
        }

        // External domains.
        $hosts = [];
        if (
            preg_match_all(
                '~(?:https?|wss?|ftps?)://([a-z0-9][a-z0-9.-]*\.[a-z]{2,24})(?![a-z0-9.-])~i',
                $code,
                $m,
                PREG_OFFSET_CAPTURE
            )
        ) {
            foreach ($m[1] as $hit) {
                $hosts[] = $hit;
            }
        }
        if (
            preg_match_all(
                '~[\'"(=]\s*//([a-z0-9][a-z0-9-]*(?:\.[a-z0-9-]+)*\.[a-z]{2,24})[/:\'"?#)]~i',
                $code,
                $m,
                PREG_OFFSET_CAPTURE
            )
        ) {
            foreach ($m[1] as $hit) {
                $hosts[] = $hit;
            }
        }
        $kind = in_array($ext, ['php', 'inc'], true) ? 'php' : (in_array($ext, ['js', 'mjs'], true) ? 'js' :
            (in_array($ext, ['css', 'scss'], true) ? 'css' : 'markup'));
        if (preg_match('~(^|/)lang/[a-z0-9_]+/[^/]+\.php$~', $rel)) {
            // Language strings are texts shown to people (only the deep scan reads them).
            $kind = 'lang';
        }
        $context = null;
        foreach ($hosts as [$host, $offset]) {
            $host = strtolower($host);
            if (!rules::plausible_host($host)) {
                continue;
            }
            [$level, $cat] = rules::classify_domain($host);
            if ($level === rules::IGNORE && $cat !== 'allowed') {
                continue;
            }
            if ($context === null) {
                $context = ['lines' => explode("\n", $code), 'ranges' => $kind === 'php' ? self::php_function_ranges($code) : []];
            }
            $use = self::usage_at($code, $offset, $kind, $context);
            $key = preg_replace('/^www\./', '', $host);
            $list = $cat === 'allowed' ? 'allowed' : 'domains';
            if (!isset($d[$list][$key])) {
                $d[$list][$key] = ['level' => $level, 'cat' => $cat, 'use' => $use, 'count' => 0, 'locations' => []];
            }
            if (risk::usage($use) > risk::usage($d[$list][$key]['use'])) {
                $d[$list][$key]['use'] = $use;
            }
            $d[$list][$key]['count']++;
            if (count($d[$list][$key]['locations']) < 5) {
                $d[$list][$key]['locations'][] = [$rel, substr_count($code, "\n", 0, $offset) + 1];
            }
        }
    }

    /**
     * How is an address used at a given position of a source file?
     *
     * 1. The markup or call directly before the address (link, script, form, embedded resource).
     * 2. Otherwise the surrounding code block (PHP: the enclosing function or method, otherwise the whole file;
     *    JavaScript: 40 lines before and after): a network call there means the address is requested –
     *    with data (POST etc.) "send", with access to user data "personal".
     * 3. Otherwise "reference": the address is mentioned without recognisable use.
     *
     * @param string $code Source without comments.
     * @param int $offset Byte offset of the host name.
     * @param string $kind php|js|css|markup
     * @param array $context ['lines' => string[], 'ranges' => array of [start, end] lines of PHP functions]
     * @return string Usage key, see risk::USAGE.
     */
    public static function usage_at(string $code, int $offset, string $kind, array $context): string {
        if ($kind === 'css') {
            return 'embed';
        }
        $before = substr($code, max(0, $offset - 300), min(300, $offset));
        $tests = rules::usage_patterns();
        foreach ($tests as $use => $regexes) {
            foreach ($regexes as $regex) {
                if (preg_match($regex, $before)) {
                    return in_array($use, ['embed', 'script'], true) ? self::appended_data($code, $offset, $use) : $use;
                }
            }
        }
        if ($kind === 'lang') {
            // Text of a language string: an address is a link unless markup that loads it precedes it (checked above).
            return 'link';
        }
        if ($kind === 'markup') {
            // Inline JavaScript inside a script element is analysed like JavaScript.
            $open = strripos(substr($code, 0, $offset), '<script');
            if ($open === false || stripos(substr($code, $open, $offset - $open), '</script') !== false) {
                return 'reference';
            }
            $kind = 'js';
        }
        // Surrounding code block.
        $line = substr_count($code, "\n", 0, $offset) + 1;
        if ($kind === 'php') {
            $range = [1, count($context['lines'])];
            foreach ($context['ranges'] as [$start, $end]) {
                if ($line >= $start && $line <= $end) {
                    $range = [$start, $end];
                    break;
                }
            }
            $network = rules::network_pattern('php');
        } else {
            $range = [max(1, $line - 40), min(count($context['lines']), $line + 40)];
            $network = rules::network_pattern('js');
        }
        $block = implode("\n", array_slice($context['lines'], $range[0] - 1, $range[1] - $range[0] + 1));
        if ($kind !== 'php' && strlen($context['lines'][$line - 1] ?? '') > self::MINIFIEDLINE) {
            // Minified code: a single line holds a whole library, so only the code around the address counts.
            $block = substr($code, max(0, $offset - self::MINIFIEDWINDOW), 2 * self::MINIFIEDWINDOW);
        }
        // JavaScript that loads a script dynamically (typical for tracking snippets).
        $dynamic = $kind === 'js' && preg_match(rules::dynamic_script_pattern(), $block) ? 'script' : 'reference';
        if (!preg_match($network, $block)) {
            return $dynamic;
        }
        if (preg_match(rules::personal_pattern(), $block)) {
            return 'personal';
        }
        if ($kind === 'php') {
            // The server itself contacts the address; without recognisable personal data no person is exposed directly.
            return 'server';
        }
        $use = preg_match(rules::send_pattern(), $block) ? 'send' : 'request';
        return risk::usage($dynamic) > risk::usage($use) ? $dynamic : $use;
    }

    /**
     * Embedded resources (images, scripts …) whose address carries appended data, e.g. a tracking pixel
     * "https://stats.example.com/p.gif?u=' . $USER->id": user data → "personal", data about the site or usage → "send".
     *
     * @param string $code
     * @param int $offset Offset of the host name.
     * @param string $use Usage determined so far.
     * @return string
     */
    public static function appended_data(string $code, int $offset, string $use): string {
        $after = substr($code, $offset, 400);
        $after = preg_split('~;|\n|(?<!-)>~', $after, 2)[0];
        $patterns = rules::appended_data_patterns();
        if (preg_match($patterns['personal'], $after)) {
            return 'personal';
        }
        if (preg_match($patterns['site'], $after)) {
            return 'send';
        }
        return $use;
    }

    /**
     * Line ranges of the outermost functions and methods of PHP code (closures belong to their function).
     *
     * @param string $code
     * @return array of [startline, endline]
     */
    public static function php_function_ranges(string $code): array {
        try {
            $tokens = @token_get_all($code);
        } catch (\Throwable $e) {
            return [];
        }
        $ranges = [];
        $line = 1;
        $depth = 0;
        $pending = null;
        $open = null;
        foreach ($tokens as $t) {
            if (is_array($t)) {
                $line = $t[2];
                if ($t[0] === T_FUNCTION && $open === null && $pending === null) {
                    $pending = $line;
                } else if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                }
                $line += substr_count($t[1], "\n");
                continue;
            }
            if ($t === '{') {
                $depth++;
                if ($pending !== null) {
                    $open = [$pending, $depth];
                    $pending = null;
                }
            } else if ($t === ';' && $pending !== null && $open === null) {
                // Abstract or interface method without body.
                $pending = null;
            } else if ($t === '}') {
                if ($open !== null && $open[1] === $depth) {
                    $ranges[] = [$open[0], $line];
                    $open = null;
                }
                $depth--;
            }
        }
        return $ranges;
    }

    /**
     * Replace the content of PHP string literals by spaces (line breaks are kept, so line numbers stay correct).
     *
     * @param string $code
     * @return string
     */
    public static function blank_php_strings(string $code): string {
        try {
            $tokens = @token_get_all($code);
        } catch (\Throwable $e) {
            return $code;
        }
        $out = '';
        foreach ($tokens as $t) {
            if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $out .= preg_replace('~[^\n]~', ' ', $t[1]);
            } else {
                $out .= is_array($t) ? $t[1] : $t;
            }
        }
        return $out;
    }

    /**
     * Remove PHP comments while preserving line numbers.
     *
     * @param string $code
     * @return string
     */
    public static function strip_php_comments(string $code): string {
        if (strpos($code, '//') === false && strpos($code, '/*') === false && strpos($code, '#') === false) {
            return $code;
        }
        $out = '';
        foreach (token_get_all($code) as $t) {
            if (is_array($t)) {
                if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                    $out .= str_repeat("\n", substr_count($t[1], "\n"));
                } else {
                    $out .= $t[1];
                }
            } else {
                $out .= $t;
            }
        }
        return $out;
    }

    /**
     * Remove C-style comments (JS/CSS) while preserving line numbers.
     *
     * @param string $code
     * @param bool $linecomments Also remove // comments.
     * @return string
     */
    public static function strip_c_comments(string $code, bool $linecomments): string {
        $code = preg_replace_callback('~/\*.*?\*/~s', function ($m) {
            return str_repeat("\n", substr_count($m[0], "\n"));
        }, $code) ?? $code;
        if ($linecomments) {
            $code = preg_replace('~(^|[^:\'"\x60\\\\/=(])//[^\n]*~m', '$1', $code) ?? $code;
        }
        return $code;
    }

    /**
     * Derive findings from the collected data.
     *
     * @param array $c Component info.
     * @param array $d Details (by reference).
     */
    protected function evaluate(array $c, array &$d): void {
        $std = $c['source'] !== 'addon';
        $f = [];
        $add = function (string $code, int $sev, string $area, $params = null, array $locations = []) use (&$f) {
            $entry = ['c' => $code, 's' => $sev, 'a' => $area, 'p' => $params];
            if ($locations) {
                $entry['l'] = $locations;
            }
            $f[] = $entry;
        };

        $api = $d['privacyapi'];
        $personaltables = array_values(array_filter($d['tables'], function ($t) {
            return !empty($t['personal']);
        }));
        $personalcode = 0;
        foreach ($d['patterns'] as $code => $p) {
            if (($this->patterns[$code][3] ?? '') === 'personal') {
                $personalcode += $p['count'];
            }
        }
        $processespersonal = $personaltables || $personalcode > 0;

        // 1. Privacy API.
        $declaredtables = array_map(function ($t) {
            return $t['name'];
        }, $api['tables']);
        switch ($api['type']) {
            case 'none':
                if ($c['source'] === 'core') {
                    $add('noprovider_core', status::OK, 'info');
                } else if ($processespersonal) {
                    $add(
                        'noprovider_personal',
                        $std ? status::OK : status::WARN,
                        'privacy',
                        count($personaltables) + $personalcode
                    );
                } else {
                    $add('noprovider', status::WARN, 'privacy');
                }
                break;
            case 'null':
                if ($personaltables) {
                    $add(
                        'nullprovider_conflict',
                        $std ? status::OK : status::WARN,
                        'privacy',
                        implode(', ', array_column($personaltables, 'name'))
                    );
                } else {
                    $add('nullprovider', status::OK, 'privacy');
                }
                break;
            case 'metadata':
                $add('metadata_ok', status::OK, 'privacy', [
                    'tables' => count($api['tables']), 'external' => count($api['external']),
                    'prefs' => count($api['prefs']), 'links' => count($api['subsystems']) + count($api['plugintypes']),
                ]);
                $undeclared = [];
                foreach ($personaltables as $t) {
                    if (!in_array($t['name'], $declaredtables, true)) {
                        $undeclared[] = $t['name'];
                    }
                }
                if ($undeclared) {
                    $add('undeclared_tables', $std ? status::OK : status::WARN, 'privacy', implode(', ', $undeclared));
                }
                if (($api['tables'] || $api['prefs'] || $api['external']) && !$api['userdata']) {
                    $add('nouserdataprovider', $std ? status::OK : status::WARN, 'privacy');
                }
                break;
            default:
                $add('provider_incomplete', status::WARN, 'privacy');
        }
        if ($api['legacy']) {
            $add('legacy_polyfill', status::WARN, 'privacy');
        }
        if ($api['error'] !== '') {
            $add('metadata_error', status::WARN, 'privacy', $api['error']);
        }
        if ($api['external']) {
            $names = implode(', ', array_column($api['external'], 'name'));
            $fields = [];
            foreach ($api['external'] as $e) {
                $fields = array_merge($fields, array_keys($e['fields']));
            }
            $add('external_declared', status::WARN, 'flow', $names);
            // Information only: the transfer is counted once as the component's external service (see below).
            $add(
                'personal_external',
                status::OK,
                'info',
                ['names' => $names, 'fields' => implode(', ', array_unique($fields)) ?: '-']
            );
        }

        // 2. Personal data indicators.
        if ($personaltables) {
            $list = [];
            foreach ($personaltables as $t) {
                $list[] = $t['name'] . ' (' . implode(', ', $t['personal']) . ')';
            }
            $add('personal_tables', status::OK, 'info', implode('; ', $list));
        }
        if ($personalcode) {
            $add('personal_access', status::OK, 'info', $personalcode);
        }

        // 3. Code patterns. All ways of making outgoing connections are one finding (one technical possibility).
        $outgoing = false;
        $outgoingother = false;
        $mechanisms = [];
        $mechcount = 0;
        $mechsev = status::OK;
        $mechlocations = [];
        foreach ($d['patterns'] as $code => $p) {
            [, $level, , $area] = $this->patterns[$code];
            if ($area === 'personal') {
                continue;
            }
            $sev = $level;
            if ($std && $area === 'privacy') {
                $sev = $code === 'risk_obfuscation' ? status::WARN : status::OK;
            }
            if ($area === 'flow') {
                $outgoing = true;
                $outgoingother = $outgoingother || !isset(rules::MECHANISMS[$code]);
            }
            if (isset(rules::MECHANISMS[$code])) {
                $mechanisms[] = rules::MECHANISMS[$code] . ' (' . $p['count'] . '×)';
                $mechcount += $p['count'];
                $mechsev = max($mechsev, $sev);
                $mechlocations = array_merge($mechlocations, $p['locations']);
                continue;
            }
            $add('p_' . $code, $sev, $area === 'info' ? 'info' : $area, $p['count'], $p['locations']);
        }
        // Addresses actually used (not only links or plain mentions).
        $used = function (array $list): array {
            return array_keys(array_filter($list, function ($info) {
                return !in_array($info['use'] ?? 'reference', ['link', 'reference'], true);
            }));
        };
        $allowedused = $used($d['allowed'] ?? []);
        $otherused = $used($d['domains']);
        if ($mechanisms) {
            $params = ['mechanisms' => implode(', ', $mechanisms), 'count' => $mechcount];
            if ($allowedused && !$otherused) {
                // The only targets found in the code are allowed domains: the connections are considered safe.
                $params['allowed'] = implode(', ', $allowedused);
                $add('p_outgoing_allowed', status::OK, 'info', $params, array_slice($mechlocations, 0, 8));
                $outgoing = $outgoingother;
            } else {
                $add('p_outgoing', $mechsev, 'flow', $params, array_slice($mechlocations, 0, 8));
            }
        }

        // 4. Domains: risk = recipient × usage, the traffic light follows from the risk.
        foreach ($d['domains'] as &$info) {
            $info['use'] = $info['use'] ?? 'reference';
            $info['risk'] = risk::recipient($info['cat']) * risk::usage($info['use'], $info['cat']);
        }
        unset($info);
        uasort($d['domains'], function ($a, $b) {
            return [$b['risk'], $b['count']] <=> [$a['risk'], $a['count']];
        });
        foreach ($d['domains'] as $domain => $info) {
            $params = ['domain' => $domain, 'cat' => $info['cat'], 'use' => $info['use'], 'count' => $info['count']];
            if ($info['cat'] === 'unknown') {
                $code = 'domain_unknown';
            } else {
                $code = $info['level'] >= status::CRIT ? 'domain_critical' : 'domain_moderate';
            }
            $add($code, risk::status($info['risk'], $std), 'flow', $params, $info['locations']);
            if (!in_array($info['use'], ['link', 'reference'], true)) {
                $outgoing = true;
            }
        }
        foreach ($d['allowed'] ?? [] as $domain => $info) {
            $add('domain_allowed', status::OK, 'info', ['domain' => $domain, 'cat' => 'allowed', 'use' => $info['use'],
                'count' => $info['count']], $info['locations']);
        }

        // 5. Undeclared transfer of personal data: a gap in the documentation (Privacy API). The transfers themselves
        // are rated by the address findings above, so this finding is at most orange and lighter than real transfers.
        if ($outgoing && $processespersonal && !$api['external'] && $c['source'] !== 'core') {
            if ($api['type'] === 'none' || $api['type'] === 'null') {
                $add('undeclared_transfer', $std ? status::OK : status::WARN, 'privacy');
            } else {
                $add('undeclared_transfer_meta', $std ? status::OK : status::WARN, 'privacy');
            }
        }

        // 6. SDKs, settings, known services.
        foreach ($d['sdks'] as $name => $level) {
            $add('sdk', $level, 'flow', $name);
        }
        if ($d['settings']) {
            $add('settings_external', status::WARN, 'flow', implode(', ', $d['settings']));
        }
        $known = rules::known_services();
        if (isset($known[$c['component']])) {
            $add('known_service', $known[$c['component']], 'flow', $c['component']);
        }

        // 7. Information.
        if ($d['services']) {
            $add('webservices', status::OK, 'info', $d['services']);
        }
        if ($d['tasks']) {
            $add('tasks', status::OK, 'info', $d['tasks']);
        }
        if ($d['thirdparty']) {
            $add('thirdparty', status::OK, 'info', implode(', ', array_map(function ($l) {
                return trim($l['name'] . ' ' . $l['version']);
            }, $d['thirdparty'])));
        }
        if ($d['stats']['truncated']) {
            $add('scan_truncated', status::OK, 'info', $this->maxfiles);
        }
        if (!$d['stats']['deep']) {
            $add('scan_shallow', status::OK, 'info');
        }

        // The component's own external service counts once: the heaviest of the statements about it counts,
        // the others are kept as information.
        $service = [];
        foreach ($f as $i => $entry) {
            if (in_array($entry['c'], ['known_service', 'external_declared', 'settings_external'], true) && $entry['s'] > 0) {
                $service[$i] = risk::weight($entry);
            }
        }
        if (count($service) > 1) {
            arsort($service);
            foreach (array_slice(array_keys($service), 1) as $i) {
                $f[$i]['s'] = status::OK;
                $f[$i]['a'] = 'info';
                $f[$i]['g'] = 1;
            }
        }

        usort($f, function ($a, $b) {
            $order = ['privacy' => 0, 'flow' => 1, 'info' => 2];
            return [$b['s'], $order[$a['a']] ?? 3] <=> [$a['s'], $order[$b['a']] ?? 3];
        });
        $d['findings'] = $f;
    }
}
