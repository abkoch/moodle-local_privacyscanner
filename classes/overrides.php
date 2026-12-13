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
 * Manual ratings ("unproblematic") and comments for entries and findings.
 *
 * Overrides are stored independently of a scan (keyed by component or course id and a stable finding key),
 * so they apply to all previous and future scans. Accepted entries or findings do not count in the overall rating.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overrides {
    /** @var string[] Supported kinds. */
    public const KINDS = ['system', 'course'];

    /** @var array Cache: kind => item => fkey => record. */
    protected static $cache = [];

    /**
     * Stable key of a finding (independent of counts and language).
     *
     * @param array $f
     * @return string
     */
    public static function finding_key(array $f): string {
        $p = $f['p'] ?? null;
        $sig = '';
        if (is_array($p)) {
            $keep = array_intersect_key($p, array_flip(['domain', 'host', 'name', 'component', 'names', 'cat']));
            ksort($keep);
            $sig = json_encode($keep);
        } else if (is_string($p)) {
            $sig = $p;
        }
        return $f['c'] . ':' . substr(md5($sig), 0, 12);
    }

    /**
     * All overrides of a kind.
     *
     * @param string $kind
     * @return array item => fkey => record
     */
    public static function load(string $kind): array {
        global $DB;
        if (!isset(self::$cache[$kind])) {
            self::$cache[$kind] = [];
            $rs = $DB->get_recordset('local_privacyscanner_rating', ['kind' => $kind]);
            foreach ($rs as $r) {
                self::$cache[$kind][$r->itemkey][$r->findingkey] = $r;
            }
            $rs->close();
        }
        return self::$cache[$kind];
    }

    /**
     * Revision of the manual ratings of a kind (changes whenever a rating is set or removed).
     *
     * @param string $kind
     * @return string
     */
    public static function revision(string $kind): string {
        $parts = [];
        foreach (self::load($kind) as $item => $list) {
            foreach ($list as $fkey => $r) {
                if ($r->accepted) {
                    $parts[] = $item . '|' . $fkey;
                }
            }
        }
        sort($parts);
        return md5(implode("\n", $parts));
    }

    /**
     * Reset the cache.
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }

    /**
     * Get one override.
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey '' = whole entry
     * @return \stdClass|null
     */
    public static function get(string $kind, string $item, string $fkey = ''): ?\stdClass {
        return self::load($kind)[$item][$fkey] ?? null;
    }

    /**
     * Store an override (deleted if neither accepted nor commented).
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @param bool $accepted
     * @param string $comment
     * @param int $userid
     */
    public static function set(string $kind, string $item, string $fkey, bool $accepted, string $comment, int $userid): void {
        global $DB;
        $comment = trim($comment);
        $params = ['kind' => $kind, 'itemkey' => $item, 'findingkey' => $fkey];
        $existing = $DB->get_record('local_privacyscanner_rating', $params);
        if (!$accepted && $comment === '') {
            if ($existing) {
                $DB->delete_records('local_privacyscanner_rating', ['id' => $existing->id]);
            }
        } else if ($existing) {
            $existing->accepted = (int)$accepted;
            $existing->comment = $comment;
            $existing->userid = $userid;
            $existing->timemodified = time();
            $DB->update_record('local_privacyscanner_rating', $existing);
        } else {
            $DB->insert_record('local_privacyscanner_rating', (object)($params + [
                'accepted' => (int)$accepted,
                'comment' => $comment,
                'userid' => $userid,
                'timemodified' => time(),
            ]));
        }
        self::reset_cache();
    }

    /**
     * Whether an item (entry or any of its findings) has a comment.
     *
     * @param string $kind
     * @param string $item
     * @return bool
     */
    public static function has_comment(string $kind, string $item): bool {
        foreach (self::load($kind)[$item] ?? [] as $r) {
            if ((string)$r->comment !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * All comments of an item as text lines.
     *
     * @param string $kind
     * @param string $item
     * @return string[]
     */
    public static function comments(string $kind, string $item): array {
        $out = [];
        foreach (self::load($kind)[$item] ?? [] as $r) {
            if ((string)$r->comment !== '') {
                $out[] = $r->comment;
            }
        }
        return $out;
    }

    /**
     * Data of an override cell (rendered as switch in the web UI, as text in exports).
     *
     * @param string $kind
     * @param string $item
     * @param string $fkey
     * @return array
     */
    public static function cell(string $kind, string $item, string $fkey = ''): array {
        $r = self::get($kind, $item, $fkey);
        return ['override' => [
            'kind' => $kind,
            'item' => $item,
            'fkey' => $fkey,
            'accepted' => $r ? (bool)$r->accepted : false,
            'comment' => $r ? (string)$r->comment : '',
        ]];
    }

    /**
     * Apply overrides to a result record and set effective statuses.
     *
     * Sets ->raw{privacy,flow}status, ->base{privacy,flow}status, ->baserisk, ->basecount and ->basescore (without
     * entry override), ->risk, ->findingscount, ->score, ->accepted (entry accepted), ->overridden and ->hascomment.
     *
     * @param string $kind system|course
     * @param \stdClass $rec Result record; ->d (decoded details) is loaded if needed.
     */
    public static function apply(string $kind, \stdClass $rec): void {
        global $DB;
        $item = self::item_key($kind, $rec);
        $ov = self::load($kind)[$item] ?? [];
        $rec->rawprivacystatus = (int)($rec->privacystatus ?? 0);
        $rec->rawflowstatus = (int)$rec->flowstatus;
        $rec->accepted = !empty($ov['']) && $ov['']->accepted;
        $rec->hascomment = self::has_comment($kind, $item);
        $findingoverrides = array_filter($ov, function ($r, $k) {
            return $k !== '' && $r->accepted;
        }, ARRAY_FILTER_USE_BOTH);
        if ($findingoverrides) {
            if (!isset($rec->d)) {
                $table = $kind === 'course' ? 'local_privacyscanner_cresult' : 'local_privacyscanner_result';
                $rec->d = json_decode((string)$DB->get_field($table, 'details', ['id' => $rec->id]), true) ?: [];
            }
            $privacy = status::OK;
            $flow = status::OK;
            foreach ($rec->d['findings'] ?? [] as $f) {
                if (isset($findingoverrides[self::finding_key($f)]) || !empty($f['x'])) {
                    continue;
                }
                if ($f['a'] === 'privacy' || $f['a'] === 'access') {
                    $privacy = max($privacy, (int)$f['s']);
                } else if ($f['a'] === 'flow') {
                    $flow = max($flow, (int)$f['s']);
                }
            }
            $rec->privacystatus = $privacy;
            $rec->flowstatus = $flow;
            $skip = function ($f) use ($findingoverrides) {
                return isset($findingoverrides[self::finding_key($f)]);
            };
            $rec->risk = risk::load($rec->d['findings'] ?? [], $skip);
            $rec->findingscount = risk::count($rec->d['findings'] ?? [], $skip);
            $rec->score = score::compute(max((int)($rec->privacystatus ?? 0), (int)$rec->flowstatus), (float)$rec->risk);
        }
        if ($kind === 'system' && ($rec->component ?? '') === config_scanner::COMPONENT) {
            // The website configuration has no plugin name: show it in the current language.
            $rec->displayname = get_string('siteconfig', 'local_privacyscanner');
        } else if ($kind === 'system' && ($rec->component ?? '') === access_scanner::COMPONENT) {
            $rec->displayname = get_string('siteaccess', 'local_privacyscanner');
        }
        $rec->baseprivacystatus = (int)($rec->privacystatus ?? 0);
        $rec->baseflowstatus = (int)$rec->flowstatus;
        $rec->baserisk = (float)($rec->risk ?? 0);
        $rec->basecount = (int)($rec->findingscount ?? 0);
        $rec->basescore = (int)($rec->score ?? 100);
        $rec->risk = $rec->baserisk;
        $rec->findingscount = $rec->basecount;
        $rec->score = $rec->basescore;
        if ($rec->accepted) {
            $rec->privacystatus = status::OK;
            $rec->flowstatus = status::OK;
            $rec->risk = 0.0;
            $rec->findingscount = 0;
            $rec->score = 100;
        }
        $rec->overridden = $rec->accepted || $findingoverrides;
    }

    /**
     * Item key of a result record.
     *
     * @param string $kind
     * @param \stdClass $rec
     * @return string
     */
    public static function item_key(string $kind, \stdClass $rec): string {
        return $kind === 'course' ? (string)$rec->courseid : (string)$rec->component;
    }

    /**
     * Is a finding accepted?
     *
     * @param string $kind
     * @param string $item
     * @param array $f
     * @return bool
     */
    public static function finding_accepted(string $kind, string $item, array $f): bool {
        $r = self::get($kind, $item, self::finding_key($f));
        return $r && $r->accepted;
    }

    /**
     * Text of an override for exports (accepted marker and comment).
     *
     * @param array $o Override cell data.
     * @return string
     */
    public static function text(array $o): string {
        $parts = [];
        if (!empty($o['accepted'])) {
            $parts[] = get_string('acceptedmanually', 'local_privacyscanner');
        }
        if (($o['comment'] ?? '') !== '') {
            $parts[] = get_string('comment', 'local_privacyscanner') . ': ' . $o['comment'];
        }
        return implode("\n", $parts);
    }
}
