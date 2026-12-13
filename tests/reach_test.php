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
 * Tests of the reach of components and the people per course.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\reach
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\reach::class)]
final class reach_test extends \advanced_testcase {
    /**
     * Component entry.
     *
     * @param string $component
     * @param string $source
     * @param int|null $enabled
     * @return array
     */
    protected function c(string $component, string $source = 'standard', ?int $enabled = 1): array {
        [$type, $name] = \core_component::normalize_component($component);
        return ['component' => $component, 'type' => $type, 'name' => $name, 'source' => $source, 'enabled' => $enabled];
    }

    /**
     * Two courses, four active people: two use the course with a forum, one the other course, one no course.
     *
     * @return array [course with forum, other course, users]
     */
    protected function setup_site(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $a = $gen->create_course();
        $b = $gen->create_course();
        $gen->create_module('forum', ['course' => $a->id]);
        $users = [];
        for ($i = 0; $i < 4; $i++) {
            $users[$i] = $gen->create_user();
            $DB->set_field('user', 'lastaccess', time() - DAYSECS, ['id' => $users[$i]->id]);
        }
        foreach ([[0, $a], [1, $a], [2, $b]] as [$i, $course]) {
            $DB->insert_record('user_lastaccess', ['userid' => $users[$i]->id, 'courseid' => $course->id,
                'timeaccess' => time() - DAYSECS]);
        }
        return [$a, $b, $users];
    }

    /**
     * Reach from the course accesses of the reference period.
     */
    public function test_course_based_reach(): void {
        $this->resetAfterTest();
        $this->setup_site();
        $reach = new reach();
        $this->assertSame('persons', $reach->basis());
        $this->assertSame(4, $reach->total());

        $forum = $reach->component($this->c('mod_forum'));
        $this->assertSame('courses', $forum['basis']);
        $this->assertEqualsWithDelta(0.5, $forum['reach'], 0.0001);
        $this->assertSame(2, $forum['count']);

        // Not used: only potential.
        $assign = $reach->component($this->c('mod_assign'));
        $this->assertSame('unused', $assign['basis']);
        $this->assertSame(0.0, $assign['reach']);
        // Subplugins follow their activity.
        $this->assertSame(0.0, $reach->component($this->c('assignsubmission_file'))['reach']);
        // The manual enrolment method is used in both courses: three of four people.
        $this->assertEqualsWithDelta(0.75, $reach->component($this->c('enrol_manual'))['reach'], 0.0001);
    }

    /**
     * Site-wide reach, disabled plugins and authentication.
     */
    public function test_sitewide_and_disabled(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setup_site();
        $reach = new reach();
        // Disabled and nothing of it is executed: only potential; disabled but executed parts: in effect.
        $this->assertSame(0.0, $reach->component(
            $this->c('mod_forum', 'standard', 0),
            ['runtime' => ['state' => 'inactive']]
        )['reach']);
        $this->assertSame('disabledevents', $reach->component(
            $this->c('tool_x', 'addon', 0),
            ['runtime' => ['state' => 'unknown']]
        )['basis']);
        $this->assertSame('disabledmod', $reach->component(
            $this->c('mod_forum', 'standard', 0),
            ['runtime' => ['state' => 'unknown']]
        )['basis']);
        $this->assertSame(1.0, $reach->component(config_scanner::component())['reach']);
        $this->assertSame(1.0, $reach->component(access_scanner::component())['reach']);
        $core = ['component' => 'core_user', 'type' => 'core', 'name' => 'user', 'source' => 'core', 'enabled' => null];
        $this->assertSame('core', $reach->component($core)['basis']);
        $this->assertSame('sitetheme', $reach->component($this->c('theme_' . $CFG->theme))['basis']);
        // All four active people log in manually.
        $this->assertEqualsWithDelta(1.0, $reach->component($this->c('auth_manual'))['reach'], 0.0001);
        $this->assertSame('unused', $reach->component($this->c('auth_email'))['basis']);
        // A theme that is not the site theme and not allowed for courses: only potential.
        set_config('allowcoursethemes', 0);
        $other = $CFG->theme === 'boost' ? 'classic' : 'boost';
        $this->assertSame('themeunused', (new reach())->component($this->c('theme_' . $other))['basis']);
        // Themes are rated by their use, even if they had hook callbacks running on every page.
        $this->assertSame('themeunused', (new reach())->component($this->c('theme_' . $other, 'addon', 0))['basis']);
        filter_set_global_state('multilang', TEXTFILTER_ON);
        $this->assertSame('filteron', (new reach())->component($this->c('filter_multilang'))['basis']);
    }

    /**
     * Activities that only editing roles can see.
     */
    public function test_hidden_activities(): void {
        global $DB;
        $this->resetAfterTest();
        [$a] = $this->setup_site();
        // The only forum is hidden: editing roles only.
        $DB->set_field('course_modules', 'visible', 0, ['course' => $a->id]);
        $forum = (new reach())->component($this->c('mod_forum'));
        $this->assertSame('hiddenonly', $forum['basis']);
        $this->assertEqualsWithDelta(0.5 * reach::EDITINGSHARE, $forum['reach'], 0.0001);
    }

    /**
     * People per course, and the fallbacks without person data.
     */
    public function test_course_persons_and_fallback(): void {
        global $DB;
        $this->resetAfterTest();
        [$a, $b] = $this->setup_site();
        [$persons, $basis] = reach::course_persons(reach::since(time()));
        $this->assertSame('access', $basis);
        $this->assertSame(2, $persons[$a->id]);
        $this->assertSame(1, $persons[$b->id]);

        // Accesses before the reference period do not count; then the active enrolments are used.
        $DB->set_field('user_lastaccess', 'timeaccess', time() - 400 * DAYSECS);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $a->id);
        [$persons, $basis] = reach::course_persons(reach::since(time()));
        $this->assertSame('enrolment', $basis);
        $this->assertSame(1, $persons[$a->id]);
        $this->assertSame(1, (new reach())->total());

        // Without any person data: share of the courses (one of two courses has a forum).
        $DB->delete_records('user_enrolments');
        $reach = new reach();
        $this->assertSame('courses', $reach->basis());
        $this->assertEqualsWithDelta(0.5, $reach->component($this->c('mod_forum'))['reach'], 0.0001);
    }
}
