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
 * Website configuration: content entered by administrators that makes browsers load data from external servers.
 *
 * Checked (read only): additional HTML (head, top of body, footer), login instructions, maintenance message, custom
 * menus, policy and support links, Gravatar, the CSS file of the mobile app, front page summary and sections, blocks
 * outside courses (front page, default dashboard, system context) and the settings of the active theme and its parents.
 * The values are analysed like source code (see scanner::scan_source()); only addresses are reported, never values.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_scanner {
    /** @var string Pseudo component name of the website configuration. */
    public const COMPONENT = 'core_siteconfig';

    /** @var array Core settings: name => kind (html, menu, url). */
    public const CORESETTINGS = [
        'additionalhtmlhead' => 'html',
        'additionalhtmltopofbody' => 'html',
        'additionalhtmlfooter' => 'html',
        'auth_instructions' => 'html',
        'maintenance_message' => 'html',
        'custommenuitems' => 'menu',
        'customusermenuitems' => 'menu',
        'sitepolicy' => 'url',
        'sitepolicyguest' => 'url',
        'supportpage' => 'url',
        'alternateloginurl' => 'url',
        'forgottenpasswordurl' => 'url',
    ];

    /** @var array Plugin settings: [plugin, name, kind]. */
    public const PLUGINSETTINGS = [
        ['tool_mobile', 'mobilecssurl', 'css'],
    ];

    /**
     * Pseudo component entry for the scanner.
     *
     * @return array
     */
    public static function component(): array {
        global $CFG;
        return [
            'component' => self::COMPONENT,
            'type' => 'core',
            'name' => 'siteconfig',
            'displayname' => get_string('siteconfig', 'local_privacyscanner'),
            'dir' => $CFG->dirroot,
            'source' => 'config',
            'enabled' => null,
            'version' => null,
            'release' => null,
        ];
    }

    /**
     * Analyse the website configuration.
     *
     * @return array ['privacystatus', 'flowstatus', 'details']
     */
    public function analyse(): array {
        $d = ['domains' => [], 'allowed' => [], 'patterns' => [], 'checked' => [], 'findings' => [],
            'stats' => ['files' => 0, 'skipped' => 0, 'truncated' => false, 'deep' => false]];
        $scanner = new scanner();
        foreach ($this->sources() as [$label, $url, $kind, $value]) {
            $d['checked'][] = [$label[0], $url, $label[1], 0];
            $this->analyse_value($scanner, (string)$value, $kind, $label, $url, $d);
        }

        $flow = status::OK;
        $add = function (string $code, int $sev, string $area, array $params, array $locations = []) use (&$d, &$flow) {
            $f = ['c' => $code, 's' => $sev, 'a' => $area, 'p' => $params];
            if ($locations) {
                $f['l'] = $locations;
            }
            $d['findings'][] = $f;
            if ($area === 'flow') {
                $flow = max($flow, $sev);
            }
        };
        if (get_config('core', 'enablegravatar')) {
            // Profile pictures from Gravatar: the browser sends a hash of the e-mail address to gravatar.com.
            $raw = risk::recipient('avatar') * risk::usage('personal', 'avatar');
            $add(
                'config_gravatar',
                risk::status($raw),
                'flow',
                ['domain' => 'gravatar.com', 'cat' => 'avatar', 'use' => 'personal'],
                [['config_setting', '/admin/search.php?query=enablegravatar', ['name' => 'enablegravatar'], 0]]
            );
        }
        foreach ($d['domains'] as &$info) {
            $info['risk'] = risk::recipient($info['cat']) * risk::usage($info['use'], $info['cat']);
        }
        unset($info);
        uasort($d['domains'], function ($a, $b) {
            return [$b['risk'], $b['count']] <=> [$a['risk'], $a['count']];
        });
        foreach ($d['domains'] as $domain => $info) {
            $code = $info['cat'] === 'unknown' ? 'domain_unknown' :
                ($info['level'] >= status::CRIT ? 'domain_critical' : 'domain_moderate');
            $add($code, risk::status($info['risk']), 'flow', ['domain' => $domain, 'cat' => $info['cat'],
                'use' => $info['use'], 'count' => $info['count']], $info['locations']);
        }
        foreach ($d['allowed'] as $domain => $info) {
            $add('domain_allowed', status::OK, 'info', ['domain' => $domain, 'cat' => 'allowed', 'use' => $info['use'],
                'count' => $info['count']], $info['locations']);
        }
        $add('config_checked', status::OK, 'info', ['count' => count($d['checked'])]);
        $d['stats']['files'] = count($d['checked']);
        return ['privacystatus' => status::OK, 'flowstatus' => $flow, 'details' => $d];
    }

    /**
     * Analyse one value and merge the addresses found into the result.
     *
     * @param scanner $scanner
     * @param string $value
     * @param string $kind html|css|menu|url
     * @param array $label Label: [string id, parameters].
     * @param string $url Link to the setting.
     * @param array $d Result by reference.
     */
    protected function analyse_value(
        scanner $scanner,
        string $value,
        string $kind,
        array $label,
        string $url,
        array &$d
    ): void {
        if (trim($value) === '') {
            return;
        }
        if ($kind === 'menu') {
            // Custom menu lines "Label|URL|…": the addresses are links.
            $html = '';
            foreach (preg_split('~\R~', $value) as $line) {
                $parts = explode('|', $line);
                if (isset($parts[1]) && trim($parts[1]) !== '') {
                    $html .= '<a href="' . trim($parts[1]) . '">' . s(trim($parts[0])) . "</a>\n";
                }
            }
            $value = $html;
            $kind = 'html';
        } else if ($kind === 'url') {
            $value = '<a href="' . trim($value) . '">link</a>';
            $kind = 'html';
        }
        $tmp = ['domains' => [], 'allowed' => [], 'patterns' => []];
        $scanner->scan_source($value, $kind, 'config', $tmp);
        foreach (['domains', 'allowed'] as $list) {
            foreach ($tmp[$list] as $host => $info) {
                $locations = [];
                foreach ($info['locations'] as [, $line]) {
                    // Labels are stored as string ids and translated when shown: [id, url, parameters, line].
                    $locations[] = [$label[0], $url, $label[1], $line > 1 ? $line : 0];
                }
                if (!isset($d[$list][$host])) {
                    $d[$list][$host] = $info;
                    $d[$list][$host]['locations'] = $locations;
                    continue;
                }
                $d[$list][$host]['count'] += $info['count'];
                if (risk::usage($info['use']) > risk::usage($d[$list][$host]['use'])) {
                    $d[$list][$host]['use'] = $info['use'];
                }
                $d[$list][$host]['locations'] = array_slice(array_merge($d[$list][$host]['locations'], $locations), 0, 5);
            }
        }
    }

    /**
     * All values to check.
     *
     * @return array of [label [string id, parameters], url of the setting, kind, value]
     */
    public function sources(): array {
        global $DB, $CFG;
        $out = [];
        $setting = function (string $name): array {
            return [['config_setting', ['name' => $name]], '/admin/search.php?query=' . rawurlencode($name)];
        };
        foreach (self::CORESETTINGS as $name => $kind) {
            [$label, $url] = $setting($name);
            $out[] = [$label, $url, $kind, (string)get_config('core', $name)];
        }
        foreach (self::PLUGINSETTINGS as [$plugin, $name, $kind]) {
            [$label, $url] = $setting($plugin . ' | ' . $name);
            $out[] = [$label, '/admin/search.php?query=' . rawurlencode($name), $kind, (string)get_config($plugin, $name)];
        }

        // Front page.
        $site = get_site();
        $out[] = [['config_frontpagesummary', []], '/admin/settings.php?section=frontpagesettings',
            'html', (string)$site->summary];
        $sections = $DB->get_records('course_sections', ['course' => $site->id], 'section', 'id, section, summary');
        foreach ($sections as $section) {
            $out[] = [['config_frontpagesection', ['section' => (int)$section->section]], '/course/view.php?id=' .
                $site->id, 'html', (string)$section->summary];
        }

        // Blocks outside courses.
        $contexts = [\context_system::instance()->id, \context_course::instance($site->id)->id];
        [$insql, $params] = $DB->get_in_or_equal($contexts);
        $blocks = $DB->get_records_select(
            'block_instances',
            'parentcontextid ' . $insql,
            $params,
            'id',
            'id, blockname, parentcontextid, pagetypepattern, configdata'
        );
        foreach ($blocks as $bi) {
            if (empty($bi->configdata)) {
                continue;
            }
            $config = unserialize_object(base64_decode($bi->configdata));
            $text = '';
            foreach ((array)$config as $value) {
                if (is_string($value)) {
                    $text .= $value . "\n";
                }
            }
            $page = strpos((string)$bi->pagetypepattern, 'my-') === 0 ? '/my/indexsys.php' : '/?redirect=0';
            $out[] = [['config_block', ['name' => $bi->blockname, 'id' => (int)$bi->id]], $page,
                'html', $text];
        }

        // Active theme and its parents.
        foreach ($this->active_themes() as $theme) {
            $records = $DB->get_records('config_plugins', ['plugin' => 'theme_' . $theme], 'name', 'id, name, value');
            foreach ($records as $r) {
                $value = (string)$r->value;
                if ($value === '' || !preg_match('~//|url\s*\(|@import|<~i', $value)) {
                    continue;
                }
                $kind = preg_match('~s?css|style|font~i', $r->name) ? 'css' : 'html';
                $out[] = [['config_theme', ['theme' => $theme, 'name' => $r->name]],
                    '/admin/search.php?query=' . rawurlencode($r->name), $kind, $value];
            }
        }
        return array_filter($out, function ($entry) {
            return trim((string)$entry[3]) !== '';
        });
    }

    /**
     * Site theme and its parents.
     *
     * @return string[]
     */
    protected function active_themes(): array {
        global $CFG;
        $themes = [$CFG->theme];
        try {
            $config = \theme_config::load($CFG->theme);
            $themes = array_merge($themes, $config->parents ?? []);
        } catch (\Throwable $e) {
            unset($e);
        }
        return array_values(array_unique($themes));
    }
}
