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
 * Feedback of testers on the accuracy of findings and scores, and the feedback file without personal data.
 *
 * Giving feedback is voluntary. The plugin never transmits anything itself: the administrator downloads the file,
 * checks it in the preview and submits it as described on the plugin page.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class feedback {
    /** @var string[] Verdicts on findings and scores. */
    public const VERDICTS = ['ok', 'strict', 'mild'];

    /** @var string[] Kinds of entries. */
    public const KINDS = ['system', 'course', 'overall'];

    /** @var string[] Areas with an overall verdict. */
    public const AREAS = ['system', 'course'];

    /** @var string[] Types of organisation. */
    public const ORGTYPES = ['school', 'university', 'company', 'publicsector', 'nonprofit', 'other'];

    /** @var string[] Hosting. */
    public const HOSTINGS = ['own', 'provider', 'moodlecloud', 'other'];

    /** @var string Format of the feedback file. */
    public const FORMAT = 'local_privacyscanner_feedback';

    /** @var int Version of the format. */
    public const FORMATVERSION = 1;


    /** @var string[] Parameters of findings that are passed on (never texts, locations of content or names). */
    public const PARAMS = ['domain', 'cat', 'use', 'mode', 'kind', 'component', 'count', 'caps', 'usage', 'tables', 'reason',
        'a'];

    /** @var array|null Cache: kind => item => fkey => record. */
    protected static $cache = null;

    /**
     * All feedback entries.
     *
     * @return array kind => item => fkey => record
     */
    public static function all(): array {
        global $DB;
        if (self::$cache === null) {
            self::$cache = [];
            foreach ($DB->get_records('local_privacyscanner_feedback', null, 'id ASC') as $r) {
                self::$cache[$r->kind][$r->itemkey][$r->findingkey] = $r;
            }
        }
        return self::$cache;
    }

    /**
     * Feedback on one finding, or the overall verdict of an area (kind overall, fkey '').
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @return \stdClass|null
     */
    public static function get(string $kind, string $item, string $fkey): ?\stdClass {
        return self::all()[$kind][$item][$fkey] ?? null;
    }

    /**
     * Store or remove (empty verdict) feedback.
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @param string $verdict ok|strict|mild, '' removes the entry.
     * @param string|null $comment null keeps the stored comment.
     * @param int|null $expected Expected score (overall verdicts).
     * @param int $userid
     */
    public static function set(
        string $kind,
        string $item,
        string $fkey,
        string $verdict,
        ?string $comment,
        ?int $expected,
        int $userid
    ): void {
        global $DB;
        if (!in_array($kind, self::KINDS, true) || ($verdict !== '' && !in_array($verdict, self::VERDICTS, true))) {
            throw new \coding_exception('Invalid feedback');
        }
        $params = ['kind' => $kind, 'itemkey' => $item, 'findingkey' => $fkey];
        $existing = $DB->get_record('local_privacyscanner_feedback', $params);
        if ($verdict === '') {
            if ($existing) {
                $DB->delete_records('local_privacyscanner_feedback', ['id' => $existing->id]);
            }
            self::reset();
            return;
        }
        $rec = (object)($params + [
            'verdict' => $verdict,
            'expected' => $expected === null ? null : max(0, min(100, $expected)),
            'comment' => $comment === null ? ($existing->comment ?? '') : \core_text::substr(trim($comment), 0, 2000),
            'userid' => $userid,
            'timemodified' => time(),
        ]);
        if ($existing) {
            $rec->id = $existing->id;
            $DB->update_record('local_privacyscanner_feedback', $rec);
        } else {
            $DB->insert_record('local_privacyscanner_feedback', $rec);
        }
        self::reset();
    }

    /**
     * Reset the cache.
     */
    public static function reset(): void {
        self::$cache = null;
    }

    /**
     * Number of rated findings by verdict.
     *
     * @return array ['ok' => n, 'strict' => n, 'mild' => n, 'total' => n]
     */
    public static function counts(): array {
        $out = array_fill_keys(self::VERDICTS, 0);
        foreach (['system', 'course'] as $kind) {
            foreach (self::all()[$kind] ?? [] as $list) {
                foreach ($list as $r) {
                    $out[$r->verdict] = ($out[$r->verdict] ?? 0) + 1;
                }
            }
        }
        $out['total'] = array_sum($out);
        return $out;
    }

    /**
     * Context given by the tester (country, organisation, hosting).
     *
     * @return array
     */
    public static function context(): array {
        $config = get_config('local_privacyscanner');
        return [
            'country' => (string)($config->feedbackcountry ?? ''),
            'orgtype' => (string)($config->feedbackorgtype ?? ''),
            'hosting' => (string)($config->feedbackhosting ?? ''),
        ];
    }

    /**
     * Store the context.
     *
     * @param string $country ISO 3166 code.
     * @param string $orgtype
     * @param string $hosting
     */
    public static function set_context(string $country, string $orgtype, string $hosting): void {
        $countries = get_string_manager()->get_list_of_countries(true);
        set_config('feedbackcountry', isset($countries[$country]) ? $country : '', 'local_privacyscanner');
        set_config('feedbackorgtype', in_array($orgtype, self::ORGTYPES, true) ? $orgtype : '', 'local_privacyscanner');
        set_config('feedbackhosting', in_array($hosting, self::HOSTINGS, true) ? $hosting : '', 'local_privacyscanner');
    }

    /**
     * Remove what could identify people from a comment: e-mail addresses, web addresses with user details, phone numbers.
     *
     * @param string $text
     * @return string
     */
    public static function scrub(string $text): string {
        $text = preg_replace('~(https?://)[^/\s@]+@~i', '$1', $text);
        $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[e-mail]', $text);
        $text = preg_replace('/\+?\d[\d \/\-()]{7,}\d/', '[number]', $text);
        return \core_text::substr(trim($text), 0, 2000);
    }

    /**
     * Pseudonym of a course: stable within this site, not reversible without the site secret.
     *
     * @param int $courseid
     * @return string
     */
    public static function course_pseudonym(int $courseid): string {
        return 'c' . substr(hash_hmac('sha256', 'course:' . $courseid, self::secret()), 0, 12);
    }

    /**
     * Pseudonym of the site.
     *
     * @return string
     */
    public static function site_pseudonym(): string {
        return substr(hash_hmac('sha256', 'site', self::secret()), 0, 16);
    }

    /**
     * Secret of this site for pseudonyms (created once, never leaves the site).
     *
     * @return string
     */
    protected static function secret(): string {
        license::binding(true);
        return (string)get_config('local_privacyscanner', 'feedbacksecret');
    }

    /**
     * Parameters of a finding that may be passed on.
     *
     * @param array $f
     * @return array
     */
    protected static function finding(array $f): array {
        // Key of the finding as used by the verdicts (lets the receiver check that a verdict belongs to a real finding).
        $out = ['c' => (string)$f['c'], 'k' => substr(overrides::finding_key($f), strlen((string)$f['c']) + 1),
            's' => (int)$f['s'], 'a' => (string)($f['a'] ?? '')];
        if (!empty($f['x'])) {
            $out['x'] = 1;
            if (!empty($f['xr'])) {
                $out['xr'] = (string)$f['xr'];
            }
        }
        if (is_array($f['p'] ?? null)) {
            $p = array_intersect_key($f['p'], array_flip(self::PARAMS));
            foreach ($p as $k => $v) {
                if (is_array($v)) {
                    $p[$k] = array_values(array_filter($v, 'is_scalar'));
                } else if (!is_scalar($v)) {
                    unset($p[$k]);
                }
            }
            if ($p) {
                $out['p'] = $p;
            }
        } else if (is_string($f['p'] ?? null) && strpos($f['c'], 'runtime_') === 0) {
            // Reason codes of the configuration checks (no free text).
            $out['p'] = \core_text::substr($f['p'], 0, 60);
        }
        if (!empty($f['l']) && is_array($f['l'])) {
            // Locations in program code (file and line), not in content.
            $files = [];
            foreach (array_slice($f['l'], 0, 5) as $l) {
                // Code locations are [file, line]; locations in the configuration ([string, url, parameters]) are skipped.
                if (
                    is_array($l) && count($l) === 2 && is_string($l[0]) && is_int($l[1]) &&
                        preg_match('~^[a-z0-9_./\-]+$~i', $l[0])
                ) {
                    $files[] = $l[0] . ':' . $l[1];
                }
            }
            if ($files) {
                $out['l'] = $files;
            }
        }
        return $out;
    }

    /**
     * Feedback on a finding for the file.
     *
     * @param \stdClass $r
     * @param string $item Item as it appears in the file.
     * @return array
     */
    protected static function verdict(\stdClass $r, string $item, int $first): array {
        // Only the day and the seconds since the first verdict: shows the pace of rating, not when someone worked.
        $out = ['item' => $item, 'fkey' => $r->findingkey, 'code' => explode(':', $r->findingkey)[0],
            'verdict' => $r->verdict, 'date' => gmdate('Y-m-d', (int)$r->timemodified),
            'dt' => max(0, (int)$r->timemodified - $first)];
        $comment = self::scrub((string)$r->comment);
        if ($comment !== '') {
            $out['comment'] = $comment;
        }
        return $out;
    }

    /**
     * The feedback file: scores, findings and verdicts without personal data.
     *
     * Not included: names and contents of courses, names of people, numbers of single people, IP addresses, comments of
     * the manual ratings, locations in course content. Courses appear under a pseudonym that only this site can resolve.
     *
     * @return array
     */
    public static function build(): array {
        global $CFG, $DB;
        $plugin = \core_plugin_manager::instance()->get_plugin_info('local_privacyscanner');
        $out = [
            'format' => self::FORMAT,
            'formatversion' => self::FORMATVERSION,
            'created' => gmdate('Y-m-d'),
            // Only a pseudonym and the binding value of the site: neither its address nor its licence are passed on.
            'site' => ['pseudonym' => self::site_pseudonym(), 'binding' => license::binding(true)],
            'plugin' => ['version' => (int)$plugin->versiondisk, 'release' => (string)$plugin->release],
            'moodle' => ['release' => (string)$CFG->release, 'branch' => (string)$CFG->branch,
                'db' => $DB->get_dbfamily(), 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION],
            'context' => self::context(),
            'settings' => self::settings(),
            'addons' => self::addons(),
            'overall' => [],
            'verdicts' => [],
            'system' => null,
            'course' => null,
        ];
        foreach (self::AREAS as $area) {
            $r = self::get('overall', $area, '');
            if ($r) {
                $out['overall'][$area] = ['verdict' => $r->verdict, 'expected' => $r->expected === null ? null : (int)$r->expected,
                    'comment' => self::scrub((string)$r->comment)];
            }
        }
        $first = PHP_INT_MAX;
        foreach (['system', 'course'] as $kind) {
            foreach (self::all()[$kind] ?? [] as $list) {
                foreach ($list as $r) {
                    $first = min($first, (int)$r->timemodified);
                }
            }
        }
        foreach (self::all()['system'] ?? [] as $item => $list) {
            foreach ($list as $r) {
                $out['verdicts'][] = ['kind' => 'system'] + self::verdict($r, (string)$item, $first);
            }
        }
        foreach (self::all()['course'] ?? [] as $item => $list) {
            foreach ($list as $r) {
                $out['verdicts'][] = ['kind' => 'course'] + self::verdict($r, self::course_pseudonym((int)$item), $first);
            }
        }
        usort($out['verdicts'], function ($a, $b) {
            return $a['dt'] <=> $b['dt'];
        });

        $scan = $DB->get_record_sql(
            'SELECT * FROM {local_privacyscanner_scan} WHERE timefinished > 0 ORDER BY id DESC',
            [],
            IGNORE_MULTIPLE
        );
        if ($scan) {
            $out['system'] = self::system($scan);
        }
        $cscan = $DB->get_record_sql(
            'SELECT * FROM {local_privacyscanner_cscan} WHERE timefinished > 0 ORDER BY id DESC',
            [],
            IGNORE_MULTIPLE
        );
        if ($cscan) {
            $out['course'] = self::courses($cscan);
        }
        return $out;
    }

    /**
     * Settings that change the rating.
     *
     * @return array
     */
    protected static function settings(): array {
        global $CFG;
        $out = [];
        foreach (
            ['forcelogin', 'forceloginforprofiles', 'guestloginbutton', 'autologinguests', 'enablegravatar',
                'enablewebservices', 'allowcoursethemes', 'allowcategorythemes', 'allowuserthemes', 'theme', 'registerauth',
                'opentowebcrawlers'] as $name
        ) {
            $out[$name] = isset($CFG->$name) ? (string)$CFG->$name : null;
        }
        foreach (['ignoredomains', 'moderatedomains', 'criticaldomains'] as $name) {
            $out[$name] = rules::config_lines($name);
        }
        $out['reachperiod'] = (int)get_config('local_privacyscanner', 'reachperiod');
        return $out;
    }

    /**
     * Additional plugins with version.
     *
     * @return array
     */
    protected static function addons(): array {
        $out = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
            foreach ($plugins as $info) {
                if (!$info->is_standard()) {
                    $out[$info->component] = trim((string)$info->release . ' (' . (int)$info->versiondisk . ')');
                }
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * System scan.
     *
     * @param \stdClass $scan
     * @return array
     */
    protected static function system(\stdClass $scan): array {
        global $DB;
        $s = summary::live($scan);
        $out = ['scan' => (int)$scan->id, 'date' => gmdate('Y-m-d', (int)$scan->timestarted), 'score' => $s['score'],
            'status' => $s['overall'], 'persons' => $s['persons'], 'components' => []];
        $rs = $DB->get_recordset(
            'local_privacyscanner_result',
            ['scanid' => $scan->id],
            'component ASC',
            'id, component, plugintype, source, enabled, versiondisk, privacystatus, flowstatus, reach, score, details'
        );
        foreach ($rs as $r) {
            $d = json_decode((string)$r->details, true) ?: [];
            $relevant = array_filter($d['findings'] ?? [], function ($f) {
                return ($f['a'] ?? '') !== 'info' && ((int)$f['s'] > 0 || !empty($f['x']));
            });
            if (!$relevant && empty(self::all()['system'][$r->component])) {
                // Components without anything to rate carry no information for the calibration.
                continue;
            }
            $findings = array_map([self::class, 'finding'], $d['findings']);
            $out['components'][] = array_filter([
                'component' => $r->component,
                'type' => $r->plugintype,
                'source' => $r->source,
                'enabled' => $r->enabled === null ? null : (int)$r->enabled,
                'version' => (int)$r->versiondisk,
                'privacy' => (int)$r->privacystatus,
                'flow' => (int)$r->flowstatus,
                'score' => (int)$r->score,
                'reach' => round((float)$r->reach, 4),
                'basis' => (string)($d['reach']['basis'] ?? ''),
                'runtime' => (string)($d['runtime']['state'] ?? ''),
                'findings' => $findings,
            ], function ($v) {
                return $v !== null && $v !== '' && $v !== [];
            });
        }
        $rs->close();
        return $out;
    }

    /**
     * Course scan: courses under pseudonyms, without names, contents and locations.
     *
     * @param \stdClass $cscan
     * @return array
     */
    protected static function courses(\stdClass $cscan): array {
        global $DB;
        $s = course_summary::live($cscan);
        $out = ['scan' => (int)$cscan->id, 'date' => gmdate('Y-m-d', (int)$cscan->timestarted), 'score' => $s['score'],
            'status' => $s['flow'], 'people' => $s['people'], 'courses' => []];
        $rs = $DB->get_recordset(
            'local_privacyscanner_cresult',
            ['scanid' => $cscan->id],
            'id ASC',
            'id, courseid, visible, participants, persons, activities, privacystatus, flowstatus, score, details'
        );
        foreach ($rs as $r) {
            $d = json_decode((string)$r->details, true) ?: [];
            $findings = [];
            $rated = self::all()['course'][(string)$r->courseid] ?? [];
            foreach ($d['findings'] ?? [] as $f) {
                if ((int)$f['s'] === 0 && empty($f['x']) && !isset($rated[overrides::finding_key($f)])) {
                    // Green findings (e.g. plain links) are only passed on if they were rated.
                    continue;
                }
                $f = self::finding($f);
                // Locations in courses are content (section and activity names): never passed on.
                unset($f['l']);
                $findings[] = $f;
            }
            $out['courses'][] = [
                'course' => self::course_pseudonym((int)$r->courseid),
                'visible' => (int)$r->visible,
                'participants' => (int)$r->participants,
                'persons' => (int)$r->persons,
                'activities' => (int)$r->activities,
                'access' => (int)$r->privacystatus,
                'flow' => (int)$r->flowstatus,
                'score' => (int)$r->score,
                'findings' => $findings,
            ];
        }
        $rs->close();
        return $out;
    }

    /**
     * Page of the developer where the file is uploaded: a link the administrator opens, the server never connects to it.
     * Like all links shown to people, it is kept in the language strings.
     *
     * @return string
     */
    public static function upload_url(): string {
        return get_string('fb_uploadurl', 'local_privacyscanner');
    }

    /**
     * Whether the tester mode is switched on (buttons at the findings).
     *
     * @return bool
     */
    public static function enabled(): bool {
        return !empty(get_config('local_privacyscanner', 'feedbackmode'));
    }

    /**
     * Buttons for the feedback on a finding (tester mode only).
     *
     * @param string $kind system|course
     * @param string $item
     * @param string $fkey
     * @return string HTML
     */
    public static function control_html(string $kind, string $item, string $fkey): string {
        if (!self::enabled() || $fkey === '' || !in_array($kind, ['system', 'course'], true)) {
            return '';
        }
        $r = self::get($kind, $item, $fkey);
        $current = $r->verdict ?? '';
        $buttons = '';
        foreach (self::VERDICTS as $verdict) {
            $active = $current === $verdict;
            $buttons .= \html_writer::tag('button', s(get_string('fb_' . $verdict, 'local_privacyscanner')), [
                'type' => 'button',
                'class' => 'btn btn-sm ' . ($active ? 'btn-secondary active' : 'btn-outline-secondary'),
                'data-verdict' => $verdict,
                'aria-pressed' => $active ? 'true' : 'false',
                'title' => get_string('fb_' . $verdict . '_help', 'local_privacyscanner'),
            ]);
        }
        $comment = (string)($r->comment ?? '');
        $editor = \html_writer::div(
            \html_writer::tag('textarea', s($comment), ['class' => 'form-control form-control-sm', 'rows' => 2,
                'maxlength' => 2000, 'placeholder' => get_string('fb_reason_placeholder', 'local_privacyscanner'),
                'aria-label' => get_string('fb_reason', 'local_privacyscanner')]) .
            \html_writer::tag('button', get_string('savechanges'), ['type' => 'button',
                'class' => 'btn btn-sm btn-primary mt-1', 'data-action' => 'fbsave']),
            'local-privacyscanner-fbreason mt-1',
            in_array($current, ['strict', 'mild'], true) ? [] : ['hidden' => 'hidden']
        );
        return \html_writer::div(
            \html_writer::span(s(get_string('fb_question', 'local_privacyscanner')), 'small text-muted d-block') .
            \html_writer::div($buttons, 'btn-group btn-group-sm', ['role' => 'group',
                'aria-label' => get_string('fb_question', 'local_privacyscanner')]) . $editor,
            'local-privacyscanner-fb mt-2',
            ['data-kind' => $kind, 'data-item' => $item, 'data-fkey' => $fkey]
        );
    }

    /**
     * Name of the feedback file.
     *
     * @return string
     */
    public static function filename(): string {
        return 'privacyscanner-feedback-' . self::site_pseudonym() . '-' . gmdate('Ymd') . '.json.gz';
    }

    /**
     * Feedback file as JSON (readable, for the preview).
     *
     * @param bool $pretty
     * @return string
     */
    public static function json(bool $pretty = true): string {
        return json_encode(self::build(), ($pretty ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @var string Format of the signed feedback file. */
    public const SIGNEDFORMAT = 'local_privacyscanner_feedback_signed';

    /**
     * Signing key pair of this installation (created once; the secret key never leaves the platform).
     *
     * It proves that a feedback file was not changed after the download and that later files come from the same
     * installation. It cannot prove that the plugin itself was unmodified.
     *
     * @return string Key pair (binary).
     */
    protected static function signing_pair(): string {
        $stored = (string)get_config('local_privacyscanner', 'feedbacksignkey');
        $pair = $stored !== '' ? base64_decode($stored, true) : false;
        if ($pair === false || strlen($pair) !== SODIUM_CRYPTO_SIGN_KEYPAIRBYTES) {
            $pair = sodium_crypto_sign_keypair();
            set_config('feedbacksignkey', base64_encode($pair), 'local_privacyscanner');
        }
        return $pair;
    }

    /**
     * Public signing key of this installation (base64url).
     *
     * @return string
     */
    public static function signing_public(): string {
        return rtrim(strtr(base64_encode(sodium_crypto_sign_publickey(self::signing_pair())), '+/', '-_'), '=');
    }

    /**
     * Short fingerprint of the signing key, as shown on the feedback page.
     *
     * @return string
     */
    public static function signing_fingerprint(): string {
        return implode(' ', str_split(substr(hash('sha256', self::signing_public()), 0, 16), 4));
    }

    /**
     * Signed envelope: the feedback as JSON text, its signature and the public key of this installation.
     *
     * @param string|null $payload JSON text to sign (default: the current feedback).
     * @return array
     */
    public static function envelope(?string $payload = null): array {
        $payload = $payload ?? self::json(false);
        $pair = self::signing_pair();
        return [
            'format' => self::SIGNEDFORMAT,
            'formatversion' => 1,
            'alg' => 'ed25519',
            'public' => self::signing_public(),
            'signature' => rtrim(strtr(base64_encode(sodium_crypto_sign_detached(
                $payload,
                sodium_crypto_sign_secretkey($pair)
            )), '+/', '-_'), '='),
            'payload' => $payload,
        ];
    }

    /**
     * Check a signed envelope (as the receiver does).
     *
     * @param array $envelope
     * @return array|null The feedback, or null if the signature does not match.
     */
    public static function open(array $envelope): ?array {
        $b64d = function (string $s) {
            return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        };
        $public = $b64d((string)($envelope['public'] ?? ''));
        $signature = $b64d((string)($envelope['signature'] ?? ''));
        $payload = (string)($envelope['payload'] ?? '');
        if (
            ($envelope['format'] ?? '') !== self::SIGNEDFORMAT || $public === false || $signature === false ||
                strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES ||
                !sodium_crypto_sign_verify_detached($signature, $payload, $public)
        ) {
            return null;
        }
        $data = json_decode($payload, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Feedback file as downloaded: the signed envelope, compressed with gzip.
     *
     * @return string
     */
    public static function file(): string {
        return gzencode(json_encode(self::envelope(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 9);
    }
}
