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
 * Risk weight (0–1) of a single finding.
 *
 * External addresses (system scan) and references in course content:
 *     risk = recipient factor (who receives data?) × usage factor (how is the address used?)
 * All other findings have a fixed risk value per kind of finding.
 *
 * The traffic light of an address finding follows from its risk (red from 0.5, orange from 0.1). For all findings
 * the risk always lies in the range of its traffic light colour (green below 0.1, orange 0.1–0.49, red 0.5–1),
 * e.g. after the downgrade of findings of standard plugins.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class risk {
    /** @var float Risk from which an address finding is red. */
    public const CRIT = 0.5;

    /** @var float Risk from which an address finding is orange. */
    public const WARN = 0.1;

    /** @var float[] Recipient factor per domain category. */
    public const RECIPIENT = [
        'tracking' => 1.0,
        'ads' => 1.0,
        'customcritical' => 1.0,
        'security' => 1.0,
        'social' => 0.9,
        'ai' => 0.9,
        'avatar' => 0.8,
        'captcha' => 0.8,
        'plagiarism' => 0.7,
        'translation' => 0.7,
        'monitoring' => 0.7,
        'video' => 0.7,
        'cloud' => 0.6,
        'conferencing' => 0.6,
        'unknown' => 0.6,
        'payment' => 0.5,
        'maps' => 0.5,
        'custommoderate' => 0.5,
        'fonts' => 0.4,
        'sociallink' => 0.3,
        'cdn' => 0.2,
        'moodleservice' => 0.1,
        'allowed' => 0.0,
    ];

    /** @var float[] Usage factor: how an address is used. */
    public const USAGE = [
        'personal' => 1.0,
        'send' => 0.9,
        'script' => 0.8,
        'server' => 0.45,
        'request' => 0.6,
        'embed' => 0.5,
        'unknown' => 0.5,
        'reference' => 0.3,
        'link' => 0.05,
    ];

    /** @var float[] Fixed risk of findings that are not about a single address. */
    public const FIXED = [
        // Access: who can see personal data (roles, guest access, enrolment, visibility).
        'access_guest_admin' => 1.0,
        'access_guest_caps' => 0.9,
        'access_override_caps' => 0.9,
        'access_user_caps' => 0.8,
        'access_frontpage_caps' => 0.8,
        'access_guest_public' => 0.7,
        'access_guest_registered' => 0.4,
        'access_user_personal' => 0.4,
        'access_profiles_public' => 0.35,
        'access_self_public' => 0.3,
        'access_tokens' => 0.2,
        'access_guest_password' => 0.2,
        'access_opentogoogle' => 0.15,
        'access_selfregistration' => 0.15,
        'access_self_registered' => 0.15,
        'access_autologinguests' => 0.15,
        // Code that hides or reveals itself.
        'p_risk_obfuscation' => 0.6,
        'p_html_recaptcha' => 0.6,
        'p_js_beacon' => 0.5,
        'p_risk_fingerprint' => 0.45,
        'external_declared' => 0.3,
        'settings_external' => 0.2,
        'p_risk_eval' => 0.15,
        'p_risk_exec' => 0.15,
        'p_risk_cookie' => 0.15,
        'p_outgoing' => 0.15,
        'legacy_polyfill' => 0.1,
        'scan_error' => 0.1,
        // Documentation in the Privacy API: never red, always lighter than actual transfers.
        'noprovider_personal' => 0.3,
        'undeclared_transfer' => 0.25,
        'nullprovider_conflict' => 0.25,
        'nouserdataprovider' => 0.2,
        'undeclared_transfer_meta' => 0.15,
        'provider_incomplete' => 0.15,
        'undeclared_tables' => 0.15,
        'metadata_error' => 0.1,
        'noprovider' => 0.1,
    ];

    /** @var string[] Findings about the documentation in the Privacy API: at most orange. */
    public const DOCUMENTATION = ['noprovider_personal', 'undeclared_transfer', 'nullprovider_conflict', 'nouserdataprovider',
        'undeclared_transfer_meta', 'provider_incomplete', 'undeclared_tables', 'metadata_error', 'noprovider'];

    /** @var string[] Usage of deep scan findings without own usage (finding code => usage). */
    public const DEEPUSAGE = [
        'deep_config' => 'request',
        'deep_decoded' => 'reference',
    ];

    /** @var string[] Usage of references found in course content (finding code => usage). */
    public const COURSEUSAGE = [
        'ref_script' => 'script',
        'ref_form' => 'send',
        'ref_embed' => 'embed',
        'ref_resource' => 'embed',
        'ref_autoembed' => 'embed',
        'ref_consent' => 'link',
        'ref_link' => 'link',
    ];

    /** @var float Factor for the privacy-friendly mode of video platforms (youtube-nocookie.com, dnt=1). */
    public const PRIVACYMODE = 0.5;

    /**
     * Recipients whose purpose is the content itself (AI, tracking, ads …): a request of the server counts like sending.
     */
    public const CONTENTRECIPIENTS = ['ai', 'tracking', 'ads', 'social', 'security', 'customcritical'];

    /**
     * Is a finding an address finding (risk = recipient × usage)?
     *
     * @param array $f
     * @return bool
     */
    public static function is_address(array $f): bool {
        return strpos($f['c'], 'domain_') === 0 || strpos($f['c'], 'ref_') === 0 ||
            ((strpos($f['c'], 'deep_') === 0 || strpos($f['c'], 'config_') === 0) && isset($f['p']['cat']));
    }

    /**
     * Recipient factor of a domain category.
     *
     * @param string $cat
     * @return float
     */
    public static function recipient(string $cat): float {
        return self::RECIPIENT[$cat] ?? self::RECIPIENT['unknown'];
    }

    /**
     * Usage factor.
     *
     * @param string $use
     * @return float
     */
    public static function usage(string $use, string $cat = ''): float {
        if ($use === 'server' && in_array($cat, self::CONTENTRECIPIENTS, true)) {
            $use = 'send';
        }
        return self::USAGE[$use] ?? self::USAGE['unknown'];
    }

    /**
     * Unrounded risk before it is limited to the range of the traffic light, with its parts.
     *
     * @param array $f Finding.
     * @return array ['raw' => float, 'cat' => ?string, 'use' => ?string] – cat/use only for address-based findings.
     */
    public static function parts(array $f): array {
        $code = $f['c'];
        $p = is_array($f['p'] ?? null) ? $f['p'] : [];
        $sev = (int)($f['s'] ?? 0);
        if (self::is_address($f)) {
            $cat = (string)($p['cat'] ?? 'unknown');
            $use = (string)($p['use'] ?? (self::COURSEUSAGE[$code] ?? (self::DEEPUSAGE[$code] ?? 'unknown')));
            $mode = ($p['mode'] ?? '') === 'privacy' ? self::PRIVACYMODE : 1.0;
            if ($use === 'server' && in_array($cat, self::CONTENTRECIPIENTS, true)) {
                $use = 'send';
            }
            return ['raw' => self::recipient($cat) * self::usage($use) * $mode, 'cat' => $cat, 'use' => $use];
        }
        switch ($code) {
            case 'lti':
            case 'lti_personal':
                // An LTI launch always sends a user ID and roles, optionally name and e-mail address.
                $use = $code === 'lti_personal' ? 'personal' : 'send';
                $cat = (string)($p['cat'] ?? 'unknown');
                return ['raw' => self::recipient($cat) * self::usage($use), 'cat' => $cat, 'use' => $use];
            case 'bigbluebutton':
                return ['raw' => self::recipient('conferencing') * self::usage('personal'), 'cat' => 'conferencing',
                    'use' => 'personal'];
            case 'enrol_payment':
                return ['raw' => self::recipient('payment') * self::usage('personal'), 'cat' => 'payment', 'use' => 'personal'];
            case 'sdk':
            case 'known_service':
                return ['raw' => $sev >= status::CRIT ? 0.8 : 0.3, 'cat' => null, 'use' => null];
        }
        if (isset(self::FIXED[$code])) {
            return ['raw' => self::FIXED[$code], 'cat' => null, 'use' => null];
        }
        if (preg_match('/^p_(http_|js_|html_|css_)/', $code)) {
            // Older scans: single patterns for outgoing connections, like p_outgoing.
            return ['raw' => self::FIXED['p_outgoing'], 'cat' => null, 'use' => null];
        }
        // Other findings (e.g. use of an activity with external data flows): by traffic light.
        return ['raw' => $sev >= status::CRIT ? 0.6 : ($sev > 0 ? 0.3 : 0.0), 'cat' => null, 'use' => null];
    }

    /**
     * Range of the risk for a traffic light colour.
     *
     * @param int $sev
     * @return float[] [min, max]
     */
    public static function band(int $sev): array {
        if ($sev >= status::CRIT) {
            return [self::CRIT, 1.0];
        }
        if ($sev === status::WARN) {
            return [self::WARN, round(self::CRIT - 0.01, 2)];
        }
        return [0.0, round(self::WARN - 0.01, 2)];
    }

    /**
     * Risk weight of a finding (0–1, two decimals), limited to the range of its traffic light.
     *
     * @param array $f
     * @return float
     */
    public static function weight(array $f): float {
        [$min, $max] = self::band(self::severity($f));
        return round(max($min, min($max, self::parts($f)['raw'])), 2);
    }

    /**
     * Effective traffic light of a finding: documentation findings are at most orange.
     *
     * @param array $f
     * @return int
     */
    public static function severity(array $f): int {
        $sev = (int)($f['s'] ?? 0);
        return in_array($f['c'] ?? '', self::DOCUMENTATION, true) ? min($sev, status::WARN) : $sev;
    }

    /**
     * Traffic light of an address finding from its risk.
     *
     * @param float $risk
     * @param bool $standard Standard plugin or core: one level lower (reviewed and documented by Moodle HQ).
     * @return int
     */
    public static function status(float $risk, bool $standard = false): int {
        $risk = round($risk, 2);
        $sev = $risk >= self::CRIT ? status::CRIT : ($risk >= self::WARN ? status::WARN : status::OK);
        return $standard ? max(status::OK, $sev - 1) : $sev;
    }

    /**
     * Does a finding count for the rating (not information, not inactive, not green)?
     *
     * @param array $f
     * @return bool
     */
    public static function counts(array $f): bool {
        return ($f['a'] ?? '') !== 'info' && empty($f['x']) && (int)($f['s'] ?? 0) > 0;
    }

    /**
     * Risk load: sum of the risk weights of all counting findings.
     *
     * @param array $findings
     * @param callable|null $skip function(array $finding): bool – e.g. manually accepted findings.
     * @return float
     */
    public static function load(array $findings, ?callable $skip = null): float {
        $sum = 0.0;
        foreach ($findings as $f) {
            if (self::counts($f) && !($skip && $skip($f))) {
                $sum += self::weight($f);
            }
        }
        return round($sum, 2);
    }

    /**
     * Number of counting findings.
     *
     * @param array $findings
     * @param callable|null $skip
     * @return int
     */
    public static function count(array $findings, ?callable $skip = null): int {
        $n = 0;
        foreach ($findings as $f) {
            if (self::counts($f) && !($skip && $skip($f))) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Format a risk value for display.
     *
     * @param float $value
     * @return string
     */
    public static function format(float $value): string {
        return format_float($value, 2);
    }

    /**
     * Display name of a domain category.
     *
     * @param string $cat
     * @return string
     */
    public static function category_name(string $cat): string {
        return get_string_manager()->string_exists('cat_' . $cat, 'local_privacyscanner') ?
            get_string('cat_' . $cat, 'local_privacyscanner') : $cat;
    }

    /**
     * Human readable explanation of the risk weight of a finding.
     *
     * @param array $f
     * @return string
     */
    public static function explain(array $f): string {
        $parts = self::parts($f);
        $weight = self::weight($f);
        if ($parts['cat'] !== null) {
            $text = get_string('risk_formula', 'local_privacyscanner', [
                'recipient' => self::category_name($parts['cat']),
                'rf' => self::format(self::recipient($parts['cat'])),
                'usage' => get_string('use_' . $parts['use'], 'local_privacyscanner'),
                'uf' => self::format(self::usage($parts['use'])),
                'raw' => self::format(round($parts['raw'], 2)),
            ]);
        } else {
            $text = get_string('risk_fixed', 'local_privacyscanner', self::format(round($parts['raw'], 2)));
        }
        if (abs(round($parts['raw'], 2) - $weight) >= 0.005) {
            $text .= ' ' . get_string('risk_limited', 'local_privacyscanner', [
                'value' => self::format($weight),
                'status' => status::label('privacy', (int)($f['s'] ?? 0)),
            ]);
        }
        return $text;
    }
}
