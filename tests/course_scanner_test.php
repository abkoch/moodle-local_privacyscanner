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
 * Tests of the course-wide scan (PRO feature; tested directly without licence check).
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\course_scanner
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\course_scanner::class)]
final class course_scanner_test extends \advanced_testcase {
    /**
     * Embedded content, scripts and links in course texts.
     */
    public function test_course_content(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $clean = $gen->create_course(['summary' => '<p>Welcome</p>']);
        $course = $gen->create_course(['summary' =>
            '<iframe src="https://www.youtube.com/embed/abc"></iframe>' .
            '<script src="https://www.googletagmanager.com/gtag/js"></script>' .
            '<a href="https://vimeo.com/channels">Videos</a>']);
        $gen->create_module('page', ['course' => $course->id,
            'content' => '<img src="https://pixel.stats-vendor.com/p.gif" alt="">']);

        $scanid = (new course_scanner())->run(null, 2);
        $this->assertGreaterThan(0, $DB->get_field('local_privacyscanner_cscan', 'timefinished', ['id' => $scanid]));

        $rec = $DB->get_record('local_privacyscanner_cresult', ['scanid' => $scanid, 'courseid' => $clean->id], '*', MUST_EXIST);
        $this->assertEquals(status::OK, $rec->flowstatus);
        $this->assertEquals(100, $rec->score);

        $rec = $DB->get_record('local_privacyscanner_cresult', ['scanid' => $scanid, 'courseid' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(status::CRIT, $rec->flowstatus);
        $this->assertLessThan(50, (int)$rec->score);
        $codes = [];
        foreach (json_decode($rec->details, true)['findings'] as $f) {
            if (isset($f['p']['domain'])) {
                $codes[$f['p']['domain']] = $f['c'];
            }
        }
        $this->assertSame('ref_script', $codes['googletagmanager.com']);
        $this->assertSame('ref_embed', $codes['youtube.com']);
        $this->assertSame('ref_link', $codes['vimeo.com']);
        $this->assertArrayHasKey('pixel.stats-vendor.com', $codes);
        // Links do not count as embedded content.
        $this->assertEquals(3, $rec->domaincount);
    }

    /**
     * Guest access, self enrolment and overrides, depending on visibility and visible contributions.
     */
    public function test_course_access(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        set_config('guestloginbutton', 1);
        set_config('autologinguests', 0);
        $public = $gen->create_course();
        $hidden = $gen->create_course(['visible' => 0]);
        $selfcourse = $gen->create_course();
        $override = $gen->create_course();
        $user = $gen->create_user();
        foreach ([$public, $hidden, $selfcourse] as $course) {
            $forum = $gen->create_module('forum', ['course' => $course->id]);
            $gen->get_plugin_generator('mod_forum')->create_discussion(['course' => $course->id, 'forum' => $forum->id,
                'userid' => $user->id]);
        }
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['enrol' => 'guest', 'courseid' => $public->id]);
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['enrol' => 'guest', 'courseid' => $hidden->id]);
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['enrol' => 'self', 'courseid' => $selfcourse->id]);
        $DB->set_field('enrol', 'customint6', 1, ['enrol' => 'self', 'courseid' => $selfcourse->id]);
        assign_capability('moodle/course:update', CAP_ALLOW, $CFG->guestroleid, \context_course::instance($override->id)->id, true);

        $scanid = (new course_scanner())->run(null, 2);
        $codes = function (int $courseid) use ($DB, &$scanid): array {
            $rec = $DB->get_record('local_privacyscanner_cresult', ['scanid' => $scanid, 'courseid' => $courseid]);
            $out = ['status' => (int)$rec->privacystatus];
            foreach (json_decode($rec->details, true)['findings'] as $f) {
                $out[$f['c']] = (int)$f['s'];
            }
            return $out;
        };
        $c = $codes($public->id);
        $this->assertSame(status::CRIT, $c['access_guest_public']);
        $this->assertSame(status::CRIT, $c['status']);
        $c = $codes($hidden->id);
        $this->assertArrayNotHasKey('access_guest_public', $c);
        $this->assertArrayHasKey('access_hidden', $c);
        $this->assertSame(status::OK, $c['status']);
        $this->assertSame(status::WARN, $codes($selfcourse->id)['access_self_registered']);
        $this->assertSame(status::CRIT, $codes($override->id)['access_override_caps']);

