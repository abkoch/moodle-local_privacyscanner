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
 * Checks of the actual configuration: are the external data flows found in the code really possible?
 *
 * Only cases that can be verified reliably are taken into account (conservative approach):
 * - Disabled plugins without entry points that Moodle executes even for disabled plugins (event observers,
 *   hook callbacks, web service functions, network code in lib.php callbacks). Scheduled tasks of disabled
 *   plugins are not executed by Moodle. Activity modules additionally must not have any activities.
 * - Known plugins whose external service is verifiably not set up (e.g. no OAuth 2 service, no API key,
 *   no registration, no feeds).
 * In all other cases the code based rating remains unchanged. Empty settings of additional plugins are only
 * reported as a hint, because their effect cannot be verified automatically.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runtime {
    /** @var string Names of settings that switch on web analytics. */
    public const ANALYTICSSETTINGS = '/analytics|tracking|gtag|tagmanager|piwik|matomo/i';

    /**
     * Connections of known plugins that only work with credentials of their own: component => list of
     * [settings as "plugin/name" (all empty = not set up), domains used by the connection, reason code].
     */
    public const GATEDDOMAINS = [
        'block_exacomp' => [
            [['exacomp/msteams_client_id'], ['graph.microsoft.com', 'login.microsoftonline.com'], 'msteams'],
        ],
    ];

    /** @var string[] AI providers (instances since Moodle 5.0, API key in Moodle 4.5). */
    public const AIPROVIDERS = ['aiprovider_openai', 'aiprovider_azureai', 'aiprovider_ollama', 'aiprovider_gemini',
        'aiprovider_awsbedrock'];

    /**
     * Check a component and mark flow findings as inactive if the configuration rules them out.
     *
     * @param array $c Component info (component, type, dir, source, enabled).
     * @param array $d Details (by reference).
     * @param array $patterns Code patterns (see rules::code_patterns()).
     */
    public static function apply(array $c, array &$d, array $patterns): void {
        $result = null;
        try {
            $result = self::specific($c['component']);
            if ($result === null && $c['enabled'] === 0) {
                $result = self::disabled($c, $d, $patterns);
            }
        } catch (\Throwable $e) {
            $result = null;
        }
        $hasflow = false;
        foreach ($d['findings'] as $f) {
            if ($f['a'] === 'flow' && $f['s'] > 0) {
                $hasflow = true;
            }
        }
        $d['runtime'] = $result ?? ['state' => 'unknown', 'reason' => ''];
        if ($result && $result['state'] === 'inactive' && $hasflow) {
            self::rule_out($d, $result['reason']);
            return;
        }
        foreach (self::gated_off($c['component'], $d) as $reason) {
            $d['findings'][] = ['c' => 'runtime_gated', 's' => status::OK, 'a' => 'info', 'p' => $reason];
        }
        $tracking = self::tracking_off($c['component'], $d);
        if ($tracking) {
            $d['findings'][] = ['c' => 'runtime_trackingoff', 's' => status::OK, 'a' => 'info', 'p' => implode(', ', $tracking)];
        }
        if ($hasflow && $c['source'] === 'addon' && $c['enabled'] !== 0) {
            $empty = self::empty_settings($d['settings'] ?? []);
            if ($empty) {
                $d['findings'][] = ['c' => 'runtime_hint', 's' => status::OK, 'a' => 'info', 'p' => implode(', ', $empty)];
            }
        }
    }

    /**
     * Connections of known plugins that are not set up (see GATEDDOMAINS): their addresses are only potential.
     *
     * @param string $component
     * @param array $d Details (by reference).
     * @return string[] Reason codes of the connections ruled out.
     */
    public static function gated_off(string $component, array &$d): array {
        $out = [];
        foreach (self::GATEDDOMAINS[$component] ?? [] as [$settings, $domains, $reason]) {
            if (self::empty_settings($settings) !== $settings) {
                continue;
            }
            $hit = false;
            foreach ($d['findings'] as &$f) {
                $domain = (string)($f['p']['domain'] ?? '');
                if ($domain === '' || !empty($f['x']) || !risk::is_address($f)) {
                    continue;
                }
                foreach ($domains as $gated) {
                    if ($domain === $gated || substr($domain, -strlen($gated) - 1) === '.' . $gated) {
                        $f['x'] = 1;
                        $hit = true;
                    }
                }
            }
            unset($f);
            if ($hit) {
                $out[] = $reason;
            }
        }
        return $out;
    }

    /**
     * Tracking that is only switched on in the plugin settings (e.g. the Google Analytics ID of a theme).
     *
     * If a component has settings for web analytics and all of them are empty or switched off, its addresses of
     * tracking services are not in effect: they are marked as only potential.
     *
     * @param string $component
     * @param array $d Details (by reference).
     * @return string[] Names of the analytics settings if tracking was ruled out, empty otherwise.
     */
    public static function tracking_off(string $component, array &$d): array {
        $tracking = array_filter($d['findings'], function ($f) {
            return empty($f['x']) && ($f['p']['cat'] ?? '') === 'tracking' && risk::is_address($f);
        });
        if (!$tracking) {
            return [];
        }
        $config = (array)get_config($component);
        $names = array_filter(array_keys($config), function ($name) {
            return (bool)preg_match(self::ANALYTICSSETTINGS, $name);
        });
        if (!$names) {
            return [];
        }
        foreach ($names as $name) {
            $value = trim((string)$config[$name]);
            if ($value !== '' && $value !== '0') {
                return [];
            }
        }
        foreach ($d['findings'] as &$f) {
            if (($f['p']['cat'] ?? '') === 'tracking' && risk::is_address($f)) {
                $f['x'] = 1;
            }
        }
        unset($f);
        sort($names);
        return array_values($names);
    }

    /**
     * Rule out the data flows of a component whose external services are verifiably not in operation.
     *
     * @param array $d Details (by reference).
     * @param string|array $reason Reason code, or ['reason' => code, 'a' => component] for a reason with a component.
     */
    public static function rule_out(array &$d, $reason): void {
        foreach ($d['findings'] as &$f) {
            // Data flows and the transfer of personal data to third parties are ruled out.
            if ($f['a'] === 'flow' || $f['c'] === 'personal_external') {
                $f['x'] = 1;
            }
        }
        unset($f);
        $d['findings'] = array_values(array_filter($d['findings'], function ($f) {
            return !in_array($f['c'], ['runtime_inactive', 'runtime_hint'], true);
        }));
        $d['findings'][] = ['c' => 'runtime_inactive', 's' => status::OK, 'a' => 'info', 'p' => $reason];
    }

    /**
     * Inherit the state of the plugins a component depends on.
     *
     * A subplugin only runs inside its parent plugin, and a plugin cannot work without a plugin it requires. If that
     * plugin is verifiably not in operation (its external services are not set up, it is disabled and nothing of it
     * runs), the data flows of the component are ruled out as well.
     *
     * @param array $d Details of the component (by reference).
     * @param string $other The parent or required plugin that is not in operation.
     * @param bool $parent True for the parent plugin, false for a required plugin.
     * @return bool True if the state changed.
     */
    public static function inherit(array &$d, string $other, bool $parent): bool {
        if (($d['runtime']['state'] ?? '') === 'inactive') {
            return false;
        }
        $reason = ['reason' => $parent ? 'parentinactive' : 'dependencyinactive', 'a' => $other];
        $d['runtime'] = ['state' => 'inactive', 'reason' => $reason['reason'], 'component' => $other];
        self::rule_out($d, $reason);
        return true;
    }

    /**
     * Checks for known plugins.
     *
     * @param string $component
     * @return array|null ['state' => 'inactive', 'reason' => code] or null if not verifiable.
     */
    protected static function specific(string $component): ?array {
        global $CFG, $DB;
        $inactive = function (string $reason) {
            return ['state' => 'inactive', 'reason' => $reason];
        };
        switch ($component) {
            case 'message_airnotifier':
                // Same condition as message_airnotifier_manager::is_system_configured().
                if (
                    empty($CFG->airnotifierurl) || empty($CFG->airnotifierport) || empty($CFG->airnotifieraccesskey) ||
                        empty($CFG->airnotifierappname) || empty($CFG->airnotifiermobileappname)
                ) {
                    return $inactive('airnotifier');
                }
                return null;
            case 'core_hub':
                return \core\hub\registration::is_registered() ? null : $inactive('notregistered');
            case 'filter_mathjaxloader':
                $host = strtolower((string)parse_url((string)get_config('filter_mathjaxloader', 'httpsurl'), PHP_URL_HOST));
                return ($host !== '' && $host === license::host()) ? $inactive('mathjaxlocal') : null;
            case 'fileconverter_googledrive':
                return empty(get_config('fileconverter_googledrive', 'issuerid')) ? $inactive('noissuer') : null;
            case 'repository_googledocs':
                return empty(get_config('googledocs', 'issuerid')) ? $inactive('noissuer') : null;
            case 'repository_onedrive':
                return empty(get_config('onedrive', 'issuerid')) ? $inactive('noissuer') : null;
            case 'search_solr':
                $solr = !empty($CFG->enableglobalsearch) && ($CFG->searchengine ?? '') === 'solr';
                return $solr ? null : $inactive('searchnotused');
            case 'communication_matrix':
                return empty(get_config('core', 'enablecommunicationsubsystem')) ? $inactive('communicationoff') : null;
            case 'tiny_premium':
                return empty(get_config('tiny_premium', 'apikey')) ? $inactive('noapikey') : null;
            case 'block_rss_client':
                return $DB->record_exists('block_rss_client', []) ? null : $inactive('nofeeds');
            case 'paygw_paypal':
                return $DB->record_exists_select('payment_gateways', "gateway = 'paypal' AND enabled = 1") ? null :
                    $inactive('nopaymentaccount');
            case 'local_ai_manager':
                // Same condition as \local_ai_manager\local\tenant::is_tenant_allowed(): with the restriction switched on,
                // only the tenants listed are allowed to use AI tools. Nobody belongs to the template tenant.
                if (!empty(get_config('local_ai_manager', 'restricttenants'))) {
                    $tenants = (string)get_config('local_ai_manager', 'allowedtenants');
                    $allowed = array_filter(array_map('trim', preg_split('/\R/', $tenants)));
                    if (!$allowed) {
                        return $inactive('aitenants');
                    }
                }
                return null;
            case 'bookingextension_agent':
                // Same condition as authorization_service::is_agent_enabled().
                return empty(get_config('bookingextension_agent', 'agent_enabled')) ? $inactive('agentdisabled') : null;
        }
        if (in_array($component, self::AIPROVIDERS, true) || strpos($component, 'aiprovider_') === 0) {
            if ($DB->get_manager()->table_exists('ai_providers')) {
                // Moodle 5.0+: provider instances.
                $like = $DB->sql_like('provider', ':provider');
                $count = $DB->count_records_select(
                    'ai_providers',
                    "enabled = 1 AND $like",
                    ['provider' => '%' . $DB->sql_like_escape($component) . '%']
                );
                return $count ? null : $inactive('noaiinstance');
            }
            // Moodle 4.5: the provider is only configured with an API key.
            return empty(get_config($component, 'apikey')) ? $inactive('noapikey') : null;
        }
        return null;
    }

    /**
     * Generic check of a disabled plugin.
     *
     * @param array $c
     * @param array $d
     * @param array $patterns
     * @return array|null
     */
    protected static function disabled(array $c, array $d, array $patterns): ?array {
        global $DB;
        $dir = $c['dir'];
        if (!$dir || !is_dir($dir)) {
            return null;
        }
        // Moodle calls event observers, hook callbacks and web service functions also for disabled plugins.
        if (file_exists($dir . '/db/events.php') || file_exists($dir . '/db/hooks.php') || !empty($d['services'])) {
            return null;
        }
        if (self::lib_callbacks_with_network($dir . '/lib.php', $patterns)) {
            return null;
        }
        if ($c['type'] === 'mod') {
            // Existing activities of a disabled module remain accessible for teachers and administrators.
            $sql = 'SELECT COUNT(1) FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module WHERE m.name = :name';
            if ($DB->count_records_sql($sql, ['name' => $c['name']]) > 0) {
                return null;
            }
            return ['state' => 'inactive', 'reason' => 'disabledmod'];
        }
        return ['state' => 'inactive', 'reason' => 'disabled'];
    }

    /**
     * Does a lib.php contain network code or external URLs inside top-level functions (callbacks)?
     *
     * @param string $file
     * @param array $patterns
     * @return bool
     */
    public static function lib_callbacks_with_network(string $file, array $patterns): bool {
        if (!is_readable($file)) {
            return false;
        }
        $code = scanner::strip_php_comments((string)file_get_contents($file));
        // Line ranges of top-level functions (not methods of classes).
        $ranges = [];
        $depth = 0;
        $line = 1;
        $infunction = false;
        $inclass = false;
        $start = 0;
        $pending = null;
        foreach (token_get_all($code) as $t) {
            $text = is_array($t) ? $t[1] : $t;
            if (is_array($t)) {
                if (!$infunction && !$inclass && $t[0] === T_FUNCTION && $depth === 0) {
                    $pending = 'function';
                    $start = $line;
                } else if (!$infunction && !$inclass && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT], true) && $depth === 0) {
                    $pending = 'class';
                }
            }
            if ($text === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                if ($pending !== null && $depth === 0) {
                    $infunction = $pending === 'function';
                    $inclass = $pending === 'class';
                    $pending = null;
                }
                $depth++;
            } else if ($text === '}') {
                $depth--;
                if (($infunction || $inclass) && $depth === 0) {
                    if ($infunction) {
                        $ranges[] = [$start, $line];
                    }
                    $infunction = false;
                    $inclass = false;
                }
            }
            $line += substr_count($text, "\n");
        }
        if (!$ranges) {
            return false;
        }
        $inrange = function (int $offset) use ($code, $ranges): bool {
            $l = substr_count($code, "\n", 0, $offset) + 1;
            foreach ($ranges as [$a, $b]) {
                if ($l >= $a && $l <= $b) {
                    return true;
                }
            }
            return false;
        };
        foreach ($patterns as [$regex, , $scope, $area]) {
            if ($area !== 'flow' || !in_array($scope, ['php', 'any'], true)) {
                continue;
            }
            if (preg_match_all($regex, $code, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as $hit) {
                    if ($inrange($hit[1])) {
                        return true;
                    }
                }
            }
        }
        if (preg_match_all('~(?:https?:)?//([a-z0-9][a-z0-9.-]*\.[a-z]{2,24})~i', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $hit) {
                $host = strtolower($hit[0]);
                if (rules::plausible_host($host) && rules::classify_domain($host)[0] !== rules::IGNORE && $inrange($hit[1])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Settings for external services that are empty.
     *
     * @param string[] $settings Setting names as found in settings.php ("plugin/name" or "name").
     * @return string[] Names of the empty settings, empty array if at least one is set.
     */
    protected static function empty_settings(array $settings): array {
        if (!$settings) {
            return [];
        }
        $empty = [];
        foreach ($settings as $setting) {
            if (strpos($setting, '/') !== false) {
                [$plugin, $name] = explode('/', $setting, 2);
            } else {
                [$plugin, $name] = ['core', $setting];
            }
            $value = get_config($plugin, $name);
            if ($value !== false && trim((string)$value) !== '') {
                return [];
            }
            $empty[] = $setting;
        }
        return $empty;
    }
}
