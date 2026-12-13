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
 * Check of roles and access settings: who can see personal data without being entitled to it.
 *
 * Checked are the roles for guests, for all logged-in people and on the front page (capabilities beyond the Moodle
 * defaults that Moodle itself marks as risky), role assignments of the guest account, category-wide overrides for these
 * roles and site settings that make personal data visible to the public. Only reads the database.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access_scanner {
    /** @var string Pseudo component name. */
    public const COMPONENT = 'core_siteaccess';

    /** @var int Risks that must never be granted to guests or to everybody (configuration, trust, data loss, XSS). */
    public const SEVERE = RISK_CONFIG | RISK_MANAGETRUST | RISK_DATALOSS | RISK_XSS;

    /** @var string[] Archetypes of privileged roles. */
    public const PRIVILEGED = ['manager', 'coursecreator', 'editingteacher', 'teacher'];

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
            'name' => 'siteaccess',
            'displayname' => get_string('siteaccess', 'local_privacyscanner'),
            'dir' => $CFG->dirroot,
            'source' => 'config',
            'enabled' => null,
            'version' => null,
            'release' => null,
        ];
    }

    /**
     * Roles that apply to people without enrolment: [key => [roleid, expected archetype]].
     *
     * @return array
     */
    public static function open_roles(): array {
        global $CFG;
        $out = [];
        foreach (['guest' => 'guestroleid', 'user' => 'defaultuserroleid', 'frontpage' => 'defaultfrontpageroleid'] as $k => $cfg) {
            if (!empty($CFG->$cfg)) {
                $out[$k] = [(int)$CFG->$cfg, $k];
            }
        }
        return $out;
    }

    /**
     * Risk bitmasks of all capabilities.
     *
     * @return int[] capability => riskbitmask
     */
    public static function cap_risks(): array {
        global $DB;
        static $risks = null;
        if ($risks === null) {
            $risks = array_map('intval', $DB->get_records_menu('capabilities', null, '', 'name, riskbitmask'));
        }
        return $risks;
    }

    /**
     * Can people who are not logged in become guests (button on the login page or automatic guest login)?
     *
     * @return bool
     */
    public static function anonymous_guests(): bool {
        global $CFG;
        return !empty($CFG->guestloginbutton) || !empty($CFG->autologinguests);
    }

    /**
     * Risky capabilities that a role is allowed beyond the defaults of its archetype, in the given context.
     *
     * @param int $roleid
     * @param string $archetype Expected archetype (guest, user, frontpage).
     * @param int $contextid
     * @return array ['severe' => caps, 'personal' => caps]
     */
    public static function risky_caps(int $roleid, string $archetype, int $contextid): array {
        global $DB;
        $defaults = get_default_capabilities($archetype);
        $risks = self::cap_risks();
        $out = ['severe' => [], 'personal' => []];
        $caps = $DB->get_records_menu('role_capabilities', ['roleid' => $roleid, 'contextid' => $contextid,
            'permission' => CAP_ALLOW], 'capability', 'id, capability');
        foreach ($caps as $cap) {
            if ((int)($defaults[$cap] ?? 0) === CAP_ALLOW || !isset($risks[$cap]) || self::ineffective($cap)) {
                continue;
            }
            if ($cap === 'moodle/webservice:createtoken') {
                // Only a risk if there are web services everybody may use besides the official mobile app service.
                if (self::open_services()) {
                    $out['personal'][] = $cap;
                }
                continue;
            }
            if ($risks[$cap] & self::SEVERE) {
                $out['severe'][] = $cap;
            } else if ($risks[$cap] & RISK_PERSONAL) {
                $out['personal'][] = $cap;
            }
        }
        return $out;
    }

    /**
     * Traffic light of risky capabilities of an open role.
     *
     * For guests every risky capability is critical: anybody can use it without being known. The roles of all
     * logged-in people and on the front page (assigned to logged-in people only) are used by known, accountable people:
     * capabilities whose only severe risk is code injection (XSS, e.g. creating courses) or personal data are orange there.
     * Configuration, trust management and data loss stay critical.
     *
     * @param string[] $caps
     * @param string $key Role key: guest, user or frontpage.
     * @return int
     */
    public static function severity(array $caps, string $key): int {
        if ($key === 'guest') {
            return status::CRIT;
        }
        $risks = self::cap_risks();
        foreach ($caps as $cap) {
            if (($risks[$cap] ?? 0) & (RISK_CONFIG | RISK_MANAGETRUST | RISK_DATALOSS)) {
                return status::CRIT;
            }
        }
        return status::WARN;
    }

    /**
     * Capabilities without effect in the roles of guests, of all logged-in people and on the front page.
     *
     * Adding a block to a course or other page ("…:addinstance") also requires the right to edit that page, which
     * these roles do not have. Adding blocks to the own dashboard ("…:myaddinstance") is in effect and still counts.
     *
     * @param string $cap
     * @return bool
     */
    public static function ineffective(string $cap): bool {
        return (bool)preg_match('~^block/[a-z0-9_]+:addinstance$~', $cap);
    }

    /**
     * Enabled web services that every person may use, apart from the official service of the Moodle app.
     *
     * @return int
     */
    public static function open_services(): int {
        global $DB, $CFG;
        if (empty($CFG->enablewebservices)) {
            return 0;
        }
        return $DB->count_records_select(
            'external_services',
            'enabled = 1 AND restrictedusers = 0 AND (shortname IS NULL OR shortname <> :mobile)',
            ['mobile' => defined('MOODLE_OFFICIAL_MOBILE_SERVICE') ? MOODLE_OFFICIAL_MOBILE_SERVICE : 'moodle_mobile_app']
        );
    }

    /**
     * Short list of capabilities for display.
     *
     * @param string[] $caps
     * @return string
     */
    public static function cap_list(array $caps): string {
        $shown = array_slice($caps, 0, 6);
        return implode(', ', $shown) . (count($caps) > count($shown) ? ' (+' . (count($caps) - count($shown)) . ')' : '');
    }

    /**
     * Analyse roles and access settings.
     *
     * @return array ['privacystatus', 'flowstatus', 'details']
     */
    public function analyse(): array {
        global $DB, $CFG;
        $d = ['checked' => [], 'findings' => [], 'domains' => [], 'allowed' => [],
            'stats' => ['files' => 0, 'skipped' => 0, 'truncated' => false, 'deep' => false]];
        $privacy = status::OK;
        $add = function (string $code, int $sev, array $params, array $locations = []) use (&$d, &$privacy) {
            $f = ['c' => $code, 's' => $sev, 'a' => 'access', 'p' => $params];
            if ($locations) {
                $f['l'] = $locations;
            }
            $d['findings'][] = $f;
            $privacy = max($privacy, $sev);
        };
        $syscontext = \context_system::instance();
        $rolenames = role_get_names(null, ROLENAME_ORIGINAL, true);

        // 1. Roles of guests, of all logged-in people and on the front page.
        foreach (self::open_roles() as $key => [$roleid, $archetype]) {
            $name = $rolenames[$roleid] ?? (string)$roleid;
            $loc = [['access_loc_role', '/admin/roles/define.php?action=view&roleid=' . $roleid, ['name' => $name], 0]];
            $d['checked'][] = ['access_loc_role', '/admin/roles/define.php?action=view&roleid=' . $roleid, ['name' => $name], 0];
            $caps = self::risky_caps($roleid, $archetype, $syscontext->id);
            $actual = $DB->get_field('role', 'archetype', ['id' => $roleid]);
            if ($caps['severe']) {
                $add('access_' . $key . '_caps', self::severity($caps['severe'], $key), ['role' => $name,
                    'caps' => self::cap_list($caps['severe']),
                    'count' => count($caps['severe'])], $loc);
            }
            if ($caps['personal']) {
                $code = $key === 'user' ? 'access_user_personal' : 'access_' . $key . '_caps';
                $sev = $key === 'guest' ? status::CRIT : status::WARN;
                $add($code, $sev, ['role' => $name, 'caps' => self::cap_list($caps['personal']),
                    'count' => count($caps['personal'])], $loc);
            }
            if ($actual !== $archetype && in_array($actual, self::PRIVILEGED, true)) {
                $add('access_' . $key . '_caps', status::CRIT, ['role' => $name, 'caps' => $actual, 'count' => 1], $loc);
            }
        }

        // 2. The guest account must never have privileged roles or be a site administrator.
        $guest = (int)($CFG->siteguest ?? 0);
        if ($guest) {
            $admins = array_map('intval', explode(',', (string)($CFG->siteadmins ?? '')));
            if (in_array($guest, $admins, true)) {
                $add(
                    'access_guest_admin',
                    status::CRIT,
                    ['role' => get_string('administrator')],
                    [['access_loc_admins', '/admin/roles/admins.php', [], 0]]
                );
            }
            [$insql, $params] = $DB->get_in_or_equal(self::PRIVILEGED, SQL_PARAMS_NAMED);
            $params['guest'] = $guest;
            $params['course'] = CONTEXT_COURSE;
            $params['module'] = CONTEXT_MODULE;
            $assignments = $DB->get_records_sql("SELECT ra.id, ra.roleid, ra.contextid
                                                   FROM {role_assignments} ra
                                                   JOIN {role} r ON r.id = ra.roleid
                                                   JOIN {context} ctx ON ctx.id = ra.contextid
                                                  WHERE ra.userid = :guest AND r.archetype $insql
                                                        AND ctx.contextlevel NOT IN (:course, :module)", $params);
            foreach ($assignments as $ra) {
                $context = \context::instance_by_id($ra->contextid, IGNORE_MISSING);
                $add(
                    'access_guest_admin',
                    status::CRIT,
                    ['role' => $rolenames[$ra->roleid] ?? $ra->roleid],
                    [['access_loc_context', '/admin/roles/assign.php?contextid=' . $ra->contextid,
                    ['name' => $context ? $context->get_context_name(false) : $ra->contextid],
                    0]]
                );
            }
        }

        // 3. Overrides of these roles in categories (they apply to all courses below).
        foreach (self::open_roles() as $key => [$roleid, $archetype]) {
            $rs = $DB->get_recordset_sql(
                'SELECT DISTINCT rc.contextid
                                            FROM {role_capabilities} rc
                                            JOIN {context} ctx ON ctx.id = rc.contextid
                                           WHERE rc.roleid = :roleid AND ctx.contextlevel = :level AND rc.permission = :allow',
                ['roleid' => $roleid, 'level' => CONTEXT_COURSECAT, 'allow' => CAP_ALLOW]
            );
            foreach ($rs as $r) {
                $caps = self::risky_caps($roleid, $archetype, (int)$r->contextid);
                $list = $key === 'user' ? $caps['severe'] : array_merge($caps['severe'], $caps['personal']);
                if ($list) {
                    $context = \context::instance_by_id($r->contextid, IGNORE_MISSING);
                    $add(
                        'access_override_caps',
                        self::severity($list, $key),
                        ['role' => $rolenames[$roleid] ?? $roleid,
                        'caps' => self::cap_list($list), 'count' => count($list)],
                        [['access_loc_context', '/admin/roles/permissions.php?contextid=' . $r->contextid,
                        ['name' => $context ? $context->get_context_name(false) : $r->contextid],
                        0]]
                    );
                }
            }
            $rs->close();
        }

        // 4. Site settings that make personal data visible beyond the people entitled to it.
        $setting = function (string $name): array {
            return [['config_setting', '/admin/search.php?query=' . $name, ['name' => $name], 0]];
        };
        $names = ['forcelogin', 'forceloginforprofiles', 'autologinguests', 'guestloginbutton', 'opentogoogle', 'registerauth'];
        foreach ($names as $n) {
            $d['checked'][] = ['config_setting', '/admin/search.php?query=' . $n, ['name' => $n], 0];
        }
        if (empty($CFG->forcelogin) && empty($CFG->forceloginforprofiles)) {
            $add('access_profiles_public', status::WARN, [], $setting('forceloginforprofiles'));
        }
        if (!empty($CFG->autologinguests)) {
            $add('access_autologinguests', status::WARN, [], $setting('autologinguests'));
        }
        if (!empty($CFG->opentogoogle)) {
            $add('access_opentogoogle', status::WARN, [], $setting('opentogoogle'));
        }
        if (!empty($CFG->registerauth) && trim((string)($CFG->allowemailaddresses ?? '')) === '') {
            $add('access_selfregistration', status::WARN, ['auth' => $CFG->registerauth], $setting('registerauth'));
        }

        // 5. Web service tokens without IP restriction and without expiry (the app's personal tokens excepted).
        if (!empty($CFG->enablewebservices) && $DB->get_manager()->table_exists('external_tokens')) {
            $mobile = (int)$DB->get_field('external_services', 'id', ['shortname' => 'moodle_mobile_app']);
            $count = $DB->count_records_select(
                'external_tokens',
                "(iprestriction IS NULL OR iprestriction = '') AND validuntil = 0 AND externalserviceid <> :mobile",
                ['mobile' => $mobile]
            );
            if ($count) {
                $add(
                    'access_tokens',
                    status::WARN,
                    ['count' => $count],
                    [['access_loc_tokens', '/admin/webservice/tokens.php', [], 0]]
                );
            }
        }

        $d['findings'][] = ['c' => 'access_checked', 's' => status::OK, 'a' => 'info', 'p' => ['count' => count($d['checked'])]];
        $d['stats']['files'] = count($d['checked']);
        return ['privacystatus' => $privacy, 'flowstatus' => status::OK, 'details' => $d];
    }
}