        // Without guest login for people who are not logged in, the contributions are visible to logged-in people only.
        set_config('guestloginbutton', 0);
        $scanid = (new course_scanner())->run(null, 2);
        $this->assertSame(status::WARN, $codes($public->id)['access_guest_registered']);
    }

    /**
     * Score of all courses: average over the people, for each of whom the weakest course counts.
     */
    public function test_score_per_person(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $critical = $gen->create_course(['summary' => '<script src="https://www.googletagmanager.com/gtag/js"></script>']);
        $video = $gen->create_course(['summary' => '<iframe src="https://www.youtube.com/embed/x"></iframe>']);
        $clean = $gen->create_course(['summary' => '<p>Text</p>']);
        $unused = $gen->create_course(['summary' => '<script src="https://www.googletagmanager.com/gtag/js"></script>']);
        $users = [];
        for ($i = 0; $i < 4; $i++) {
            $users[$i] = $gen->create_user();
        }
        foreach ([[0, $critical], [0, $clean], [1, $video], [2, $clean]] as [$i, $course]) {
            $DB->insert_record('user_lastaccess', ['userid' => $users[$i]->id, 'courseid' => $course->id,
                'timeaccess' => time() - DAYSECS]);
        }
        $scanid = (new course_scanner())->run(null, 2);
        $scores = $DB->get_records_menu('local_privacyscanner_cresult', ['scanid' => $scanid], '', 'courseid, score');
        $persons = $DB->get_records_menu('local_privacyscanner_cresult', ['scanid' => $scanid], '', 'courseid, persons');
        $this->assertEquals(1, $persons[$critical->id]);
        $this->assertEquals(2, $persons[$clean->id]);
        $this->assertEquals(0, $persons[$unused->id]);

        $sum = course_summary::live($DB->get_record('local_privacyscanner_cscan', ['id' => $scanid]));
        $this->assertSame(3, $sum['people']['total']);
        $this->assertSame([1, 1, 1], $sum['people']['exposed']);
        $expected = ($scores[$critical->id] + $scores[$video->id] + 100) / 3;
        $this->assertEqualsWithDelta($expected, $sum['area']['raw'], 0.1);
        // A critical course is used: at most 89.
        $this->assertLessThanOrEqual(89, $sum['score']);
        // The unused critical course does not change the score but is reported.
        $this->assertSame(1, $sum['unusedcritical']);
        $this->assertSame([(int)$critical->id], $sum['critical']);

        // Accepting the critical course as unproblematic changes the summary (cache per state of the ratings).
        overrides::set('course', (string)$critical->id, '', true, 'Consent obtained', 2);
        overrides::reset_cache();
        $sum2 = course_summary::live($DB->get_record('local_privacyscanner_cscan', ['id' => $scanid]));
        $this->assertGreaterThan($sum['area']['raw'], $sum2['area']['raw']);
        $this->assertSame([2, 1, 0], $sum2['people']['exposed']);
    }

    /**
     * Only content participants actually load counts: hidden activities, consent placeholders, media filter, privacy mode.
     */
    public function test_effective_content(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['summary' => '<p>Video: https://www.youtube.com/watch?v=abc</p>']);
        $gen->create_module('page', ['course' => $course->id,
            'content' => '<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>' .
                '<iframe data-src="https://player.vimeo.com/video/1" class="cookieconsent-optin"></iframe>']);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'visible' => 0,
            'content' => '<script src="https://www.googletagmanager.com/gtag/js"></script>']);
        // The multimedia filter is switched off for this course: the plain link stays a link.
        filter_set_global_state('mediaplugin', TEXTFILTER_ON);
        filter_set_local_state('mediaplugin', \context_course::instance($course->id)->id, TEXTFILTER_OFF);

        $scanid = (new course_scanner())->run(null, 2);
        $rec = $DB->get_record('local_privacyscanner_cresult', ['scanid' => $scanid, 'courseid' => $course->id]);
        $findings = [];
        foreach (json_decode($rec->details, true)['findings'] as $f) {
            $findings[$f['c'] . '|' . ($f['p']['domain'] ?? '')] = $f;
        }
        // Tracking script only in a hidden page: only potential.
        $script = $findings['ref_script|googletagmanager.com'];
        $this->assertSame(1, $script['x']);
        $this->assertSame('hiddencontent', $script['xr']);
        // Privacy-friendly video: still orange, risk halved.
        $video = $findings['ref_embed|youtube-nocookie.com'];
        $this->assertSame('privacy', $video['p']['mode']);
        $this->assertEqualsWithDelta(0.7 * 0.5 * risk::PRIVACYMODE, risk::parts($video)['raw'], 0.0001);
        // Loaded only after consent.
        $this->assertArrayHasKey('ref_consent|player.vimeo.com', $findings);
        $this->assertArrayNotHasKey('ref_embed|player.vimeo.com', $findings);
        // No automatic player without the media filter.
        $this->assertArrayNotHasKey('ref_autoembed|youtube.com', $findings);
        // The course is not critical: the critical script is not in effect.
        $this->assertEquals(status::WARN, $rec->flowstatus);

        // Visible again: in effect.
        $DB->set_field('course_modules', 'visible', 1, ['id' => $hidden->cmid]);
        $scanid = (new course_scanner())->run(null, 2);
        $this->assertEquals(status::CRIT, $DB->get_field(
            'local_privacyscanner_cresult',
            'flowstatus',
            ['scanid' => $scanid, 'courseid' => $course->id]
        ));
    }

    /**
     * Content loaded from social networks reaches them; the Meta pixel is tracking; a plain link stays harmless.
     */
    public function test_social_networks(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['summary' => '<p><a href="https://www.facebook.com/college">Follow us</a></p>']);
        $gen->create_module('page', ['course' => $course->id,
            'content' => '<img src="https://www.facebook.com/tr?id=1&ev=PageView" width="1" height="1" alt="">' .
                '<img src="https://www.instagram.com/p/abc/media" alt="Post">']);
        $scanid = (new course_scanner())->run(null, 2);
        $rec = $DB->get_record('local_privacyscanner_cresult', ['scanid' => $scanid, 'courseid' => $course->id]);
        $cats = [];
        foreach (json_decode($rec->details, true)['findings'] as $f) {
            $cats[$f['c'] . '|' . ($f['p']['domain'] ?? '')][] = [$f['p']['cat'] ?? '', (int)$f['s']];
        }
        $this->assertContains(['sociallink', status::OK], $cats['ref_link|facebook.com']);
        $this->assertContains(['tracking', status::CRIT], $cats['ref_resource|facebook.com']);
        // Weighted like other social network content: recipient × usage (an image is orange, a script red).
        $this->assertSame('social', $cats['ref_resource|instagram.com'][0][0]);
        $this->assertSame(status::WARN, $cats['ref_resource|instagram.com'][0][1]);
    }
}
