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
 * Tests of the check of roles and access settings.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\access_scanner
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\access_scanner::class)]
final class access_scanner_test extends \advanced_testcase {
    /**
     * Codes of the findings with their traffic light.
     *
     * @return array code => status
     */
    protected function codes(): array {
        $out = [];
        foreach ((new access_scanner())->analyse()['details']['findings'] as $f) {
            $out[$f['c']] = max($out[$f['c']] ?? 0, (int)$f['s']);
        }
        return $out;
    }

    /**
     * Default site: no findings.
     */
    public function test_defaults(): void {
        $this->resetAfterTest();
        set_config('forceloginforprofiles', 1);
        $result = (new access_scanner())->analyse();
        $this->assertSame(status::OK, $result['privacystatus']);
        $this->assertSame(['access_checked' => status::OK], $this->codes());
    }

    /**
     * Risky capabilities of the guest role and of all logged-in people.
     */
    public function test_role_capabilities(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('forceloginforprofiles', 1);
        $syscontext = \context_system::instance();
        assign_capability('moodle/site:config', CAP_ALLOW, $CFG->guestroleid, $syscontext->id, true);
        assign_capability('moodle/user:viewalldetails', CAP_ALLOW, $CFG->defaultuserroleid, $syscontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $codes = $this->codes();
        $this->assertSame(status::CRIT, $codes['access_guest_caps']);
        $this->assertSame(status::WARN, $codes['access_user_personal']);
        $this->assertSame(status::CRIT, (new access_scanner())->analyse()['privacystatus']);
    }

    /**
     * Capabilities without effect in these roles do not count; creating tokens only with open web services.
     */
    public function test_ineffective_capabilities(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        set_config('forceloginforprofiles', 1);
        $syscontext = \context_system::instance();
        assign_capability('block/html:addinstance', CAP_ALLOW, $CFG->defaultuserroleid, $syscontext->id, true);
        assign_capability('moodle/webservice:createtoken', CAP_ALLOW, $CFG->defaultuserroleid, $syscontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        set_config('enablewebservices', 0);
        $this->assertSame(['access_checked' => status::OK], $this->codes());

        // Web services on and a service that everybody may use: creating tokens counts, as orange.
        set_config('enablewebservices', 1);
        $DB->insert_record('external_services', ['name' => 'Open service', 'shortname' => 'openservice', 'enabled' => 1,
            'restrictedusers' => 0, 'timecreated' => time(), 'downloadfiles' => 0, 'uploadfiles' => 0]);
        $codes = $this->codes();
        $this->assertSame(status::WARN, $codes['access_user_personal']);
        $this->assertArrayNotHasKey('access_user_caps', $codes);
        // Code injection only (creating courses): orange for logged-in people, critical for guests.
        assign_capability('moodle/course:create', CAP_ALLOW, $CFG->defaultuserroleid, $syscontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertSame(status::WARN, $this->codes()['access_user_caps']);
        $this->assertSame(status::CRIT, access_scanner::severity(['moodle/course:create'], 'guest'));
        $this->assertSame(status::CRIT, access_scanner::severity(['moodle/site:config'], 'user'));
        $this->assertSame(status::WARN, access_scanner::severity(['moodle/course:create'], 'frontpage'));
    }

    /**
     * Privileged role of the guest account, category override, public profiles and other settings.
     */
    public function test_guest_account_and_settings(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $manager = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($manager, $CFG->siteguest, \context_system::instance()->id);
        $category = $this->getDataGenerator()->create_category();
        assign_capability(
            'moodle/course:update',
            CAP_ALLOW,
            $CFG->guestroleid,
            \context_coursecat::instance($category->id)->id,
            true
        );
        set_config('forcelogin', 0);
        set_config('forceloginforprofiles', 0);
        set_config('autologinguests', 1);
        set_config('opentogoogle', 1);
        set_config('registerauth', 'email');
        set_config('allowemailaddresses', '');
        $codes = $this->codes();
        $this->assertSame(status::CRIT, $codes['access_guest_admin']);
        $this->assertSame(status::CRIT, $codes['access_override_caps']);
        foreach (['access_profiles_public', 'access_autologinguests', 'access_opentogoogle', 'access_selfregistration'] as $c) {
            $this->assertSame(status::WARN, $codes[$c], $c);
        }
        // Restricting self-registration to a domain removes that finding.
        set_config('allowemailaddresses', 'example.org');
        $this->assertArrayNotHasKey('access_selfregistration', $this->codes());
    }

    /**
     * The pseudo component is part of the system-wide scan and counts with full reach.
     */
    public function test_in_scan(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        assign_capability('moodle/site:config', CAP_ALLOW, $CFG->guestroleid, \context_system::instance()->id, true);
        $scanid = (new scanner())->run(null, 2);
        $rec = $DB->get_record('local_privacyscanner_result', ['scanid' => $scanid, 'component' => access_scanner::COMPONENT]);
        $this->assertEquals(status::CRIT, $rec->privacystatus);
        $this->assertEquals(1, (float)$rec->reach);
        $this->assertLessThan(50, (int)$rec->score);
        // A critical entry for everybody makes the platform red.
        $sum = summary::live($DB->get_record('local_privacyscanner_scan', ['id' => $scanid]));
        $this->assertSame(status::CRIT, $sum['overall']);
    }
}
