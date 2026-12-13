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

namespace local_privacyscanner\output;

use html_writer;
use moodle_url;
use local_privacyscanner\status;
use local_privacyscanner\report;
use local_privacyscanner\course_report;
use local_privacyscanner\summary;
use local_privacyscanner\course_summary;
use local_privacyscanner\exporter;
use local_privacyscanner\license;
use local_privacyscanner\overrides;
use local_privacyscanner\export_job;
use local_privacyscanner\reach;
use local_privacyscanner\score;
use local_privacyscanner\deep_report;
use local_privacyscanner\deepscan;
use local_privacyscanner\risk;
use local_privacyscanner\feedback;

/**
 * Renderer for local_privacyscanner.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renderer extends \plugin_renderer_base {
    /** @var array Component table columns: key => [default visible, sort type, optional]. */
    public const COLUMNS = [
        'name' => [true, 'text', false],
        'score' => [true, 'num', false],
        'privacy' => [true, 'num', false],
        'flow' => [true, 'num', false],
        'overall' => [false, 'num', true],
        'component' => [false, 'text', true],
        'type' => [true, 'text', true],
        'source' => [true, 'text', true],
        'enabled' => [true, 'text', true],
        'api' => [false, 'text', true],
        'version' => [false, 'text', true],
        'release' => [false, 'text', true],
        'personaltables' => [false, 'num', true],
        'domains' => [false, 'num', true],
        'findings' => [true, 'num', true],
        'reach' => [true, 'num', true],
        'risk' => [false, 'num', true],
        'manual' => [true, 'num', true],
        'path' => [false, 'text', true],
    ];

    /** @var array Course table columns: key => [default visible, sort type, optional]. */
    public const CCOLUMNS = [
        'coursename' => [true, 'text', false],
        'score' => [true, 'num', false],
        'flow' => [true, 'num', false],
        'access' => [true, 'num', true],
        'persons' => [true, 'num', true],
        'shortname' => [false, 'text', true],
        'courseid' => [false, 'num', true],
        'category' => [true, 'text', true],
        'visible' => [true, 'text', true],
        'participants' => [false, 'num', true],
        'activities' => [false, 'num', true],
        'embeds' => [false, 'num', true],
        'domains' => [true, 'num', true],
        'lti' => [false, 'num', true],
        'findings' => [true, 'num', true],
        'risk' => [false, 'num', true],
        'manual' => [true, 'num', true],
        'startdate' => [false, 'num', true],
    ];

    /**
     * Shortcut for plugin strings.
     *
     * @param string $id
     * @param mixed $a
     * @return string
     */
    protected function str(string $id, $a = null): string {
        return get_string($id, 'local_privacyscanner', $a);
    }

    /**
     * Feedback tab: tester mode, context, overall verdicts, preview and download of the feedback file.
     *
     * @param \stdClass|null $scan Latest system scan.
     * @param \stdClass|null $cscan Latest course scan.
     * @return string
     */
    public function feedback_page(?\stdClass $scan, ?\stdClass $cscan): string {
        $out = html_writer::tag('h3', $this->str('fb_title'));
        $out .= html_writer::div($this->str('fb_intro'), 'mb-3');
        $notification = new \core\output\notification($this->str('fb_privacy'), \core\output\notification::NOTIFY_INFO);
        $notification->set_show_closebutton(false);
        $out .= $this->output->render($notification);

        // Settings and verdicts.
        $url = new moodle_url('/local/privacyscanner/index.php', ['tab' => 'feedback']);
        $form = html_writer::input_hidden_params($url) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'fbsave']);
        $check = ['type' => 'checkbox', 'name' => 'feedbackmode', 'value' => 1, 'id' => 'fb-mode',
            'class' => 'form-check-input'];
        if (feedback::enabled()) {
            $check['checked'] = 'checked';
        }
        $form .= html_writer::div(html_writer::empty_tag('input', $check) .
            html_writer::label($this->str('fb_mode'), 'fb-mode', false, ['class' => 'form-check-label']) .
            html_writer::div($this->str('fb_mode_help'), 'form-text text-muted'), 'form-check mb-3');

        $context = feedback::context();
        $countries = ['' => $this->str('fb_choose')] + get_string_manager()->get_list_of_countries();
        $orgtypes = ['' => $this->str('fb_choose')];
        foreach (feedback::ORGTYPES as $t) {
            $orgtypes[$t] = $this->str('fb_orgtype_' . $t);
        }
        $hostings = ['' => $this->str('fb_choose')];
        foreach (feedback::HOSTINGS as $h) {
            $hostings[$h] = $this->str('fb_hosting_' . $h);
        }
        $row = function (string $label, string $field) {
            return html_writer::div(
                html_writer::div($label, 'col-md-3 col-form-label') . html_writer::div($field, 'col-md-9'),
                'row mb-2'
            );
        };
        $form .= html_writer::tag('h4', $this->str('fb_context'), ['class' => 'h5 mt-3']);
        $form .= $row($this->str('fb_country'), html_writer::select(
            $countries,
            'country',
            $context['country'],
            false,
            ['class' => 'form-select custom-select']
        ));
        $form .= $row($this->str('fb_orgtype'), html_writer::select(
            $orgtypes,
            'orgtype',
            $context['orgtype'],
            false,
            ['class' => 'form-select custom-select']
        ));
        $form .= $row($this->str('fb_hosting'), html_writer::select(
            $hostings,
            'hosting',
            $context['hosting'],
            false,
            ['class' => 'form-select custom-select']
        ));

        $areas = ['system' => $scan ? summary::live($scan)['score'] : null,
            'course' => $cscan ? course_summary::live($cscan)['score'] : null];
        foreach ($areas as $area => $score) {
            if ($score === null) {
                continue;
            }
            $r = feedback::get('overall', $area, '');
            $form .= html_writer::tag('h4', $this->str('fb_overall_' . $area, (int)$score), ['class' => 'h5 mt-3']);
            $radios = '';
            foreach (feedback::VERDICTS as $verdict) {
                $id = 'fb-' . $area . '-' . $verdict;
                $attrs = ['type' => 'radio', 'name' => $area . 'verdict', 'value' => $verdict, 'id' => $id,
                    'class' => 'form-check-input'];
                if (($r->verdict ?? '') === $verdict) {
                    $attrs['checked'] = 'checked';
                }
                $radios .= html_writer::div(
                    html_writer::empty_tag('input', $attrs) .
                    html_writer::label($this->str('fb_score_' . $verdict), $id, false, ['class' => 'form-check-label']),
                    'form-check form-check-inline'
                );
            }
            $form .= $row($this->str('fb_verdict'), $radios);
            $form .= $row($this->str('fb_expected'), html_writer::empty_tag('input', ['type' => 'number', 'min' => 0,
                'max' => 100, 'name' => $area . 'expected', 'value' => $r->expected ?? '', 'class' => 'form-control',
                'style' => 'max-width: 8em']) . html_writer::div($this->str('fb_expected_help'), 'form-text text-muted'));
            $form .= $row($this->str('fb_reason'), html_writer::tag(
                'textarea',
                s((string)($r->comment ?? '')),
                ['name' => $area . 'comment', 'rows' => 3, 'maxlength' => 2000, 'class' => 'form-control',
                'placeholder' => $this->str('fb_overall_placeholder')]
            ));
        }
        $form .= html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'class' => 'btn btn-primary mt-2']);
        $out .= html_writer::tag('form', $form, ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-4']);

        // Progress.
        $counts = feedback::counts();
        $out .= html_writer::tag('h4', $this->str('fb_progress'), ['class' => 'h5']);
        $out .= html_writer::div($this->str('fb_count', (object)['count' => $counts['total'], 'ok' => $counts['ok'],
            'strict' => $counts['strict'], 'mild' => $counts['mild']]), 'mb-3');

        // Preview and download.
        $json = feedback::json();
        $preview = strlen($json) > 300000 ? substr($json, 0, 300000) . "\n…\n" . $this->str('fb_preview_cut') : $json;
        $out .= html_writer::tag('h4', $this->str('fb_preview'), ['class' => 'h5 mt-3']);
        $out .= html_writer::div($this->str('fb_preview_help', display_size(strlen(gzencode($json, 6)))), 'mb-2');
        $out .= html_writer::tag('details', html_writer::tag('summary', $this->str('fb_preview_show')) .
            html_writer::tag('pre', s($preview), ['class' => 'local-privacyscanner-fbpreview border p-2 small']));
        $download = new moodle_url('/local/privacyscanner/index.php', ['tab' => 'feedback', 'action' => 'fbdownload',
            'sesskey' => sesskey()]);
        $out .= html_writer::div(
            html_writer::link($download, $this->str('fb_download'), ['class' => 'btn btn-primary me-2 mr-2']) .
            html_writer::link(feedback::upload_url(), $this->str('fb_upload'), ['class' => 'btn btn-secondary',
                'target' => '_blank', 'rel' => 'noopener noreferrer']),
            'mt-3'
        );
        $out .= html_writer::div($this->str('fb_upload_help'), 'form-text text-muted mt-2');
        $out .= html_writer::div($this->str('fb_signature', feedback::signing_fingerprint()), 'form-text text-muted mt-1');
        return $out;
    }

    /**
     * Tab bar.
     *
     * @param string $current system|course|history|faq|settings
     * @return string
     */
    public function tabs(string $current): string {
        $tabs = [];
        $all = ['system', 'course', 'history', 'faq', 'feedback'];
        if (has_capability('moodle/site:config', \context_system::instance())) {
            $all[] = 'settings';
        }
        foreach ($all as $tab) {
            $text = $this->str('tab_' . $tab);
            if ($tab === 'course' && !license::has_pro()) {
                $text .= ' · ' . $this->str('pro');
            }
            $tabs[] = new \tabobject($tab, new moodle_url('/local/privacyscanner/index.php', ['tab' => $tab]), $text);
        }
        return $this->output->tabtree($tabs, $current);
    }

    /**
     * Permanent disclaimer shown on the scan pages.
     *
     * @return string
     */
    public function disclaimer(): string {
        $notification = new \core\output\notification(
            html_writer::tag('strong', $this->str('disclaimer_title')) . ' ' . $this->str('disclaimer_overview'),
            \core\output\notification::NOTIFY_WARNING
        );
        $notification->set_show_closebutton(false);
        return html_writer::div($this->output->render($notification), 'local-privacyscanner-disclaimer');
    }

    /**
     * Load the JavaScript for manual ratings and comments.
     */
    protected function overrides_js(): void {
        $this->page->requires->js_call_amd('local_privacyscanner/overrides', 'init', [[
            'saved' => $this->str('overridesaved'),
        ]]);
        if (\local_privacyscanner\feedback::enabled()) {
            $this->page->requires->js_call_amd('local_privacyscanner/feedback', 'init', [[
                'saved' => $this->str('fb_saved'),
            ]]);
        }
    }

    /**
     * Discreet comment symbol (only shown if the entry or one of its findings has a comment).
     *
     * @param string $kind
     * @param string $item
     * @return string
     */
    protected function comment_icon(string $kind, string $item): string {
        $comments = overrides::comments($kind, $item);
        $attrs = ['class' => 'local-privacyscanner-commenticon ms-1 ml-1 text-muted', 'title' => implode("\n", $comments)];
        if (!$comments) {
            $attrs['hidden'] = 'hidden';
        }
        return html_writer::span($this->output->pix_icon('t/message', $this->str('hascomment')), '', $attrs);
    }

    /**
     * Compact switch "unproblematic" for an overview row.
     *
     * @param string $kind
     * @param string $item
     * @param \stdClass $rec Record after overrides::apply().
     * @return string
     */
    protected function manual_cell(string $kind, string $item, \stdClass $rec): string {
        $out = exporter::override_html(overrides::cell($kind, $item)['override'], true);
        if (!$rec->accepted && $rec->overridden) {
            $out .= html_writer::span($this->str('acceptedpartially_short'), 'small text-muted d-block');
        }
        return $out;
    }

    /**
     * Notice on the nature of the results, to be acknowledged before the first use.
     *
     * @param moodle_url $url Form target.
     * @param int $acknowledged Time of the acknowledgement by the current user, 0 if not yet acknowledged.
     * @return string
     */
    public function acknowledgement_page(moodle_url $url, int $acknowledged): string {
        $out = $this->output->heading($this->str('ack_title'), 3);
        $out .= html_writer::div($this->str('ack_text'), 'local-privacyscanner-acktext border rounded p-3 mb-3');
        if ($acknowledged) {
            $out .= $this->output->notification(
                $this->str('ack_done', userdate($acknowledged)),
                \core\output\notification::NOTIFY_INFO,
                false
            );
            $out .= html_writer::link(
                new moodle_url('/local/privacyscanner/index.php'),
                $this->str('ack_back'),
                ['class' => 'btn btn-secondary']
            );
            return $out;
        }
        $form = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'acknowledge', 'value' => 1]);
        $check = html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'confirm', 'value' => 1,
            'id' => 'local-privacyscanner-ackconfirm', 'class' => 'form-check-input', 'required' => 'required']);
        $check .= html_writer::label(
            $this->str('ack_checkbox'),
            'local-privacyscanner-ackconfirm',
            false,
            ['class' => 'form-check-label']
        );
        $form .= html_writer::div($check, 'form-check mb-3');
        $form .= html_writer::tag('button', $this->str('ack_submit'), ['type' => 'submit', 'class' => 'btn btn-primary']);
        $out .= html_writer::tag('form', $form, ['method' => 'post', 'action' => $url->out(false),
            'id' => 'local-privacyscanner-ackform']);
        return $out;
    }

    /** @var array FAQ: section => question ids (strings faq_<id>_q and faq_<id>_a). */
    public const FAQ = [
        'basics' => ['what', 'legal', 'privacy', 'quality'],
        'findings' => ['finding', 'location', 'detect', 'usage', 'images', 'siteconfig', 'access', 'inactive', 'standard'],
        'score' => ['overall', 'riskweight', 'recipients', 'fixed', 'componentscore', 'platformscore', 'reach', 'coursescore',
            'keyfigures', 'noweights', 'accuracy'],
        'handling' => ['manual', 'domains', 'rescan', 'deepscan', 'exports', 'api', 'pro', 'feedback', 'notice', 'law'],
    ];

    /** @var array FAQ examples of address risks: [category, usage, example string]. */
    public const FAQEXAMPLES = [
        ['ai', 'personal', 'faq_ex_ai'],
        ['tracking', 'script', 'faq_ex_tracking'],
        ['unknown', 'server', 'faq_ex_unknown'],
        ['fonts', 'embed', 'faq_ex_fonts'],
        ['cdn', 'script', 'faq_ex_cdn'],
        ['video', 'link', 'faq_ex_link'],
    ];

    /**
     * FAQ page: how the plugin works, with examples. Tables and examples are generated from the rating rules,
     * so they always match the calculation.
     *
     * @return string
     */
    public function faq_page(): string {
        $out = html_writer::tag('p', $this->str('faq_intro'), ['class' => 'lead']);
        $toc = '';
        $body = '';
        foreach (self::FAQ as $section => $ids) {
            $toc .= html_writer::tag('li', html_writer::link('#local-privacyscanner-faq-' . $section, $this->str('faq_sec_'
                . $section)));
            $items = '';
            foreach ($ids as $id) {
                $answer = $this->str('faq_' . $id . '_a') . $this->faq_extra($id);
                $items .= html_writer::tag(
                    'details',
                    html_writer::tag('summary', s($this->str('faq_' . $id . '_q')), ['class' => 'font-weight-bold fw-bold']) .
                    html_writer::div($answer, 'mt-2'),
                    ['class' => 'local-privacyscanner-faqitem border rounded p-2 mb-2', 'id' => 'local-privacyscanner-faq-' . $id]
                );
            }
            $body .= $this->output->heading($this->str('faq_sec_' . $section), 3, 'mt-4', 'local-privacyscanner-faq-' . $section);
            $body .= $items;
        }
        $out .= html_writer::tag('ul', $toc, ['class' => 'local-privacyscanner-faqtoc']);
        $out .= $body;
        $info = \core_plugin_manager::instance()->get_plugin_info('local_privacyscanner');
        $out .= html_writer::tag('p', $this->str('faq_version', (object)[
            'release' => $info ? $info->release : '', 'version' => $info ? $info->versiondisk : '',
        ]), ['class' => 'text-muted small mt-4']);
        return html_writer::div($out, 'local-privacyscanner-faq');
    }

    /**
     * Generated part of an FAQ answer (tables and calculated examples).
     *
     * @param string $id
     * @return string
     */
    protected function faq_extra(string $id): string {
        $table = function (array $head, array $rows): string {
            $t = new \html_table();
            $t->head = $head;
            $t->data = $rows;
            $t->attributes['class'] = 'generaltable table-sm w-auto small';
            return html_writer::table($t);
        };
        $light = function (float $risk): string {
            $st = risk::status($risk);
            return html_writer::span(s(status::overall_label($st)), 'local-privacyscanner-badge local-privacyscanner-status-'
                . $st);
        };
        switch ($id) {
            case 'usage':
                $rows = [];
                foreach (risk::USAGE as $use => $factor) {
                    $rows[] = [s($this->str('use_' . $use)), risk::format($factor), s($this->str('use_' . $use . '_desc'))];
                }
                return $table([$this->str('col_usage'), $this->str('faq_factor'), $this->str('faq_detection')], $rows);
            case 'riskweight':
                $rows = [];
                foreach (self::FAQEXAMPLES as [$cat, $use, $example]) {
                    $raw = round(risk::recipient($cat) * risk::usage($use, $cat), 2);
                    $rows[] = [
                        s($this->str($example)),
                        risk::format(risk::recipient($cat)) . ' × ' . risk::format(risk::usage($use)) . ' = ' .
                            html_writer::tag('strong', risk::format($raw)),
                        $light($raw),
                    ];
                }
                return $table([$this->str('faq_example'), $this->str('faq_calculation'), $this->str('col_rating')], $rows);
            case 'recipients':
                $rows = [];
                foreach (risk::RECIPIENT as $cat => $factor) {
                    $rows[] = [s(risk::category_name($cat)), risk::format($factor)];
                }
                return $table([$this->str('col_domaincategory'), $this->str('faq_factor')], $rows);
            case 'fixed':
                $rows = [];
                $fixed = risk::FIXED;
                arsort($fixed);
                foreach ($fixed as $code => $value) {
                    $rows[] = [s($this->str('rk_' . $code)), risk::format($value)];
                }
                $rows[] = [s($this->str('rk_sdk')), risk::format(0.8) . ' / ' . risk::format(0.3)];
                return $table([$this->str('col_finding'), $this->str('col_riskweight')], $rows);
            case 'overall':
                return html_writer::tag('p', $this->str('overall_explanation')) .
                    html_writer::tag('p', $this->str('course_explanation'));
            case 'notice':
                return html_writer::link(
                    new moodle_url('/local/privacyscanner/acknowledge.php'),
                    $this->str('ack_link'),
                    ['class' => 'btn btn-secondary btn-sm']
                );
            case 'platformscore':
                // Scenarios: [label, list of [source, entry score, reach]].
                $standard = array_fill(0, 30, ['standard', 76, 1.0]);
                $scenarios = [
                    ['faq_platformex_none', $standard],
                    ['faq_platformex_orange', array_merge($standard, [['addon', 76, 1.0]])],
                    ['faq_platformex_redsmall', array_merge($standard, [['addon', 25, 0.05]])],
                    ['faq_platformex_redhalf', array_merge($standard, [['addon', 25, 0.5]])],
                    ['faq_platformex_config', array_merge($standard, [['config', 25, 1.0]])],
                ];
                $rows = [];
                foreach ($scenarios as [$label, $entries]) {
                    $items = [];
                    $worst = status::OK;
                    foreach ($entries as [$source, $entryscore, $r]) {
                        $items[] = score::item($source, $entryscore, $r);
                        $worst = max($worst, score::status($entryscore));
                    }
                    $area = score::area(score::expected_weakest($items), $worst);
                    $rows[] = [s($this->str($label)), format_float($area['raw'], 1) . ' %' .
                        ($area['cap'] ? ' → ' . $area['cap'] : ''), score::badge($area['score'])];
                }
                global $DB;
                $latest = $DB->get_record_sql(
                    'SELECT * FROM {local_privacyscanner_scan} WHERE timefinished > 0 ORDER BY id DESC',
                    [],
                    IGNORE_MULTIPLE
                );
                if ($latest) {
                    $sum = summary::live($latest);
                    $rows[] = [s($this->str('faq_platformex_current')), format_float((float)$sum['area']['raw'], 1) . ' %' .
                        ($sum['area']['cap'] ? ' → ' . $sum['area']['cap'] : ''), score::badge((int)$sum['score'])];
                }
                return $table([$this->str('faq_example'), $this->str('faq_expected'), $this->str('col_score')], $rows);
            case 'coursescore':
                // Scenarios: [label, list of [share of people, score of their weakest course]].
                $scenarios = [
                    ['faq_courseex_clean', [[1.0, 100]]],
                    ['faq_courseex_onecritical', [[0.001, 20], [0.999, 100]]],
                    ['faq_courseex_video', [[0.6, 74], [0.4, 100]]],
                    ['faq_courseex_mixed', [[0.1, 20], [0.6, 74], [0.3, 100]]],
                ];
                $rows = [];
                foreach ($scenarios as [$label, $groups]) {
                    $expected = 0.0;
                    $worst = status::OK;
                    foreach ($groups as [$share, $coursescore]) {
                        $expected += $share * $coursescore / 100;
                        $worst = max($worst, score::status($coursescore));
                    }
                    $area = score::area($expected, $worst);
                    $rows[] = [s($this->str($label)), format_float($area['raw'], 1) . ' %' .
                        ($area['cap'] ? ' → ' . $area['cap'] : ''), score::badge($area['score'])];
                }
                return $table([$this->str('faq_example'), $this->str('faq_expected'), $this->str('col_score')], $rows);
            case 'componentscore':
                $examples = [
                    [status::OK, 0.0],
                    [status::WARN, 0.2],
                    [status::WARN, 1.25],
                    [status::CRIT, 0.9],
                    [status::CRIT, 3.0],
                ];
                $rows = [];
                foreach ($examples as [$st, $load]) {
                    $score = score::compute($st, $load);
                    $rows[] = [
                        html_writer::span(
                            s(status::overall_label($st)),
                            'local-privacyscanner-badge local-privacyscanner-status-' . $st
                        ),
                        risk::format($load),
                        s(score::formula($st, $load, $score)),
                        score::badge($score),
                    ];
                }
                return $table([$this->str('col_overall'), $this->str('col_risk'), $this->str('scorecalc'),
                    $this->str('col_score')], $rows);
        }
        return '';
    }

    /**
     * Mini legend of the score bands.
     *
     * @param string $class Additional CSS classes.
     * @return string
     */
    public function score_minilegend(string $class = 'mb-3'): string {
        $out = '';
        foreach (['90–100', '50–89', '0–49'] as $s => $range) {
            $out .= html_writer::span(html_writer::span('', 'local-privacyscanner-dot local-privacyscanner-status-' . $s) . ' '
                . $range .
                ' ' . s(status::overall_label($s)), 'text-nowrap me-2 mr-2');
        }
        return html_writer::div($out, 'local-privacyscanner-minilegend small text-muted ' . $class);
    }

    /**
     * Legend of the privacy score above a table (short form with expandable explanation).
     *
     * @param string $kind system|course
     * @return string
     */
    public function score_legend(string $kind): string {
        $summary = html_writer::tag('strong', $this->str('col_score') . ':', ['class' => 'small me-2 mr-2']) .
            $this->score_minilegend('');
        $items = '';
        foreach (
            ['scorehelp_calc', 'scorehelp_risk', 'scorehelp_' . $kind, 'scorehelp_config', 'scorehelp_manual',
                'scorehelp_time', 'scorehelp_nature'] as $key
        ) {
            $items .= html_writer::tag('li', $this->str($key));
        }
        $items .= html_writer::tag('li', html_writer::link(
            new moodle_url('/local/privacyscanner/index.php', ['tab' => 'faq']),
            $this->str('scorehelp_faq')
        ));
        $details = html_writer::tag(
            'details',
            html_writer::tag('summary', $this->str('scorehelp_title'), ['class' => 'small']) .
            html_writer::tag('ul', $items, ['class' => 'small mb-0 mt-1'])
        );
        return html_writer::div(html_writer::div(
            $summary,
            'd-flex flex-wrap align-items-baseline local-privacyscanner-legendline'
        ) .
            $details, 'local-privacyscanner-scorelegend border rounded p-2 mb-2');
    }

    /**
     * Teaser for the PRO feature "course-wide scan".
     *
     * @return string
     */
    public function pro_teaser(): string {
        $status = license::check();
        $out = html_writer::start_div('card mb-4 local-privacyscanner-pro');
        $out .= html_writer::start_div('card-body p-4');
        $out .= $this->output->heading(s($this->str('pro_title')) . ' ' .
            html_writer::span($this->str('pro'), 'badge bg-primary badge-primary align-middle'), 3);
        $out .= html_writer::tag('p', $this->str('pro_intro'));
        $items = '';
        foreach (['pro_feature1', 'pro_feature2', 'pro_feature3', 'pro_feature4', 'pro_feature5', 'pro_feature6'] as $f) {
            $items .= html_writer::tag('li', $this->str($f));
        }
        $out .= html_writer::tag('ul', $items);
        $out .= $this->output->notification(
            license::status_text($status),
            $status['code'] === 'missing' ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_WARNING
        );
        $out .= html_writer::link(
            new moodle_url('/local/privacyscanner/index.php', ['tab' => 'settings']),
            $this->str('pro_enterkey'),
            ['class' => 'btn btn-primary me-2 mr-2']
        );
        $out .= html_writer::link(
            $this->str('pro_buyurl'),
            $this->str('pro_buy'),
            ['class' => 'btn btn-outline-primary', 'target' => '_blank', 'rel' => 'noopener']
        );
        $out .= html_writer::end_div() . html_writer::end_div();
        return $out;
    }

    /**
     * Scan button.
     *
     * @param string $kind system|course
     * @return string
     */
    public function scan_button(string $kind = 'system'): string {
        $form = html_writer::start_tag('form', [
            'method' => 'post',
            'action' => (new moodle_url('/local/privacyscanner/scan.php'))->out(false),
            'class' => 'local-privacyscanner-scanform d-inline-block',
        ]);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'kind', 'value' => $kind]);
        $form .= html_writer::tag(
            'button',
            $this->output->pix_icon('i/search', '') . ' ' . $this->str($kind === 'course' ? 'scancourses' : 'scan'),
            ['type' => 'submit', 'class' => 'btn btn-lg btn-primary']
        );
        $form .= html_writer::end_tag('form');
        return $form;
    }

    /**
     * Empty state.
     *
     * @param string $kind
     * @return string
     */
    protected function empty_state(string $kind): string {
        $out = html_writer::start_div('local-privacyscanner-hero card mb-4');
        $out .= html_writer::start_div('card-body text-center p-5');
        $out .= $this->output->heading($this->str('noscanyet'), 3);
        $out .= html_writer::tag(
            'p',
            $this->str($kind === 'course' ? 'nocoursescanyet_desc' : 'noscanyet_desc'),
            ['class' => 'text-muted']
        );
        $out .= $this->scan_button($kind);
        $out .= html_writer::end_div() . html_writer::end_div();
        return $out;
    }

    /**
     * Notice when an older scan is shown.
     *
     * @param \stdClass $scan
     * @param string $tab
     * @param int $latestid
     * @return string
     */
    protected function older_notice(\stdClass $scan, string $tab, int $latestid): string {
        return $this->output->notification(
            $this->str('olderscan', userdate($scan->timestarted)) . ' ' .
            html_writer::link(
                new moodle_url('/local/privacyscanner/index.php', ['tab' => $tab, 'scanid' => $latestid]),
                $this->str('showlatest')
            ),
            \core\output\notification::NOTIFY_INFO
        );
    }

    /**
     * System scan tab.
     *
     * @param \stdClass|null $scan
     * @param array $results
     * @param bool $islatest
     * @param int $latestid
     * @return string
     */
    public function system_page(?\stdClass $scan, array $results, bool $islatest, int $latestid): string {
        $out = $this->disclaimer();
        if (!$scan) {
            return $out . $this->empty_state('system');
        }
        if (!$islatest) {
            $out .= $this->older_notice($scan, 'system', $latestid);
        }
        $out .= $this->status_panel($scan);
        $out .= $this->components_table($results);
        return $out;
    }

    /**
     * Last scan line.
     *
     * @param \stdClass $scan
     * @return string
     */
    protected function lastscan_line(\stdClass $scan): string {
        global $DB;
        $user = $scan->userid ? $DB->get_record('user', ['id' => $scan->userid]) : null;
        return html_writer::tag('div', $this->str('lastscan', (object)[
            'date' => userdate($scan->timestarted),
            'user' => $user ? fullname($user) : $this->str('system'),
            'duration' => $scan->timefinished ? format_time(max(1, $scan->timefinished - $scan->timestarted)) : '-',
        ]), ['class' => 'text-muted small mt-2']);
    }

    /**
     * Tile with a number.
     *
     * @param string $number
     * @param string $label
     * @param string $small
     * @param string $statusclass
     * @return string
     */
    protected function tile(string $number, string $label, string $small, string $statusclass): string {
        $tile = html_writer::tag('div', $number, ['class' => 'local-privacyscanner-tilenum']);
        $tile .= html_writer::tag('div', s($label), ['class' => 'local-privacyscanner-tilelabel']);
        $tile .= html_writer::tag('div', $small, ['class' => 'small']);
        return html_writer::div($tile, 'local-privacyscanner-tile local-privacyscanner-status-' . $statusclass);
    }

    /**
     * Key figures of a status panel: counting findings and critical entries.
     *
     * @param array $sum
     * @param string $kind system|course
     * @param int $overall
     * @return string
     */
    protected function keyfigures(array $sum, string $kind, int $overall): string {
        $findings = (int)$sum['rated']['findings'];
        $critical = (int)$sum['criticalcount'];
        $figure = function (int $value, string $label, int $status, string $help): string {
            return html_writer::div(
                html_writer::span((string)$value, 'local-privacyscanner-keynum local-privacyscanner-status-' . $status) . ' ' .
                html_writer::span(s($label), 'small'),
                'local-privacyscanner-keyfigure text-nowrap',
                ['title' => $help]
            );
        };
        $out = $figure(
            $findings,
            $this->str($findings === 1 ? 'kf_findings_one' : 'kf_findings'),
            $findings ? $overall : status::OK,
            $this->str('kf_findings_help')
        );
        $out .= $figure(
            $critical,
            $this->str(($kind === 'course' ? 'kf_criticalcourses' : 'kf_criticalcomponents') . ($critical === 1 ? '_one' : '')),
            $critical ? status::CRIT : status::OK,
            $this->str($kind === 'course' ? 'kf_criticalcourses_help' : 'kf_criticalcomponents_help')
        );
        return html_writer::div($out, 'local-privacyscanner-keyfigures d-flex flex-wrap justify-content-center my-2');
    }

    /**
     * Status panel frame.
     *
     * @param int $overall
     * @param string $title
     * @param string $left
     * @param array $sum Summary with score, the bucket of rated entries and the number of critical entries.
     * @param string $kind
     * @param string $tiles
     * @param string $footer
     * @return string
     */
    protected function panel(
        int $overall,
        string $title,
        string $left,
        array $sum,
        string $kind,
        string $tiles,
        string $footer
    ): string {
        $out = html_writer::start_div('local-privacyscanner-statuspanel card mb-4 local-privacyscanner-border-' . $overall);
        $out .= html_writer::start_div('card-body');
        $out .= html_writer::start_div('d-flex flex-wrap align-items-start justify-content-between');
        $head = html_writer::tag('div', $title, ['class' => 'text-muted small text-uppercase']);
        $out .= html_writer::div($head . $left, 'local-privacyscanner-statusleft mb-3');
        $score = (int)$sum['score'];
        $right = html_writer::tag('div', $score . ' %', ['class' => 'local-privacyscanner-score local-privacyscanner-color-'
            . $overall]);
        // Calculation and explanations are in the FAQ; the panel only shows the result.
        $help = html_writer::link(
            new moodle_url('/local/privacyscanner/index.php', ['tab' => 'faq'], 'local-privacyscanner-faq-platformscore'),
            $this->output->pix_icon('help', $this->str('score_howto'), 'core'),
            ['title' => $this->str('score_howto'), 'class' => 'ms-1 ml-1']
        );
        $right .= html_writer::tag('div', $this->str('score') . $help, ['class' => 'text-muted small']);
        if (!empty($sum['area']['cap'])) {
            $right .= html_writer::tag('div', $this->str('score_capped', (object)['cap' => $sum['area']['cap'],
                'raw' => format_float((float)$sum['area']['raw'], 1)]), ['class' => 'small text-muted']);
        }
        $right .= $this->keyfigures($sum, $kind, $overall);
        $right .= $this->score_minilegend();
        $right .= html_writer::div($this->scan_button($kind), 'mt-2', [
            'title' => $this->str($kind === 'course' ? 'scancourses_hint' : 'scan_hint'),
        ]);
        $out .= html_writer::div($right, 'text-center local-privacyscanner-statusright');
        $out .= html_writer::end_div();
        $out .= html_writer::div($tiles, 'local-privacyscanner-tiles d-flex flex-wrap mt-2');
        if ($footer !== '') {
            $out .= html_writer::tag('p', $footer, ['class' => 'text-muted small mt-2 mb-0']);
        }
        $out .= html_writer::end_div() . html_writer::end_div();
        return $out;
    }

    /**
     * Platform status panel (system scan).
     *
     * @param \stdClass $scan
     * @return string
     */
    public function status_panel(\stdClass $scan): string {
        $sum = summary::live($scan);
        $overall = (int)$sum['overall'];
        $left = html_writer::tag(
            'div',
            s(status::overall_label($overall)),
            ['class' => 'local-privacyscanner-bigstatus local-privacyscanner-status-' . $overall]
        );
        $left .= html_writer::start_div('mt-2');
        $left .= html_writer::span($this->str('col_privacy') . ': ', 'mr-1 me-1') .
            status::badge('privacy', (int)$sum['privacy']);
        $left .= html_writer::span('', 'mx-2');
        $left .= html_writer::span($this->str('col_flow') . ': ', 'mr-1 me-1') . status::badge('flow', (int)$sum['flow']);
        $left .= html_writer::end_div();
        $left .= $this->lastscan_line($scan);

        $tiles = '';
        foreach ([2, 1, 0] as $s) {
            $tiles .= $this->tile(
                (string)$sum['active']['overall'][$s],
                status::overall_label($s),
                $this->str('ofwhichaddons', $sum['addonactive']['overall'][$s]),
                (string)$s
            );
        }
        $tiles .= $this->tile(
            (string)$sum['active']['count'],
            $this->str('activecomponents'),
            $this->str('componentsources', (object)$sum['bysource']),
            'info'
        );
        $crit = (float)($sum['exposure'][status::CRIT] ?? 0);
        $warn = (float)($sum['exposure'][status::WARN] ?? 0);
        $tiles .= $this->tile(
            format_float($crit * 100, 0) . ' %',
            $this->str('exposure_critical'),
            $this->str('exposure_warn', format_float($warn * 100, 0)) . '<br>' . $this->reach_basis_text($sum),
            $crit > 0 ? (string)status::CRIT : ($warn > 0 ? (string)status::WARN : (string)status::OK)
        );
        $potential = (int)$sum['potential'][status::CRIT] + (int)$sum['potential'][status::WARN];
        $tiles .= $this->tile(
            (string)$potential,
            $this->str('potential_title'),
            $this->str('potential_desc', (object)['crit' => (int)$sum['potential'][status::CRIT],
                'warn' => (int)$sum['potential'][status::WARN]]),
            'potential'
        );
        $footer = '';
        $sum['rated'] = $sum['active'];
        $sum['criticalcount'] = count($sum['critical']);
        return $this->panel($overall, $this->str('platformstatus'), $left, $sum, 'system', $tiles, $footer);
    }

    /**
     * Filter select.
     *
     * @param string $name
     * @param string $label
     * @param array $options
     * @return string
     */
    protected function filter_select(string $name, string $label, array $options): string {
        $o = html_writer::tag('option', s(get_string('all')), ['value' => '']);
        foreach ($options as $v => $t) {
            $o .= html_writer::tag('option', s($t), ['value' => (string)$v]);
        }
        return html_writer::div(
            html_writer::tag('label', s($label), ['class' => 'small mb-0 d-block', 'for' => 'local-privacyscanner-f-' . $name]) .
            html_writer::tag('select', $o, [
                'class' => 'custom-select form-select form-select-sm',
                'id' => 'local-privacyscanner-f-' . $name,
                'data-filter' => $name,
            ]),
            'local-privacyscanner-filter mr-2 me-2 mb-2'
        );
    }

    /**
     * Toolbar with search, filters, grouping, columns and reset.
     *
     * @param string $filters HTML of the filter selects.
     * @param array $groups value => label
     * @param array $columns Column definition.
     * @param string $placeholder Placeholder of the search field.
     * @return string
     */
    protected function toolbar(string $filters, array $groups, array $columns, string $placeholder): string {
        $tb = html_writer::start_div('local-privacyscanner-toolbar d-flex flex-wrap align-items-end mb-2');
        $tb .= html_writer::div(
            html_writer::tag('label', $this->str('search'), ['class' => 'small mb-0 d-block',
                'for' => 'local-privacyscanner-search']) .
            html_writer::empty_tag('input', [
                'type' => 'search',
                'id' => 'local-privacyscanner-search',
                'data-filter' => 'q',
                'class' => 'form-control form-control-sm',
                'placeholder' => $placeholder,
            ]),
            'local-privacyscanner-filter mr-2 me-2 mb-2'
        );
        $tb .= $filters;
        $gopts = '';
        foreach ($groups as $v => $t) {
            $gopts .= html_writer::tag('option', s($t), ['value' => $v]);
        }
        $tb .= html_writer::div(
            html_writer::tag('label', $this->str('groupby'), ['class' => 'small mb-0 d-block',
                'for' => 'local-privacyscanner-group']) .
            html_writer::tag('select', $gopts, ['class' => 'custom-select form-select form-select-sm',
                'id' => 'local-privacyscanner-group']),
            'local-privacyscanner-filter mr-2 me-2 mb-2'
        );
        $checks = '';
        foreach ($columns as $key => $def) {
            if (!$def[2]) {
                continue;
            }
            $cid = 'local-privacyscanner-col-' . $key;
            $checks .= html_writer::div(
                html_writer::empty_tag('input', ['type' => 'checkbox', 'class' => 'form-check-input', 'id' => $cid,
                    'data-col' => $key]) .
                html_writer::tag('label', $this->str('col_' . $key), ['class' => 'form-check-label', 'for' => $cid]),
                'form-check'
            );
        }
        $tb .= html_writer::div(html_writer::tag(
            'details',
            html_writer::tag('summary', $this->str('columns'), ['class' => 'btn btn-sm btn-outline-secondary']) .
            html_writer::div($checks, 'local-privacyscanner-colpicker card card-body p-2')
        ), 'mr-2 me-2 mb-2 local-privacyscanner-columns');
        $tb .= html_writer::div(html_writer::tag(
            'button',
            $this->str('resetview'),
            ['type' => 'button', 'class' => 'btn btn-sm btn-link', 'data-action' => 'reset']
        ), 'mb-2');
        $tb .= html_writer::end_div();
        $tb .= html_writer::tag('div', '', ['class' => 'local-privacyscanner-count small text-muted mb-1',
            'aria-live' => 'polite']);
        return $tb;
    }

    /**
     * Table head.
     *
     * @param array $columns
     * @return string
     */
    protected function table_head(array $columns): string {
        $out = html_writer::start_tag('thead') . html_writer::start_tag('tr');
        foreach ($columns as $key => $def) {
            $out .= html_writer::tag(
                'th',
                html_writer::tag(
                    'button',
                    $this->str('col_' . $key) . html_writer::span('', 'local-privacyscanner-sorticon'),
                    ['type' => 'button', 'class' => 'btn btn-link p-0 local-privacyscanner-sort', 'data-sort' => $key]
                ),
                ['data-col' => $key, 'data-sorttype' => $def[1], 'scope' => 'col', 'aria-sort' => 'none']
            );
        }
        return $out . html_writer::end_tag('tr') . html_writer::end_tag('thead');
    }

    /**
     * Table row.
     *
     * @param array $columns
     * @param array $cells key => [html, sortvalue]
     * @param array $attributes
     * @return string
     */
    protected function table_row(array $columns, array $cells, array $attributes): string {
        $tr = '';
        foreach (array_keys($columns) as $key) {
            $tr .= html_writer::tag('td', $cells[$key][0], ['data-col' => $key, 'data-sortvalue' => $cells[$key][1]]);
        }
        return html_writer::tag('tr', $tr, $attributes + ['class' => 'local-privacyscanner-row']);
    }

    /**
     * Wrap a table with its toolbar and initialise the JavaScript.
     *
     * @param string $id
     * @param array $config
     * @param string $heading
     * @param string $toolbar
     * @param string $thead
     * @param string $rows
     * @param string $legend
     * @return string
     */
    protected function table_wrapper(
        string $id,
        array $config,
        string $heading,
        string $toolbar,
        string $thead,
        string $rows,
        string $legend
    ): string {
        $out = html_writer::start_div('local-privacyscanner-overview', ['id' => $id, 'data-config' => json_encode($config)]);
        $out .= $this->output->heading($heading, 3);
        $out .= $this->score_legend($id === 'local-privacyscanner-courses' ? 'course' : 'system');
        $out .= $toolbar;
        $out .= html_writer::start_div('table-responsive');
        $out .= html_writer::tag(
            'table',
            $thead . html_writer::tag('tbody', $rows),
            ['class' => 'generaltable table table-sm table-hover local-privacyscanner-table']
        );
        $out .= html_writer::end_div();
        $out .= html_writer::tag('p', $legend, ['class' => 'small text-muted']);
        $out .= html_writer::end_div();
        $this->page->requires->js_call_amd('local_privacyscanner/overview', 'init', [$id]);
        $this->overrides_js();
        return $out;
    }

    /**
     * Base JS configuration.
     *
     * @param array $columns
     * @param array $labels
     * @param array $fixed
     * @param string $sort
     * @param string $group
     * @param string $storagekey
     * @param string $countstr
     * @return array
     */
    protected function js_config(
        array $columns,
        array $labels,
        array $fixed,
        string $sort,
        string $group,
        string $storagekey,
        string $countstr
    ): array {
        return [
            'labels' => $labels,
            'countstr' => $countstr,
            'defaults' => array_map(function ($c) {
                return $c[0];
            }, $columns),
            'fixed' => $fixed,
            'defaultsort' => $sort,
            'defaultdir' => $sort === 'score' ? 'asc' : 'desc',
            'defaultgroup' => $group,
            'statusgroups' => ['privacy', 'flow', 'overall', 'access'],
            'grouporder' => [
                'source' => ['config', 'addon', 'standard', 'core'],
                'enabled' => ['1', '0', 'na'],
                'visible' => ['1', '0'],
            ],
            'storagekey' => $storagekey,
        ];
    }

    /**
     * Component table of the system scan.
     *
     * @param array $results
     * @return string
     */
    public function components_table(array $results): string {
        $types = [];
        foreach ($results as $r) {
            $types[$r->plugintype] = report::type_name($r->plugintype);
        }
        \core_collator::asort($types);
        $labels = [
            'source' => ['config' => report::source_name('config'), 'addon' => report::source_name('addon'),
                'standard' => report::source_name('standard'), 'core' => report::source_name('core')],
            'privacy' => [status::privacy_label(0), status::privacy_label(1), status::privacy_label(2)],
            'flow' => [status::flow_label(0), status::flow_label(1), status::flow_label(2)],
            'overall' => [status::overall_label(0), status::overall_label(1), status::overall_label(2)],
            'enabled' => ['1' => get_string('yes'), '0' => get_string('no'), 'na' => $this->str('enabled_na')],
            'type' => $types,
            'groupprefix' => [
                'source' => $this->str('col_source'), 'type' => $this->str('col_type'),
                'privacy' => $this->str('col_privacy'), 'flow' => $this->str('col_flow'),
                'overall' => $this->str('col_overall'), 'enabled' => $this->str('col_enabled'),
            ],
        ];
        $config = $this->js_config(
            self::COLUMNS,
            $labels,
            ['name', 'score', 'privacy', 'flow'],
            'score',
            'source',
            'local_privacyscanner_overview_v4',
            $this->str('showingcount')
        );

        $filters = $this->filter_select('source', $this->str('col_source'), $labels['source']);
        $filters .= $this->filter_select('type', $this->str('col_type'), $types);
        $filters .= $this->filter_select('privacy', $this->str('col_privacy'), array_reverse($labels['privacy'], true));
        $filters .= $this->filter_select('flow', $this->str('col_flow'), array_reverse($labels['flow'], true));
        $filters .= $this->filter_select('enabled', $this->str('col_enabled'), $labels['enabled']);
        $groups = ['none' => $this->str('group_none'), 'source' => $this->str('col_source'), 'type' => $this->str('col_type'),
            'privacy' => $this->str('col_privacy'), 'flow' => $this->str('col_flow'), 'overall' => $this->str('col_overall'),
            'enabled' => $this->str('col_enabled')];

        $rows = '';
        $sourceorder = ['config' => 0, 'addon' => 1, 'standard' => 2, 'core' => 3];
        foreach ($results as $r) {
            overrides::apply('system', $r);
            $p = (int)$r->privacystatus;
            $f = (int)$r->flowstatus;
            $o = max($p, $f);
            $enabled = $r->enabled === null ? 'na' : ((int)$r->enabled ? '1' : '0');
            $url = new moodle_url('/local/privacyscanner/component.php', ['id' => $r->id]);
            $typename = report::type_name($r->plugintype);
            $cells = [
                'name' => [html_writer::link($url, s($r->displayname), ['class' => 'font-weight-bold fw-bold']) .
                    $this->comment_icon('system', $r->component) .
                    html_writer::tag('div', s($r->component), ['class' => 'small text-muted']),
                    \core_text::strtolower($r->displayname)],
                'score' => [score::badge((int)$r->score), (int)$r->score],
                'privacy' => [status::badge('privacy', $p), $p],
                'flow' => [status::badge('flow', $f), $f],
                'overall' => [status::badge('overall', $o), $o],
                'component' => [s($r->component), $r->component],
                'type' => [s($typename), $typename],
                'source' => [s(report::source_name($r->source)), $sourceorder[$r->source] ?? 4],
                'enabled' => [s(report::enabled_name($r->enabled)), $enabled],
                'api' => [s(report::api_name($r->privacyapi)), $r->privacyapi],
                'version' => [s((string)$r->versiondisk), (string)$r->versiondisk],
                'release' => [s((string)$r->pluginrelease), (string)$r->pluginrelease],
                'personaltables' => [(int)$r->personaltables, (int)$r->personaltables],
                'domains' => [(int)$r->domaincount, (int)$r->domaincount],
                'findings' => [(int)$r->findingscount, (int)$r->findingscount],
                'reach' => [(float)$r->reach > 0 ? format_float((float)$r->reach * 100, 0) . ' %' :
                    html_writer::span(
                        $this->str('potential_short'),
                        'local-privacyscanner-potential',
                        ['title' => $this->str('potential_help')]
                    ), (float)$r->reach],
                'risk' => [risk::format((float)$r->risk), (float)$r->risk],
                'path' => [html_writer::tag('code', s((string)$r->path), ['class' => 'small']), (string)$r->path],
                'manual' => [$this->manual_cell('system', $r->component, $r), (int)$r->accepted * 2 + (int)$r->overridden],
            ];
            $rows .= $this->table_row(self::COLUMNS, $cells, [
                'data-search' => \core_text::strtolower($r->displayname . ' ' . $r->component . ' ' . $typename . ' ' . $r->path),
                'data-source' => $r->source,
                'data-type' => $r->plugintype,
                'data-privacy' => $p,
                'data-flow' => $f,
                'data-overall' => $o,
                'data-enabled' => $enabled,
                'data-item' => $r->component,
                'data-baseprivacy' => (int)$r->baseprivacystatus,
                'data-baseflow' => (int)$r->baseflowstatus,
                'data-baseoverall' => max((int)$r->baseprivacystatus, (int)$r->baseflowstatus),
                'data-basescore' => (int)$r->basescore,
            ]);
        }
        return $this->table_wrapper(
            'local-privacyscanner-overview',
            $config,
            $this->str('components'),
            $this->toolbar($filters, $groups, self::COLUMNS, $this->str('search_placeholder')),
            $this->table_head(self::COLUMNS),
            $rows,
            $this->str('legend')
        );
    }

    /**
     * Course scan tab.
     *
     * @param \stdClass|null $scan
     * @param array $results
     * @param bool $islatest
     * @param int $latestid
     * @return string
     */
    public function course_page(?\stdClass $scan, array $results, bool $islatest, int $latestid): string {
        $out = $this->disclaimer();
        if (!license::has_pro()) {
            return $out . $this->pro_teaser();
        }
        if (!$scan) {
            return $out . $this->empty_state('course');
        }
        if (!$islatest) {
            $out .= $this->older_notice($scan, 'course', $latestid);
        }
        $out .= $this->course_status_panel($scan);
        $out .= $this->courses_table($results);
        return $out;
    }

    /**
     * Course status panel.
     *
     * @param \stdClass $scan
     * @return string
     */
    public function course_status_panel(\stdClass $scan): string {
        $sum = course_summary::live($scan);
        $overall = (int)$sum['area']['status'];
        $left = html_writer::tag(
            'div',
            s($this->str('cstatus_' . $overall)),
            ['class' => 'local-privacyscanner-bigstatus local-privacyscanner-status-' . $overall]
        );
        $left .= html_writer::start_div('mt-2');
        $left .= html_writer::span($this->str('col_flow') . ': ', 'mr-1 me-1') .
            status::badge('flow', (int)$sum['used']['flowmax']);
        $left .= html_writer::span('', 'mx-2');
        $left .= html_writer::span($this->str('col_access') . ': ', 'mr-1 me-1') .
            status::badge('privacy', (int)$sum['used']['accessmax']);
        $left .= html_writer::end_div();
        $left .= $this->lastscan_line($scan);
        if (empty($sum['hassystemscan'])) {
            $left .= html_writer::tag('div', $this->str('cf_nosystemscan'), ['class' => 'small mt-1 text-warning']);
        }
        $people = $sum['people'];
        $total = max(1, (int)$people['total']);
        $tiles = '';
        foreach ([2, 1, 0] as $st) {
            if ($people['basis'] === 'courses') {
                $tiles .= $this->tile(
                    (string)$sum['visible']['overall'][$st],
                    $this->str('cstatus_' . $st),
                    $this->str('coursesinstatus'),
                    (string)$st
                );
            } else {
                $n = (int)$people['exposed'][$st];
                $tiles .= $this->tile(
                    format_float($n * 100 / $total, 0) . ' %',
                    $this->str('people_' . $st),
                    $this->str('people_count', (object)['n' => $n, 'courses' => $sum['used']['overall'][$st]]),
                    (string)$st
                );
            }
        }
        $tiles .= $this->tile(
            (string)$sum['used']['count'],
            $this->str('usedcourses'),
            $this->str('usedcourses_of', (object)['all' => $sum['all']['count'], 'people' => $people['total'],
                'days' => reach::period_days(), 'basis' => $this->str('personbasis_' . $people['basis'])]),
            'info'
        );
        $notes = [];
        if ($sum['unusedcritical']) {
            $notes[] = $this->str('unusedcritical', $sum['unusedcritical']);
        }
        if ($sum['hiddencritical']) {
            $notes[] = $this->str('hiddencritical', $sum['hiddencritical']);
        }
        $sum['rated'] = $sum['used'];
        $sum['criticalcount'] = count($sum['critical']);
        return $this->panel($overall, $this->str('coursesstatus'), $left, $sum, 'course', $tiles, implode(' ', $notes));
    }

    /**
     * Text on the basis of the reach (people of the reference period).
     *
     * @param array $sum System summary.
     * @return string
     */
    protected function reach_basis_text(array $sum): string {
        $basis = (string)($sum['reachbasis'] ?? '');
        if ($basis === '') {
            return '';
        }
        return $this->str('reachbasis_' . $basis, (object)['persons' => (int)($sum['persons'] ?? 0),
            'days' => (int)($sum['period'] ?? reach::PERIOD)]);
    }

    /**
     * Course table.
     *
     * @param array $results
     * @return string
     */
    public function courses_table(array $results): string {
        $categories = [];
        foreach ($results as $r) {
            $categories[(string)$r->categoryid] = format_string((string)$r->categoryname);
        }
        \core_collator::asort($categories);
        $labels = [
            'flow' => [status::flow_label(0), status::flow_label(1), status::flow_label(2)],
            'access' => [status::label('privacy', 0), status::label('privacy', 1), status::label('privacy', 2)],
            'visible' => ['1' => get_string('yes'), '0' => get_string('no')],
            'category' => $categories,
            'groupprefix' => [
                'flow' => $this->str('col_flow'), 'access' => $this->str('col_access'), 'category' => $this->str('col_category'),
                'visible' => $this->str('col_visible'),
            ],
        ];
        $config = $this->js_config(
            self::CCOLUMNS,
            $labels,
            ['coursename', 'score', 'flow'],
            'score',
            'none',
            'local_privacyscanner_courses_v3',
            $this->str('showingcountcourses')
        );

        $filters = $this->filter_select('category', $this->str('col_category'), $categories);
        $filters .= $this->filter_select('flow', $this->str('col_flow'), array_reverse($labels['flow'], true));
        $filters .= $this->filter_select('access', $this->str('col_access'), array_reverse($labels['access'], true));
        $filters .= $this->filter_select('visible', $this->str('col_visible'), $labels['visible']);
        $groups = ['none' => $this->str('group_none'), 'flow' => $this->str('col_flow'), 'access' => $this->str('col_access'),
            'category' => $this->str('col_category'), 'visible' => $this->str('col_visible')];

        $rows = '';
        foreach ($results as $r) {
            overrides::apply('course', $r);
            $f = (int)$r->flowstatus;
            $url = new moodle_url('/local/privacyscanner/course.php', ['id' => $r->id]);
            $name = format_string($r->fullname);
            $cells = [
                'coursename' => [html_writer::link($url, $name, ['class' => 'font-weight-bold fw-bold']) .
                    $this->comment_icon('course', (string)$r->courseid) .
                    html_writer::tag('div', s($r->shortname), ['class' => 'small text-muted']),
                    \core_text::strtolower($r->fullname)],
                'score' => [score::badge((int)$r->score), (int)$r->score],
                'flow' => [status::badge('flow', $f), $f],
                'access' => [status::badge('privacy', (int)$r->privacystatus), (int)$r->privacystatus],
                'persons' => [(int)$r->persons, (int)$r->persons],
                'shortname' => [s($r->shortname), $r->shortname],
                'courseid' => [html_writer::link(new moodle_url('/course/view.php', ['id' => $r->courseid]), $r->courseid),
                    (int)$r->courseid],
                'category' => [format_string((string)$r->categoryname), (string)$r->categoryname],
                'visible' => [course_report::visible_name($r->visible), (string)(int)$r->visible],
                'participants' => [(int)$r->participants, (int)$r->participants],
                'activities' => [(int)$r->activities, (int)$r->activities],
                'embeds' => [(int)$r->embeds, (int)$r->embeds],
                'domains' => [(int)$r->domaincount, (int)$r->domaincount],
                'lti' => [(int)$r->lticount, (int)$r->lticount],
                'findings' => [(int)$r->findingscount, (int)$r->findingscount],
                'risk' => [risk::format((float)$r->risk), (float)$r->risk],
                'startdate' => [$r->startdate ? userdate($r->startdate, get_string('strftimedatefullshort', 'langconfig')) : '-',
                    (int)$r->startdate],
                'manual' => [$this->manual_cell('course', (string)$r->courseid, $r), (int)$r->accepted * 2 + (int)$r->overridden],
            ];
            $rows .= $this->table_row(self::CCOLUMNS, $cells, [
                'data-search' => \core_text::strtolower($r->fullname . ' ' . $r->shortname . ' ' . $r->categoryname . ' ' .
                    $r->courseid),
                'data-category' => (string)$r->categoryid,
                'data-flow' => $f,
                'data-access' => (int)$r->privacystatus,
                'data-visible' => (string)(int)$r->visible,
                'data-item' => (string)$r->courseid,
                'data-baseflow' => (int)$r->baseflowstatus,
                'data-basescore' => (int)$r->basescore,
            ]);
        }
        return $this->table_wrapper(
            'local-privacyscanner-courses',
            $config,
            $this->str('courses'),
            $this->toolbar($filters, $groups, self::CCOLUMNS, $this->str('csearch_placeholder')),
            $this->table_head(self::CCOLUMNS),
            $rows,
            $this->str('clegend')
        );
    }

    /**
     * History tab.
     *
     * @param array $scans System scans.
     * @param array $cscans Course scans.
     * @param int $selected Preselected system scan.
     * @param int $cselected Preselected course scan.
     * @param array $exports Exports of the current user.
     * @param int $started Id of an export that has just been started.
     * @return string
     */
    public function history_page(
        array $scans,
        array $cscans,
        int $selected,
        int $cselected,
        array $exports = [],
        int $started = 0
    ): string {
        $out = $this->disclaimer();
        $out .= $this->exports_list($exports, $started);
        $out .= $this->output->heading($this->str('history_system'), 3);
        if ($scans) {
            $out .= $this->history_table($scans, $selected, 'system');
            $out .= $this->export_form('system', $scans, $selected);
        } else {
            $out .= html_writer::tag('p', $this->str('noscanyet'), ['class' => 'text-muted']);
        }
        $out .= $this->output->heading($this->str('history_course'), 3, 'mt-5');
        if (!license::has_pro()) {
            $out .= html_writer::tag('p', $this->str('pro_history'), ['class' => 'text-muted']);
        } else if ($cscans) {
            $out .= $this->history_table($cscans, $cselected, 'course');
            $out .= $this->export_form('course', $cscans, $cselected);
        } else {
            $out .= html_writer::tag('p', $this->str('noscanyet'), ['class' => 'text-muted']);
        }
        return $out;
    }

    /**
     * List of the exports of the current user (generated in the background).
     *
     * The status of waiting exports is updated by the AMD module local_privacyscanner/exports without reloading the page.
     *
     * @param array $exports
     * @param int $started Id of an export that has just been started (highlighted).
     * @return string
     */
    protected function exports_list(array $exports, int $started = 0): string {
        $out = $this->output->heading($this->output->pix_icon('t/download', '') . ' ' . $this->str('export_list'), 3);
        $out .= html_writer::tag('p', $this->str('export_list_desc', export_job::DAYS), ['class' => 'text-muted']);
        if (!$exports) {
            $out .= html_writer::tag('p', $this->str('export_none'), ['class' => 'text-muted small']);
            return html_writer::div($out, 'local-privacyscanner-exports mb-4', ['id' => 'local-privacyscanner-exports']);
        }
        $rows = '';
        $pending = [];
        foreach ($exports as $job) {
            $status = (int)$job->status;
            if ($status === export_job::QUEUED || $status === export_job::RUNNING) {
                $pending[] = (int)$job->id;
            }
            $cells = html_writer::tag('td', userdate($job->timecreated, get_string('strftimedatetimeshort', 'langconfig')));
            $cells .= html_writer::tag('td', s($this->str('history_' . $job->kind) . ': ' . $this->str('type_' . $job->type)));
            $cells .= html_writer::tag('td', s($this->str('format_' . $job->format)));
            $cells .= html_writer::tag('td', $this->export_status($job), ['data-region' => 'status']);
            $cells .= html_writer::tag('td', $this->export_actions($job), ['data-region' => 'actions']);
            $class = (int)$job->id === $started ? 'table-info' : '';
            $rows .= html_writer::tag('tr', $cells, ['data-exportid' => $job->id, 'data-status' => $status, 'class' => $class]);
        }
        $head = '';
        foreach (['export_requested', 'reporttype', 'format', 'export_status'] as $key) {
            $head .= html_writer::tag('th', $this->str($key), ['scope' => 'col']);
        }
        $head .= html_writer::tag('th', get_string('actions'), ['scope' => 'col']);
        $out .= html_writer::tag(
            'table',
            html_writer::tag('thead', html_writer::tag('tr', $head)) . html_writer::tag('tbody', $rows),
            ['class' => 'generaltable table table-sm', 'aria-live' => 'polite']
        );
        if ($pending) {
            $this->page->requires->js_call_amd('local_privacyscanner/exports', 'init', [
                'local-privacyscanner-exports',
                $pending,
            ]);
        }
        return html_writer::div($out, 'local-privacyscanner-exports mb-4', ['id' => 'local-privacyscanner-exports']);
    }

    /**
     * Status cell of an export.
     *
     * @param \stdClass $job
     * @return string
     */
    public function export_status(\stdClass $job): string {
        $status = (int)$job->status;
        $text = s($this->str('export_status_' . $status));
        if ($status === export_job::QUEUED || $status === export_job::RUNNING) {
            $spinner = html_writer::span('', 'spinner-border spinner-border-sm me-1 mr-1', ['aria-hidden' => 'true']);
            $text = $spinner . $text;
            if ($status === export_job::QUEUED && time() - (int)$job->timecreated > export_job::WAITHINT) {
                $text .= html_writer::div($this->str('export_cronhint'), 'small text-warning');
            }
        } else if ($status === export_job::FAILED && $job->error) {
            $text .= html_writer::div(s($job->error), 'small text-danger');
        }
        return $text;
    }

    /**
     * Action buttons of an export.
     *
     * @param \stdClass $job
     * @return string
     */
    public function export_actions(\stdClass $job): string {
        $actions = '';
        if ((int)$job->status === export_job::DONE) {
            $actions .= html_writer::link(
                export_job::url($job),
                $this->output->pix_icon('t/download', '') . ' ' . $this->str('download'),
                ['class' => 'btn btn-sm btn-primary mr-1 me-1', 'data-action' => 'download']
            );
        }
        $actions .= html_writer::link(
            new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history',
            'action' => 'deleteexport', 'exportid' => $job->id, 'sesskey' => sesskey()]),
            get_string('delete'),
            ['class' => 'btn btn-sm btn-outline-danger']
        );
        return $actions;
    }

    /**
     * Table of previous scans.
     *
     * @param array $scans
     * @param int $selected
     * @param string $kind system|course
     * @return string
     */
    protected function history_table(array $scans, int $selected, string $kind): string {
        global $DB;
        $course = $kind === 'course';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table table-sm local-privacyscanner-history';
        $table->head = $course ?
            [$this->str('scandate'), $this->str('startedby'), $this->str('courses'), $this->str('col_flow'), $this->str('score'),
                $this->str('change'), get_string('actions')] :
            [$this->str('scandate'), $this->str('startedby'), $this->str('moodlerelease'), $this->str('count'),
                $this->str('col_overall'), $this->str('col_privacy'), $this->str('col_flow'), $this->str('score'),
                $this->str('change'), get_string('actions')];
        $userids = array_filter(array_unique(array_column($scans, 'userid')));
        $users = $userids ? $DB->get_records_list('user', 'id', $userids) : [];
        $list = array_values($scans);
        $tab = $course ? 'course' : 'system';
        $param = $course ? 'cscanid' : 'scanid';
        foreach ($list as $i => $scan) {
            $sum = $course ? course_summary::live($scan) : summary::live($scan);
            $prev = $list[$i + 1] ?? null;
            $change = '-';
            if ($prev) {
                $ps = $course ? course_summary::live($prev) : summary::live($prev);
                $d = $sum['score'] - $ps['score'];
                $change = ($d > 0 ? '+' : '') . $d;
            }
            $actions = html_writer::link(
                new moodle_url('/local/privacyscanner/index.php', ['tab' => $tab, 'scanid' => $scan->id]),
                $this->str('view'),
                ['class' => 'btn btn-sm btn-outline-primary mr-1 me-1']
            );
            $actions .= html_writer::link(new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history',
                $param => $scan->id]) .
                '#local-privacyscanner-export-'
                    . $kind, $this->str('export'), ['class' => 'btn btn-sm btn-outline-secondary mr-1 me-1']);
            $actions .= html_writer::link(
                new moodle_url('/local/privacyscanner/index.php', ['tab' => 'history', 'action' => 'delete',
                'kind' => $kind, 'scanid' => $scan->id, 'sesskey' => sesskey()]),
                get_string('delete'),
                ['class' => 'btn btn-sm btn-outline-danger']
            );
            $date = userdate($scan->timestarted, get_string('strftimedatetimeshort', 'langconfig'));
            if (!$scan->timefinished) {
                $date .= ' ' . html_writer::span($this->str('incomplete'), 'badge bg-secondary badge-secondary');
            }
            $by = $scan->userid && isset($users[$scan->userid]) ? fullname($users[$scan->userid]) : $this->str('system');
            if ($course) {
                $cells = [$date, $by, (int)$scan->coursecount,
                    html_writer::span(
                        s($this->str('cstatus_' . (int)$sum['flow'])),
                        'local-privacyscanner-badge local-privacyscanner-status-' . (int)$sum['flow']
                    ),
                    $sum['score'], $change, $actions];
            } else {
                $cells = [$date, $by, s((string)$scan->moodlerelease), (int)$scan->componentcount,
                    status::badge('overall', (int)$sum['overall']), status::badge('privacy', (int)$sum['privacy']),
                    status::badge('flow', (int)$sum['flow']), $sum['score'], $change, $actions];
            }
            $row = new \html_table_row($cells);
            if ((int)$scan->id === $selected) {
                $row->attributes['class'] = 'table-active';
            }
            $table->data[] = $row;
        }
        return html_writer::table($table);
    }

    /**
     * Export form.
     *
     * @param string $kind system|course
     * @param array $scans
     * @param int $selected
     * @return string
     */
    public function export_form(string $kind, array $scans, int $selected): string {
        $prefix = 'local-privacyscanner-' . $kind . '-';
        $out = html_writer::start_div('card mt-3 mb-4', ['id' => 'local-privacyscanner-export-' . $kind]);
        $out .= html_writer::start_div('card-body');
        $out .= $this->output->heading($this->str('exportheading_' . $kind), 4, 'card-title');
        $out .= html_writer::start_tag('form', [
            'method' => 'get',
            'action' => (new moodle_url('/local/privacyscanner/export.php'))->out(false),
            'class' => 'local-privacyscanner-exportform',
        ]);
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'kind', 'value' => $kind]);

        $opts = '';
        foreach ($scans as $scan) {
            $attrs = ['value' => $scan->id];
            if ((int)$scan->id === $selected) {
                $attrs['selected'] = 'selected';
            }
            $label = $kind === 'course' ? $this->str('cstatus_' . (int)course_summary::live($scan)['flow']) :
                status::overall_label((int)summary::live($scan)['overall']);
            $opts .= html_writer::tag('option', s(userdate(
                $scan->timestarted,
                get_string('strftimedatetimeshort', 'langconfig')
            ) . ' – ' . $label), $attrs);
        }
        $out .= html_writer::div(
            html_writer::tag('label', $this->str('scan_select'), ['for' => $prefix . 'scan', 'class' => 'fw-bold']) .
            html_writer::tag('select', $opts, ['name' => 'scanid', 'id' => $prefix . 'scan', 'class' => 'form-select']),
            'mb-3'
        );

        $types = '';
        foreach (report::TYPES as $i => $type) {
            $rid = $prefix . 'type-' . $type;
            $radio = ['type' => 'radio', 'name' => 'type', 'value' => $type, 'id' => $rid, 'class' => 'form-check-input'];
            if ($i === 0) {
                $radio['checked'] = 'checked';
            }
            $types .= html_writer::div(html_writer::empty_tag('input', $radio) .
                html_writer::tag(
                    'label',
                    html_writer::tag('strong', $this->str('type_' . $type)) . ' – ' .
                    html_writer::span($this->str(($kind === 'course' ? 'ctype_' : 'type_') . $type . '_desc'), 'text-muted'),
                    ['for' => $rid, 'class' => 'form-check-label']
                ), 'form-check mb-1');
        }
        $out .= html_writer::tag('fieldset', html_writer::tag(
            'legend',
            $this->str('reporttype'),
            ['class' => 'font-weight-bold fw-bold h6']
        ) . $types, ['class' => 'mb-3']);

        $fopts = '';
        foreach (array_keys(exporter::FORMATS) as $format) {
            $fopts .= html_writer::tag('option', $this->str('format_' . $format), ['value' => $format]);
        }
        $out .= html_writer::div(
            html_writer::tag('label', $this->str('format'), ['for' => $prefix . 'format', 'class' => 'font-weight-bold fw-bold']) .
            html_writer::tag('select', $fopts, ['name' => 'format', 'id' => $prefix . 'format', 'class' => 'form-select']),
            'mb-3'
        );
        $options = $kind === 'course' ? ['visibleonly'] : ['addonsonly', 'activeonly'];
        foreach ($options as $opt) {
            $cb = ['type' => 'checkbox', 'name' => $opt, 'value' => 1, 'id' => $prefix . $opt, 'class' => 'form-check-input'];
            $out .= html_writer::div(
                html_writer::empty_tag('input', $cb) .
                html_writer::tag('label', $this->str('opt_' . $opt), ['for' => $prefix . $opt, 'class' => 'form-check-label']),
                'form-check'
            );
        }
        $out .= html_writer::tag('p', $this->str('export_hint'), ['class' => 'small text-muted mt-2']);
        $out .= html_writer::div(
            $this->output->pix_icon('i/info', '') . ' ' . html_writer::tag('strong', $this->str('export_background_title')) .
                ' ' . $this->str('export_background_desc', export_job::DAYS),
            'alert alert-info mt-3 mb-2',
            ['role' => 'note']
        );
        $out .= html_writer::tag(
            'button',
            $this->output->pix_icon('t/right', '') . ' ' . $this->str('export_create'),
            ['type' => 'submit', 'class' => 'btn btn-primary mt-2']
        );
        $out .= html_writer::end_tag('form');
        $out .= html_writer::end_div() . html_writer::end_div();
        return $out;
    }

    /**
     * Export buttons for a single item.
     *
     * @param string $kind
     * @param int $scanid
     * @param int $resultid
     * @return string
     */
    protected function export_buttons(string $kind, int $scanid, int $resultid): string {
        $buttons = '';
        foreach (['pdf', 'docx', 'odt', 'html', 'md', 'json'] as $format) {
            $buttons .= html_writer::link(new moodle_url('/local/privacyscanner/export.php', [
                'kind' => $kind,
                'scanid' => $scanid,
                'resultid' => $resultid,
                'format' => $format,
                'type' => 'detailed',
                'sesskey' => sesskey(),
            ]), strtoupper($format), ['class' => 'btn btn-sm btn-outline-secondary mr-1 me-1 mb-1']);
        }
        return html_writer::div(html_writer::span($this->str('exportcomponent') . ': ', 'small text-muted mr-1 me-1') .
            $buttons, 'mb-3');
    }

    /** @var string[] Sub-tabs of the component page. */
    public const COMPONENTVIEWS = ['overview', 'findings', 'history', 'deep'];

    /** @var string[] Sub-tabs of the course page. */
    public const COURSEVIEWS = ['overview', 'findings', 'history'];

    /**
     * Split report blocks into the overview (key data, recommendations) and the findings (findings and technical
     * details).
     *
     * @param array $blocks
     * @return array ['overview' => array, 'findings' => array]
     */
    protected function partition_blocks(array $blocks): array {
        $tofindings = [$this->str('findings'), $this->str('privacyapi'), $this->str('dbtables'), $this->str('domains'),
            $this->str('config_checkedtitle'), $this->str('cdomains')];
        $parts = ['overview' => [], 'findings' => []];
        $section = 'overview';
        foreach ($blocks as $block) {
            if ($block['type'] === 'h3') {
                if (in_array($block['text'], $tofindings, true)) {
                    $section = 'findings';
                } else if ($block['text'] === $this->str('recommendations')) {
                    $section = 'overview';
                }
            }
            $parts[$section][] = $block;
        }
        return $parts;
    }

    /**
     * Detail page frame: main tabs, heading, sub-tabs and content.
     *
     * @param string $maintab Active main tab.
     * @param string $heading HTML of the heading.
     * @param moodle_url $baseurl Page URL without view.
     * @param string[] $views Sub-tab keys.
     * @param string $current Active sub-tab.
     * @param string $content HTML of the active sub-tab.
     * @param array $badges Optional badge texts per sub-tab (e.g. number of findings).
     * @return string
     */
    protected function detail_frame(
        string $maintab,
        string $heading,
        moodle_url $baseurl,
        array $views,
        string $current,
        string $content,
        array $badges = []
    ): string {
        $out = $this->tabs($maintab);
        $out .= $this->output->heading($heading, 3, 'mt-2');
        $tabs = [];
        foreach ($views as $view) {
            $text = $this->str('view_' . $view);
            if (isset($badges[$view]) && $badges[$view] !== '') {
                $text .= ' ' . html_writer::span(s($badges[$view]), 'badge bg-secondary badge-secondary');
            }
            $tabs[] = new \tabobject($view, new moodle_url($baseurl, ['view' => $view]), $text);
        }
        $out .= html_writer::div($this->output->tabtree($tabs, $current), 'local-privacyscanner-subtabs');
        $out .= html_writer::div($content, 'local-privacyscanner-detailview');
        $out .= $this->disclaimer();
        return $out;
    }

    /**
     * Detailed report page for one component, structured in sub-tabs.
     *
     * @param report $report Report with exactly one result.
     * @param array $history Results of this component in earlier scans.
     * @param string $view overview|findings|history|deep
     * @return string
     */
    public function component_page(report $report, array $history, string $view = 'overview'): string {
        $rec = $report->results[0];
        $views = self::COMPONENTVIEWS;
        if ($rec->source === 'config') {
            $views = array_values(array_diff($views, ['deep']));
        }
        if (!in_array($view, $views, true)) {
            $view = 'overview';
        }
        $blocks = $report->component_blocks($rec, true, false);
        array_shift($blocks);
        $parts = $this->partition_blocks($blocks);
        $this->overrides_js();

        switch ($view) {
            case 'findings':
                $content = html_writer::div(
                    exporter::blocks_html($parts['findings'], 'web'),
                    'local-privacyscanner-componentreport'
                );
                break;
            case 'history':
                $content = $this->component_history($history, (int)$rec->id);
                break;
            case 'deep':
                $content = $this->deepscan_section($rec);
                break;
            default:
                $content = $this->export_buttons('system', (int)$rec->scanid, (int)$rec->id);
                $content .= html_writer::div(
                    exporter::blocks_html($parts['overview'], 'web'),
                    'local-privacyscanner-componentreport'
                );
                $content .= html_writer::link(
                    new moodle_url('/local/privacyscanner/component.php', ['id' => $rec->id, 'view' => 'findings']),
                    $this->str('view_findings_link', (int)$rec->findingscount),
                    ['class' => 'btn btn-secondary mt-2']
                );
        }
        $heading = s($rec->displayname) . ' ' . html_writer::span(s($rec->component), 'small text-muted');
        return $this->detail_frame(
            'system',
            $heading,
            new moodle_url('/local/privacyscanner/component.php', ['id' => $rec->id]),
            $views,
            $view,
            $content,
            ['findings' => (string)(int)$rec->findingscount, 'history' => (string)count($history)]
        );
    }

    /**
     * History of a component over the stored scans.
     *
     * @param array $history
     * @param int $currentid
     * @return string
     */
    protected function component_history(array $history, int $currentid): string {
        if (!$history) {
            return $this->output->notification($this->str('history_none'), \core\output\notification::NOTIFY_INFO, false);
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table table-sm';
        $table->head = [$this->str('scandate'), $this->str('col_version'), $this->str('col_score'), $this->str('col_privacy'),
            $this->str('col_flow'), $this->str('col_findings')];
        foreach ($history as $h) {
            $date = userdate($h->timestarted, get_string('strftimedatetimeshort', 'langconfig'));
            $table->data[] = [
                $h->id == $currentid ? html_writer::tag('strong', s($date) . ' (' . $this->str('history_shown') . ')') :
                    html_writer::link(new moodle_url('/local/privacyscanner/component.php', ['id' => $h->id]), $date),
                s((string)$h->pluginrelease) . ' (' . s((string)$h->versiondisk) . ')',
                score::badge((int)$h->score),
                status::badge('privacy', (int)$h->privacystatus),
                status::badge('flow', (int)$h->flowstatus),
                (int)$h->findingscount,
            ];
        }
        return html_writer::tag('p', $this->str('history_intro'), ['class' => 'text-muted']) . html_writer::table($table);
    }

    /**
     * Deep scan section of the component page (PRO).
     *
     * @param \stdClass $rec Result record of the component.
     * @return string
     */
    public function deepscan_section(\stdClass $rec): string {
        global $DB;
        $pro = license::has_pro();
        $out = $this->output->heading($this->str('deep_title') . ' ' .
            html_writer::span(
                $this->str('pro'),
                'badge bg-primary badge-primary align-middle'
            ), 3, 'mt-2', 'local-privacyscanner-deepscan');
        $out .= html_writer::div($this->str('deep_intro'), 'mb-3');
        if ($pro) {
            // Warning and explicit acceptance of the remaining risks before every deep scan.
            $warning = new \core\output\notification(
                html_writer::tag('strong', $this->str('deep_warning_title')) . ' ' . $this->str('deep_warning'),
                \core\output\notification::NOTIFY_WARNING
            );
            $warning->set_show_closebutton(false);
            $form = $this->output->render($warning);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $rec->id]);
            $check = html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'acceptrisk', 'value' => 1,
                'id' => 'local-privacyscanner-acceptrisk', 'class' => 'form-check-input', 'required' => 'required']);
            $check .= html_writer::label(
                $this->str('deep_acceptrisk'),
                'local-privacyscanner-acceptrisk',
                false,
                ['class' => 'form-check-label']
            );
            $form .= html_writer::div($check, 'form-check mb-2');
            $form .= html_writer::tag('button', $this->str('deep_start'), ['type' => 'submit',
                'class' => 'btn btn-primary', 'id' => 'local-privacyscanner-deepstart']);
            $form .= html_writer::span($this->str('deep_duration'), 'text-muted small ms-2 ml-2');
            $out .= html_writer::tag('form', $form, ['method' => 'post',
                'action' => (new moodle_url('/local/privacyscanner/deepscan.php'))->out(false), 'class' => 'mb-3',
                'onsubmit' => "this.querySelector('button').disabled = true;"]);
        } else {
            $out .= $this->output->notification($this->str('deep_pro'), \core\output\notification::NOTIFY_INFO, false);
            $out .= html_writer::link(
                new moodle_url('/local/privacyscanner/index.php', ['tab' => 'course']),
                $this->str('pro_more'),
                ['class' => 'btn btn-outline-primary mb-3']
            );
        }
        $records = $DB->get_records(
            'local_privacyscanner_deep',
            ['component' => $rec->component],
            'id DESC',
            'id, timestarted, timefinished, userid, status, findingscount',
            0,
            deepscan::KEEP
        );
        if (!$records) {
            return html_writer::div($out, 'local-privacyscanner-deep');
        }
        $selected = optional_param('deepid', 0, PARAM_INT);
        $current = isset($records[$selected]) ? $selected : array_key_first($records);
        $deep = $DB->get_record('local_privacyscanner_deep', ['id' => $current]);
        $out .= html_writer::div(exporter::blocks_html(deep_report::blocks($deep), 'web'), 'local-privacyscanner-componentreport');
        if (count($records) > 1) {
            $links = [];
            foreach ($records as $r) {
                $label = userdate($r->timestarted, get_string('strftimedatetimeshort', 'langconfig')) . ' (' .
                    $r->findingscount . ')';
                $links[] = $r->id == $current ? html_writer::tag('strong', s($label)) : html_writer::link(
                    new moodle_url('/local/privacyscanner/component.php', ['id' => $rec->id, 'view' => 'deep', 'deepid' => $r->id]),
                    s($label)
                );
            }
            $out .= html_writer::div($this->str('deep_previous') . ': ' . implode(' · ', $links), 'small text-muted');
        }
        return html_writer::div($out, 'local-privacyscanner-deep');
    }

    /**
     * Detailed report page for one course, structured in sub-tabs.
     *
     * @param course_report $report
     * @param array $history
     * @param string $view overview|findings|history
     * @return string
     */
    public function course_detail_page(course_report $report, array $history, string $view = 'overview'): string {
        $rec = $report->results[0];
        if (!in_array($view, self::COURSEVIEWS, true)) {
            $view = 'overview';
        }
        $blocks = $report->course_blocks($rec, true);
        array_shift($blocks);
        $parts = $this->partition_blocks($blocks);
        $this->overrides_js();
        switch ($view) {
            case 'findings':
                $content = html_writer::div(
                    exporter::blocks_html($parts['findings'], 'web'),
                    'local-privacyscanner-componentreport'
                );
                break;
            case 'history':
                if (!$history) {
                    $content = $this->output->notification(
                        $this->str('history_none'),
                        \core\output\notification::NOTIFY_INFO,
                        false
                    );
                    break;
                }
                $table = new \html_table();
                $table->attributes['class'] = 'generaltable table table-sm';
                $table->head = [$this->str('scandate'), $this->str('col_score'), $this->str('col_flow'), $this->str('col_domains'),
                    $this->str('col_findings')];
                foreach ($history as $h) {
                    $date = userdate($h->timestarted, get_string('strftimedatetimeshort', 'langconfig'));
                    $table->data[] = [
                        $h->id == $rec->id ? html_writer::tag('strong', s($date) . ' (' . $this->str('history_shown') . ')') :
                            html_writer::link(new moodle_url('/local/privacyscanner/course.php', ['id' => $h->id]), $date),
                        score::badge((int)$h->score),
                        html_writer::span(
                            s($this->str('cstatus_' . (int)$h->flowstatus)),
                            'local-privacyscanner-badge local-privacyscanner-status-' . (int)$h->flowstatus
                        ),
                        (int)$h->domaincount,
                        (int)$h->findingscount,
                    ];
                }
                $content = html_writer::table($table);
                break;
            default:
                $content = $this->export_buttons('course', (int)$rec->scanid, (int)$rec->id);
                $content .= html_writer::div(
                    exporter::blocks_html($parts['overview'], 'web'),
                    'local-privacyscanner-componentreport'
                );
                $content .= html_writer::link(
                    new moodle_url('/local/privacyscanner/course.php', ['id' => $rec->id, 'view' => 'findings']),
                    $this->str('view_findings_link', (int)$rec->findingscount),
                    ['class' => 'btn btn-secondary mt-2']
                );
        }
        $heading = html_writer::link(new moodle_url('/course/view.php', ['id' => $rec->courseid]), format_string($rec->fullname)) .
            ' ' . html_writer::span(s($rec->shortname), 'small text-muted');
        return $this->detail_frame(
            'course',
            $heading,
            new moodle_url('/local/privacyscanner/course.php', ['id' => $rec->id]),
            self::COURSEVIEWS,
            $view,
            $content,
            ['findings' => (string)(int)$rec->findingscount,
            'history' => (string)count($history)]
        );
    }
}
