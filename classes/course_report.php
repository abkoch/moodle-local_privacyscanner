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
 * Report content of a course scan.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_report extends report_base {
    /**
     * Load a course report.
     *
     * @param int $scanid
     * @param string $type
     * @param array $opts visibleonly, resultid
     * @return course_report
     */
    public static function load(int $scanid, string $type = 'compact', array $opts = []): course_report {
        global $DB;
        $r = new self();
        $r->scan = $DB->get_record('local_privacyscanner_cscan', ['id' => $scanid], '*', MUST_EXIST);
        $r->type = in_array($type, self::TYPES, true) ? $type : 'compact';
        $r->summary = course_summary::live($r->scan);
        $conditions = ['scanid' => $scanid];
        if (!empty($opts['resultid'])) {
            $conditions['id'] = (int)$opts['resultid'];
            $r->single = true;
        }
        $rs = $DB->get_recordset('local_privacyscanner_cresult', $conditions);
        foreach ($rs as $rec) {
            if (!empty($opts['visibleonly']) && (int)$rec->visible === 0) {
                continue;
            }
            $rec->d = json_decode((string)$rec->details, true) ?: [];
            unset($rec->details);
            $rec->fullname = $rec->coursename;
            overrides::apply('course', $rec);
            if ($r->type === 'findings' && !$r->single && self::overall($rec) === 0) {
                continue;
            }
            $r->results[] = $rec;
        }
        $rs->close();
        usort($r->results, function ($a, $b) {
            return [self::overall($b), (int)$b->persons, $a->fullname] <=> [self::overall($a), (int)$a->persons, $b->fullname];
        });
        return $r;
    }

    /**
     * Overall rating of a course: the worse of data flows and access.
     *
     * @param \stdClass $rec
     * @return int
     */
    public static function overall(\stdClass $rec): int {
        return max((int)$rec->flowstatus, (int)($rec->privacystatus ?? 0));
    }

    /**
     * Title.
     *
     * @return string
     */
    public function title(): string {
        return get_string('creport_title_' . $this->type, 'local_privacyscanner');
    }

    /**
     * Name of the main worksheet.
     *
     * @return string
     */
    public function sheetname(): string {
        return get_string('courses', 'local_privacyscanner');
    }

    /**
     * File name without extension.
     *
     * @return string
     */
    public function filename_stub(): string {
        global $SITE;
        if ($this->single && $this->results) {
            return 'privacyscanner_course_' . $this->results[0]->shortname . '_' . date('Y-m-d_Hi', $this->scan->timestarted);
        }
        return 'privacyscanner_courses_' . $SITE->shortname . '_' . date('Y-m-d_Hi', $this->scan->timestarted) . '_' . $this->type;
    }

    /**
     * Visible state as text.
     *
     * @param mixed $visible
     * @return string
     */
    public static function visible_name($visible): string {
        return (int)$visible ? get_string('yes') : get_string('no');
    }

    /**
     * Text of a course finding.
     *
     * @param array $f
     * @return string
     */
    public static function finding_text(array $f): string {
        $p = $f['p'] ?? null;
        $sm = get_string_manager();
        if (is_array($p)) {
            if (isset($p['cat'])) {
                $p['catname'] = $sm->string_exists('cat_' . $p['cat'], 'local_privacyscanner') ?
                    get_string('cat_' . $p['cat'], 'local_privacyscanner') : $p['cat'];
            }
            $p = (object)$p;
        }
        $text = $sm->string_exists('cf_' . $f['c'], 'local_privacyscanner') ?
            get_string('cf_' . $f['c'], 'local_privacyscanner', $p) : report::finding_text($f);
        if (is_object($p) && ($p->mode ?? '') === 'privacy') {
            $text .= ' ' . get_string('cf_privacymode', 'local_privacyscanner');
        }
        if (!empty($f['xr'])) {
            $text .= ' ' . get_string('potential_' . $f['xr'], 'local_privacyscanner');
        }
        return $text;
    }

    /**
     * Recommendation for a course finding.
     *
     * @param array $f
     * @return string
     */
    public static function recommendation(array $f): string {
        if (($f['s'] ?? 0) < 1 || !empty($f['x'])) {
            return '';
        }
        $code = $f['c'];
        if ($code === 'ref_resource' || $code === 'ref_embed' || $code === 'ref_autoembed' || $code === 'ref_form') {
            $code = ($f['s'] >= status::CRIT) ? 'ref_critical' : 'ref_embed';
        }
        $sm = get_string_manager();
        return $sm->string_exists('crec_' . $code, 'local_privacyscanner') ? get_string('crec_' . $code, 'local_privacyscanner')
            : '';
    }

    /**
     * Location cell (list of [label, url]).
     *
     * @param array $f
     * @return array
     */
    public static function locations_cell(array $f): array {
        return ['links' => array_slice($f['l'] ?? [], 0, 10)];
    }

    /**
     * Course URL.
     *
     * @param \stdClass $rec
     * @return string
     */
    public static function course_url(\stdClass $rec): string {
        return (new \moodle_url('/course/view.php', ['id' => $rec->courseid]))->out(false);
    }

    /**
     * Document blocks.
     *
     * @return array
     */
    public function blocks(): array {
        global $SITE, $CFG;
        $b = [];
        $sum = $this->summary;
        if ($this->single && $this->results) {
            $rec = $this->results[0];
            $b[] = ['type' => 'h1', 'text' => get_string('coursereport', 'local_privacyscanner', $rec->fullname)];
            $b[] = ['type' => 'kv', 'rows' => [
                [report::str('site'), format_string($SITE->fullname) . ' (' . $CFG->wwwroot . ')'],
                [report::str('scandate'), userdate($this->scan->timestarted)],
            ]];
            $b = array_merge($b, $this->course_blocks($rec, true));
            $b[] = ['type' => 'note', 'text' => report::str('disclaimer_overview')];
            return $b;
        }

        $b[] = ['type' => 'h1', 'text' => $this->title()];
        $b[] = ['type' => 'kv', 'rows' => [
            [report::str('site'), format_string($SITE->fullname) . ' (' . $CFG->wwwroot . ')'],
            [report::str('scandate'), userdate($this->scan->timestarted)],
            [report::str('generated'), userdate(time())],
            [report::str('coursestatus'), report::cell('flow', (int)$sum['flow'])],
            [report::str('score'), ['t' => $sum['score'] . ' %', 's' => (int)$sum['flow']]],
            [report::str('scorecalc'), score::area_formula($sum, 'course')],
            [report::str('people_total'), (string)$sum['people']['total']],
            [report::str('people_2'), (string)$sum['people']['exposed'][2]],
            [report::str('people_1'), (string)$sum['people']['exposed'][1]],
            [report::str('kf_findings'), (string)$sum['used']['findings']],
            [report::str('kf_criticalcourses'), (string)count($sum['critical'])],
            [report::str('courses'), (string)$this->scan->coursecount],
            [report::str('usedcourses'), (string)$sum['used']['count']],
        ]];
        $b[] = ['type' => 'note', 'text' => report::str('disclaimer_overview')];

        $b[] = ['type' => 'h2', 'text' => report::str('summary')];
        $rows = [];
        foreach (['all', 'visible', 'used'] as $bucket) {
            $x = $sum[$bucket];
            $rows[] = [report::str('cbucket_' . $bucket), (string)$x['count'],
                ['t' => (string)$x['overall'][0], 's' => 0], ['t' => (string)$x['overall'][1], 's' => 1],
                ['t' => (string)$x['overall'][2], 's' => 2],
                (string)($x['persons'][1] + $x['persons'][2])];
        }
        $b[] = ['type' => 'table', 'head' => ['', report::str('count'),
            report::str('col_rating') . ': ' . status::flow_label(0), status::flow_label(1), status::flow_label(2),
            report::str('affectedpersons')], 'rows' => $rows];
        $b[] = ['type' => 'note', 'text' => report::str('course_explanation')];

        if ($this->type === 'summary') {
            return array_merge($b, $this->summary_blocks());
        }

        $b[] = ['type' => 'h2', 'text' => report::str('courses') . ' (' . count($this->results) . ')'];
        $rows = [];
        foreach ($this->results as $rec) {
            $rows[] = [$rec->fullname, $rec->shortname, (string)$rec->categoryname, self::visible_name($rec->visible),
                (string)(int)$rec->persons, report::score_cell((int)$rec->score), report::cell('flow', (int)$rec->flowstatus),
                report::cell('privacy', (int)$rec->privacystatus), (string)$rec->findingscount,
                report::manual_note('course', $rec)];
        }
        $b[] = ['type' => 'table', 'head' => [report::str('col_coursename'), report::str('col_shortname'),
            report::str('col_category'), report::str('col_visible'), report::str('col_persons'),
            report::str('col_score'), report::str('col_flow'), report::str('col_access'), report::str('col_findings'),
            report::str('col_note')], 'rows' => $rows, 'small' => true];

        if ($this->type === 'detailed' || $this->type === 'findings') {
            $b[] = ['type' => 'pagebreak'];
            $b[] = ['type' => 'h2', 'text' => report::str('coursedetails')];
            foreach ($this->results as $rec) {
                $b = array_merge($b, $this->course_blocks($rec, $this->type === 'detailed'));
            }
        }
        return $b;
    }

    /**
     * Management summary blocks.
     *
     * @return array
     */
    protected function summary_blocks(): array {
        $b = [];
        $visible = array_filter($this->results, function ($r) {
            return (int)$r->visible === 1 || (int)$r->persons > 0;
        });
        foreach ([status::CRIT => 'criticalcourses', status::WARN => 'warncourses'] as $level => $title) {
            $list = array_filter($visible, function ($r) use ($level) {
                return self::overall($r) === $level;
            });
            $b[] = ['type' => 'h2', 'text' => report::str($title) . ' (' . count($list) . ')'];
            if (!$list) {
                $b[] = ['type' => 'p', 'text' => '-'];
                continue;
            }
            $rows = [];
            foreach ($list as $rec) {
                $top = [];
                foreach ($rec->d['findings'] ?? [] as $f) {
                    if ((int)$f['s'] === $level) {
                        $top[] = self::finding_text($f);
                    }
                }
                $rows[] = [$rec->fullname . "\n" . $rec->shortname, (string)(int)$rec->persons,
                    implode("\n", array_slice(array_unique($top), 0, 4))];
            }
            $b[] = ['type' => 'table', 'head' => [report::str('col_coursename'), report::str('col_persons'),
                report::str('mainfindings')], 'rows' => $rows, 'small' => true];
        }
        $recs = [];
        foreach ($visible as $rec) {
            foreach ($rec->d['findings'] ?? [] as $f) {
                $text = self::recommendation($f);
                if ($text !== '') {
                    $recs[$text] = ($recs[$text] ?? 0) + 1;
                }
            }
        }
        arsort($recs);
        $b[] = ['type' => 'h2', 'text' => report::str('recommendations')];
        $items = [];
        foreach ($recs as $text => $n) {
            $items[] = $text . ' (' . report::str('affects', $n) . ')';
        }
        $b[] = $items ? ['type' => 'list', 'items' => $items] : ['type' => 'p', 'text' => '-'];
        $b[] = ['type' => 'h2', 'text' => report::str('methodology')];
        $b[] = ['type' => 'p', 'text' => report::str('cmethodology_text')];
        return $b;
    }

    /**
     * Blocks of one course.
     *
     * @param \stdClass $rec
     * @param bool $full Include information findings and technical details.
     * @return array
     */
    public function course_blocks(\stdClass $rec, bool $full): array {
        $d = $rec->d;
        $b = [];
        $b[] = ['type' => 'h3', 'text' => $rec->fullname . ' (' . $rec->shortname . ')'];
        $b[] = ['type' => 'kv', 'rows' => array_merge([
            [report::str('col_score'), report::score_cell((int)$rec->score)]], report::score_rows($rec), [
            [report::str('col_flow'), report::cell('flow', (int)$rec->flowstatus)],
            [report::str('col_access'), report::cell('privacy', (int)($rec->privacystatus ?? 0))],
            [report::str('col_category'), (string)$rec->categoryname],
            [report::str('col_visible'), self::visible_name($rec->visible)],
            [report::str('col_participants'), (string)$rec->participants],
            [report::str('col_persons'), (string)($rec->persons ?? 0)],
            [report::str('col_activities'), (string)$rec->activities],
            [report::str('col_url'), self::course_url($rec)],
            [report::str('manualrating'), overrides::cell('course', (string)$rec->courseid)],
            ])];
        $rows = [];
        foreach ($d['findings'] ?? [] as $f) {
            if (!$full && $f['s'] < 1) {
                continue;
            }
            $sev = $f['a'] === 'info' ? ['t' => report::str('sev_info'), 's' => -1] :
                report::cell($f['a'] === 'flow' ? 'flow' : 'privacy', (int)$f['s']);
            if (!empty($f['x'])) {
                $sev = ['t' => status::label($f['a'] === 'flow' ? 'flow' : 'privacy', (int)$f['s']) . "\n" .
                    report::str('inactive_short'), 's' => -1];
            }
            $manual = $f['a'] === 'info' ? '' : overrides::cell('course', (string)$rec->courseid, overrides::finding_key($f));
            $risk = report::risk_cell($f, overrides::finding_accepted('course', (string)$rec->courseid, $f));
            $rows[] = [$sev, $risk, self::finding_text($f), self::locations_cell($f), $manual];
        }
        $b[] = ['type' => 'h3', 'text' => report::str('findings'), 'level' => 4];
        $b[] = $rows ? ['type' => 'table', 'head' => [report::str('col_severity'), report::str('col_riskweight'),
            report::str('col_finding'), report::str('col_locations'), report::str('col_manual')], 'rows' => $rows,
            'small' => true] :
            ['type' => 'p', 'text' => report::str('nofindings')];

        $recs = [];
        foreach ($d['findings'] ?? [] as $f) {
            $t = self::recommendation($f);
            if ($t !== '') {
                $recs[$t] = true;
            }
        }
        if ($recs) {
            $b[] = ['type' => 'h3', 'text' => report::str('recommendations'), 'level' => 4];
            $b[] = ['type' => 'list', 'items' => array_keys($recs)];
        }
        if ($full) {
            if (!empty($d['domains'])) {
                $b[] = ['type' => 'h3', 'text' => report::str('cdomains'), 'level' => 4];
                $rows = [];
                foreach ($d['domains'] as $domain => $info) {
                    $cat = get_string_manager()->string_exists('cat_' . $info['cat'], 'local_privacyscanner') ?
                        report::str('cat_' . $info['cat']) : $info['cat'];
                    $kinds = array_map(function ($k) {
                        return report::str('kind_' . $k);
                    }, $info['kinds']);
                    $rows[] = [$domain, $cat, implode(', ', $kinds), (string)$info['count']];
                }
                $b[] = ['type' => 'table', 'head' => [report::str('col_domain'), report::str('col_domaincategory'),
                    report::str('col_kind'), report::str('count')], 'rows' => $rows, 'small' => true];
            }
            if (!empty($d['modules'])) {
                $mods = [];
                foreach ($d['modules'] as $modname => $count) {
                    $sm = get_string_manager();
                    $name = $sm->string_exists('modulename', 'mod_' . $modname) ? get_string('modulename', 'mod_' . $modname) :
                        $modname;
                    $mods[] = $name . ': ' . $count;
                }
                $b[] = ['type' => 'note', 'text' => report::str('col_activities') . ': ' . implode(', ', $mods)];
            }
            $b[] = ['type' => 'note', 'text' => report::str('cscanstats', (object)[
                'texts' => $d['stats']['texts'] ?? 0,
                'usercontent' => !empty($d['stats']['usercontent']) ? get_string('yes') : get_string('no'),
            ])];
        }
        return $b;
    }

    /**
     * Rows for tabular formats.
     *
     * @return array
     */
    public function rows(): array {
        $detailed = $this->type !== 'compact';
        $head = [report::str('col_coursename'), report::str('col_shortname'), report::str('col_courseid'),
            report::str('col_category'), report::str('col_visible'), report::str('col_participants'), report::str('col_persons'),
            report::str('col_activities'), report::str('col_embeds'), report::str('col_domains'), report::str('col_lti'),
            report::str('col_score'), report::str('col_flow'), report::str('col_access'), report::str('col_findings'),
            report::str('col_url'),
            report::str('col_manual'),
            report::str('col_comment')];
        if ($detailed) {
            $head[] = report::str('col_flowfindings');
            $head[] = report::str('col_domainlist');
            $head[] = report::str('recommendations');
        }
        $rows = [];
        foreach ($this->results as $rec) {
            if ($this->type === 'summary' && self::overall($rec) === 0) {
                continue;
            }
            $row = [$rec->fullname, $rec->shortname, (string)$rec->courseid, (string)$rec->categoryname,
                self::visible_name($rec->visible), (string)$rec->participants, (string)(int)$rec->persons,
                (string)$rec->activities, (string)$rec->embeds, (string)$rec->domaincount, (string)$rec->lticount,
                report::score_cell((int)$rec->score), report::cell('flow', (int)$rec->flowstatus),
                report::cell('privacy', (int)$rec->privacystatus), (string)$rec->findingscount,
                self::course_url($rec),
                report::manual_text($rec), implode("\n", overrides::comments('course', (string)$rec->courseid))];
            if ($detailed) {
                $ff = [];
                $recs = [];
                foreach ($rec->d['findings'] ?? [] as $f) {
                    if ($f['s'] < 1) {
                        continue;
                    }
                    $line = '[' . status::label($f['a'] === 'flow' ? 'flow' : 'privacy', (int)$f['s']) . '] ' .
                        self::finding_text($f);
                    if (overrides::finding_accepted('course', (string)$rec->courseid, $f)) {
                        $line .= ' [' . report::str('acceptedmanually') . ']';
                    }
                    $ff[] = $line;
                    $t = self::recommendation($f);
                    if ($t !== '') {
                        $recs[$t] = true;
                    }
                }
                $row[] = implode("\n", $ff);
                $row[] = implode(', ', array_keys($rec->d['domains'] ?? []));
                $row[] = implode("\n", array_keys($recs));
            }
            $rows[] = $row;
        }
        return ['head' => $head, 'rows' => $rows];
    }

    /**
     * Structured data for JSON.
     *
     * @return array
     */
    public function data(): array {
        global $CFG;
        $out = self::meta('course') + [
            'coursescan' => [
                'id' => (int)$this->scan->id,
                'timestarted' => date('c', $this->scan->timestarted),
                'timefinished' => $this->scan->timefinished ? date('c', $this->scan->timefinished) : null,
                'flowstatus' => (int)$this->summary['flow'],
                'score' => (int)$this->summary['score'],
                'scoreraw' => (float)$this->summary['area']['raw'],
                'people' => $this->summary['people'],
                'risk' => (float)$this->summary['used']['risk'],
                'findings' => (int)$this->summary['used']['findings'],
                'criticalcourses' => count($this->summary['critical']),
                'summary' => $this->summary,
            ],
            'reporttype' => $this->type,
            'courses' => [],
        ];
        foreach ($this->results as $rec) {
            $item = [
                'courseid' => (int)$rec->courseid, 'fullname' => $rec->fullname, 'shortname' => $rec->shortname,
                'category' => $rec->categoryname, 'visible' => (bool)$rec->visible,
                'participants' => (int)$rec->participants, 'persons' => (int)$rec->persons,
                'activities' => (int)$rec->activities,
                'flowstatus' => (int)$rec->flowstatus, 'flowlabel' => status::flow_label((int)$rec->flowstatus),
                'accessstatus' => (int)$rec->privacystatus,
                'url' => self::course_url($rec), 'score' => (int)$rec->score, 'risk' => (float)$rec->risk,
                'rawflowstatus' => (int)$rec->rawflowstatus,
                'acceptedmanually' => (bool)$rec->accepted,
                'comments' => overrides::comments('course', (string)$rec->courseid), 'findings' => [],
            ];
            foreach ($rec->d['findings'] ?? [] as $f) {
                if ($this->type === 'compact' && $f['s'] < 1) {
                    continue;
                }
                $ov = overrides::get('course', (string)$rec->courseid, overrides::finding_key($f));
                $item['findings'][] = ['code' => $f['c'], 'severity' => $f['s'], 'risk' => risk::weight($f),
                    'text' => self::finding_text($f),
                    'locations' => $f['l'] ?? [], 'acceptedmanually' => $ov ? (bool)$ov->accepted : false,
                    'comment' => $ov ? (string)$ov->comment : ''];
            }
            if ($this->type === 'detailed') {
                $item['domains'] = $rec->d['domains'] ?? [];
                $item['modules'] = $rec->d['modules'] ?? [];
            }
            $out['courses'][] = $item;
        }
        return $out;
    }
}
