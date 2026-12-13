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
 * Tests of the test programme: verdicts on findings and the feedback file without personal data.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\feedback
 * @covers     \local_privacyscanner\external\set_feedback
 */
final class feedback_test extends \advanced_testcase {
    /**
     * Store, change and remove verdicts; progress.
     */
    public function test_verdicts(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        feedback::set('system', 'mod_forum', 'domain_unknown:0123456789ab', 'strict', 'Our own server', null, (int)$user->id);
        feedback::set('course', '5', 'ref_embed:0123456789ab', 'ok', null, null, (int)$user->id);
        $this->assertSame(['ok' => 1, 'strict' => 1, 'mild' => 0, 'total' => 2], feedback::counts());
        $this->assertSame('Our own server', feedback::get('system', 'mod_forum', 'domain_unknown:0123456789ab')->comment);

        // Changing the verdict keeps the reason; an empty verdict removes the entry.
        feedback::set('system', 'mod_forum', 'domain_unknown:0123456789ab', 'mild', null, null, (int)$user->id);
        $this->assertSame('Our own server', feedback::get('system', 'mod_forum', 'domain_unknown:0123456789ab')->comment);
        feedback::set('system', 'mod_forum', 'domain_unknown:0123456789ab', '', null, null, (int)$user->id);
        $this->assertNull(feedback::get('system', 'mod_forum', 'domain_unknown:0123456789ab'));

        feedback::set('overall', 'system', '', 'strict', 'Too low', 140, (int)$user->id);
        $this->assertSame(100, (int)feedback::get('overall', 'system', '')->expected);
    }

    /**
     * The web service checks its parameters and stores the verdict.
     */
    public function test_service(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $result = external\set_feedback::execute('system', 'mod_forum', 'domain_unknown:0123456789ab', 'ok', null);
        $this->assertSame(['verdict' => 'ok', 'comment' => '', 'total' => 1], $result);
        $this->expectException(\invalid_parameter_exception::class);
        external\set_feedback::execute('system', 'mod_forum', 'not a key', 'ok', null);
    }

    /**
     * Buttons only in tester mode and only for findings.
     */
    public function test_control(): void {
        $this->resetAfterTest();
        $this->assertSame('', feedback::control_html('system', 'mod_forum', 'domain_unknown:0123456789ab'));
        set_config('feedbackmode', 1, 'local_privacyscanner');
        $html = feedback::control_html('system', 'mod_forum', 'domain_unknown:0123456789ab');
        $this->assertStringContainsString('data-verdict="strict"', $html);
        $this->assertSame('', feedback::control_html('system', 'mod_forum', ''));
    }

    /**
     * The signature shows any change of the file; the key stays the same for the installation.
     */
    public function test_signature(): void {
        $this->resetAfterTest();
        $envelope = feedback::envelope('{"format":"x","verdicts":[{"verdict":"ok"}]}');
        $this->assertSame(['format' => 'x', 'verdicts' => [['verdict' => 'ok']]], feedback::open($envelope));
        $this->assertSame($envelope['public'], feedback::signing_public());
        $this->assertMatchesRegularExpression('/^([0-9a-f]{4} ){3}[0-9a-f]{4}$/', feedback::signing_fingerprint());

        $changed = $envelope;
        $changed['payload'] = '{"format":"x","verdicts":[{"verdict":"strict"}]}';
        $this->assertNull(feedback::open($changed));
        // Signed with another key than the one named in the file.
        $other = $envelope;
        $other['public'] = rtrim(
            strtr(base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())), '+/', '-_'),
            '='
        );
        $this->assertNull(feedback::open($other));
    }

    /**
     * Comments lose e-mail addresses, user details in addresses and phone numbers.
     */
    public function test_scrub(): void {
        $this->assertSame(
            'Ask [e-mail] or call [number], see https://example.org/x',
            feedback::scrub('Ask max.muster@school.example or call +49 761 1234567, see https://max:pw@example.org/x')
        );
    }

    /**
     * The feedback file contains findings and verdicts, but no names, contents or e-mail addresses.
     */
    public function test_file_without_personal_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Secret course of Erika Mustermann',
            'summary' => '<p>Contact erika@school.example</p><iframe src="https://www.youtube.com/embed/abc"></iframe>']);
        $student = $gen->create_user(['firstname' => 'Erika', 'lastname' => 'Mustermann', 'email' => 'erika@school.example']);
        $gen->enrol_user($student->id, $course->id);
        (new course_scanner())->run(null, 2);
        feedback::set('course', (string)$course->id, 'ref_embed:0123456789ab', 'strict', 'Mail erika@school.example', null, 2);
        feedback::set('overall', 'course', '', 'ok', '', 70, 2);
        set_config('feedbackcountry', 'DE', 'local_privacyscanner');

        $data = feedback::build();
        $json = json_encode($data);
        $this->assertSame(feedback::FORMAT, $data['format']);
        $this->assertStringNotContainsString('Mustermann', $json);
        $this->assertStringNotContainsString('school.example', $json);
        $this->assertStringNotContainsString('Secret course', $json);
        $this->assertStringNotContainsString('"courseid"', $json);

        $pseudonym = feedback::course_pseudonym((int)$course->id);
        $this->assertSame($pseudonym, feedback::course_pseudonym((int)$course->id));
        $this->assertMatchesRegularExpression('/^c[0-9a-f]{12}$/', $pseudonym);
        $courses = array_column($data['course']['courses'], null, 'course');
        $this->assertArrayHasKey($pseudonym, $courses);
        $domains = array_column(array_column($courses[$pseudonym]['findings'], 'p'), 'domain');
        $this->assertContains('youtube.com', $domains);
        // Every finding carries its key, so that verdicts can be matched to it.
        foreach ($courses[$pseudonym]['findings'] as $f) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $f['k']);
        }
        $this->assertSame('course', $data['verdicts'][0]['kind']);
        $this->assertSame($pseudonym, $data['verdicts'][0]['item']);
        $this->assertSame('Mail [e-mail]', $data['verdicts'][0]['comment']);
        $this->assertSame(70, $data['overall']['course']['expected']);
        $this->assertSame('DE', $data['context']['country']);
        $this->assertNull($data['system']);
        $this->assertSame(['pseudonym' => feedback::site_pseudonym(), 'binding' => license::binding()], $data['site']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $data['site']['binding']);
        $this->assertStringNotContainsString(license::host(), $json);
        // The download is the same content, signed and compressed.
        $envelope = json_decode(gzdecode(feedback::file()), true);
        $this->assertSame(feedback::SIGNEDFORMAT, $envelope['format']);
        $this->assertSame($data['verdicts'], feedback::open($envelope)['verdicts']);
        $this->assertSame(0, $data['verdicts'][0]['dt']);
        $this->assertSame(gmdate('Y-m-d'), $data['verdicts'][0]['date']);
        $this->assertStringEndsWith('.json.gz', feedback::filename());
    }
}
