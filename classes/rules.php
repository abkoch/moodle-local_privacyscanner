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
 * Rule base for the heuristic scan: domain classification, code patterns, known services.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rules {
    /** @var int Domain is ignored (documentation, XML namespaces, licences, ...). */
    public const IGNORE = -1;

    /** @var array|null Cached domain map. */
    private static $domainmap = null;

    /**
     * Built-in domain classification: category => [level, domains].
     *
     * @return array
     */
    public static function domain_catalogue(): array {
        return [
            'ignore' => [self::IGNORE, [
                'moodle.org', 'moodledev.io', 'moodle.com', 'w3.org', 'gnu.org', 'php.net', 'opensource.org',
                'apache.org', 'mozilla.org', 'github.com', 'example.com', 'example.org', 'example.net',
                'localhost', 'xmlsoap.org', 'purl.org', 'xmlns.com', 'openxmlformats.org', 'schemas.microsoft.com',
                'learn.microsoft.com', 'docs.microsoft.com', 'msdn.microsoft.com', 'ns.adobe.com', 'json-schema.org',
                'ietf.org', 'rfc-editor.org', 'wikipedia.org', 'creativecommons.org', 'semver.org', 'stackoverflow.com',
                'jquery.com', 'jqueryui.com', 'getbootstrap.com', 'fontawesome.io', 'phpunit.de', 'imsglobal.org',
                'schema.org', 'ogp.me', 'json.org', 'unicode.org', 'iana.org', 'ecma-international.org', 'whatwg.org',
                'caniuse.com', 'npmjs.com', 'packagist.org', 'sourceforge.net', 'yourdomain.com', 'yoursite.com',
                'mysite.com', 'domain.com', 'yourmoodle.com', 'mymoodle.com', 'test.com', 'opengraphprotocol.org',
                'xml.org', 'oasis-open.org', 'openid.net', 'oauth.net', 'jwt.io', 'tools.ietf.org', 'datatracker.ietf.org',
                'spdx.org', 'mit-license.org', 'eslint.org', 'babeljs.io', 'nodejs.org', 'yuilibrary.com',
                'requirejs.org', 'mustache.github.io', 'handlebarsjs.com', 'tinymce.com', 'php-fig.org',
                'symfony.com', 'twig.symfony.com', 'docs.aws.amazon.com', 'developers.google.com', 'support.google.com',
                'en.wikipedia.org', 'eur-lex.europa.eu', 'europa.eu', 'gdpr-info.eu', 'dsgvo-gesetz.de',
            ]],
            'tracking' => [status::CRIT, [
                'google-analytics.com', 'googletagmanager.com', 'analytics.google.com', 'hotjar.com', 'hotjar.io',
                'mixpanel.com', 'segment.com', 'segment.io', 'amplitude.com', 'fullstory.com', 'clarity.ms',
                'mouseflow.com', 'yandex.ru', 'mc.yandex.ru', 'newrelic.com', 'nr-data.net', 'smartlook.com',
                'heap.io', 'heapanalytics.com', 'pendo.io', 'quantserve.com', 'scorecardresearch.com',
                'statcounter.com', 'crazyegg.com', 'luckyorange.com', 'matomo.cloud', 'inspectlet.com',
                'logrocket.com', 'logrocket.io', 'posthog.com', 'kissmetrics.com', 'chartbeat.com',
            ]],
            'ads' => [status::CRIT, [
                'doubleclick.net', 'googlesyndication.com', 'googleadservices.com', 'adnxs.com', 'criteo.com',
                'taboola.com', 'outbrain.com', 'ads-twitter.com', 'ads.linkedin.com', 'bat.bing.com', 'adsrvr.org',
                'amazon-adsystem.com', 'rubiconproject.com', 'pubmatic.com',
            ]],
            'social' => [status::CRIT, [
                'facebook.net', 'connect.facebook.net', 'fbcdn.net', 'platform.twitter.com', 'platform.linkedin.com',
                'licdn.com', 'addthis.com', 'sharethis.com', 'disqus.com', 'analytics.tiktok.com', 'snap.licdn.com',
            ]],
            'sociallink' => [status::WARN, [
                'facebook.com', 'instagram.com', 'twitter.com', 'x.com', 'linkedin.com', 'tiktok.com', 'pinterest.com',
                'snapchat.com', 'xing.com', 'mastodon.social', 'bsky.app', 'whatsapp.com', 'telegram.org', 't.me',
            ]],
            'ai' => [status::CRIT, [
                'openai.com', 'anthropic.com', 'openai.azure.com', 'cognitiveservices.azure.com',
                'generativelanguage.googleapis.com', 'aiplatform.googleapis.com', 'mistral.ai', 'cohere.ai',
                'cohere.com', 'huggingface.co', 'replicate.com', 'perplexity.ai', 'groq.com', 'deepseek.com', 'x.ai',
                'together.xyz', 'together.ai', 'openrouter.ai', 'fireworks.ai', 'claude.ai', 'gemini.google.com',
                'bedrock-runtime.amazonaws.com',
            ]],
            'fonts' => [status::CRIT, ['fonts.googleapis.com', 'fonts.gstatic.com']],
            'captcha' => [status::CRIT, ['recaptcha.net', 'hcaptcha.com']],
            'avatar' => [status::CRIT, ['gravatar.com', 'secure.gravatar.com']],
            'maps' => [status::CRIT, ['maps.googleapis.com', 'maps.google.com', 'maps.gstatic.com']],
            'security' => [status::CRIT, ['polyfill.io', 'cdn.polyfill.io', 'bootcss.com', 'staticfile.org']],
            'cdn' => [status::WARN, [
                'cdnjs.cloudflare.com', 'cdn.jsdelivr.net', 'jsdelivr.net', 'unpkg.com', 'code.jquery.com',
                'ajax.googleapis.com', 'bootstrapcdn.com', 'cdn.datatables.net', 'use.fontawesome.com',
                'kit.fontawesome.com', 'cloudflare.com', 'gstatic.com', 'cdn.tiny.cloud', 'tiny.cloud',
                'mathjax.org', 'cdn.mathjax.org', 'fastly.net', 'akamaihd.net', 'cdn.skypack.dev', 'esm.sh',
            ]],
            'video' => [status::WARN, [
                'youtube.com', 'youtu.be', 'youtube-nocookie.com', 'ytimg.com', 'vimeo.com', 'vimeocdn.com',
                'dailymotion.com', 'wistia.com', 'wistia.net', 'kaltura.com', 'brightcove.net', 'twitch.tv',
                'soundcloud.com', 'spotify.com',
            ]],
            'cloud' => [status::WARN, [
                'googleapis.com', 'googleusercontent.com', 'google.com', 'microsoft.com', 'microsoftonline.com',
                'live.com', 'office.com', 'office365.com', 'sharepoint.com', 'onedrive.com', 'graph.microsoft.com',
                'dropbox.com', 'dropboxapi.com', 'box.com', 'amazonaws.com', 'cloudfront.net', 'azure.com',
                'windows.net', 'apple.com', 'icloud.com', 'api.github.com', 'raw.githubusercontent.com',
                'githubusercontent.com', 'gitlab.com', 'slack.com', 'hooks.slack.com', 'discord.com',
                'firebaseio.com', 'firebase.google.com', 'fcm.googleapis.com', 'twilio.com', 'sendgrid.net',
                'sendgrid.com', 'mailgun.net', 'mailchimp.com', 'brevo.com', 'sendinblue.com', 'flickr.com',
                'wikimedia.org', 'pixabay.com', 'unsplash.com',
            ]],
            'conferencing' => [status::WARN, [
                'zoom.us', 'zoom.com', 'webex.com', 'teams.microsoft.com', 'gotomeeting.com', 'goto.com',
                'bigbluebutton.org', 'blindsidenetworks.com', 'meet.jit.si', 'whereby.com', 'adobeconnect.com',
            ]],
            'payment' => [status::WARN, [
                'paypal.com', 'paypalobjects.com', 'stripe.com', 'stripe.network', 'braintreegateway.com',
                'mollie.com', 'klarna.com', 'adyen.com', 'square.com', 'razorpay.com',
            ]],
            'plagiarism' => [status::WARN, [
                'turnitin.com', 'turnitinuk.com', 'ouriginal.com', 'urkund.com', 'plagscan.com', 'vericite.com',
                'copyleaks.com', 'compilatio.net', 'unicheck.com',
            ]],
            'translation' => [status::WARN, ['deepl.com', 'api.deepl.com', 'translate.googleapis.com']],
            'monitoring' => [status::WARN, ['sentry.io', 'bugsnag.com', 'rollbar.com', 'datadoghq.com']],
            'moodleservice' => [status::WARN, ['moodle.net', 'messages.moodle.net', 'download.moodle.org',
                'stats.moodle.org', 'h5p.org', 'h5p.com', 'api.h5p.org', 'brickfield.ie']],
        ];
    }

    /**
     * Get the domain lookup map (domain => [level, category]) including admin configuration.
     *
     * @return array
     */
    public static function domain_map(): array {
        global $CFG;
        if (self::$domainmap !== null) {
            return self::$domainmap;
        }
        $map = [];
        foreach (self::domain_catalogue() as $cat => [$level, $domains]) {
            foreach ($domains as $d) {
                $map[$d] = [$level, $cat];
            }
        }
        // Allowed domains (setting "ignoredomains"): data flows there are considered safe.
        foreach (self::config_lines('ignoredomains') as $d) {
            $map[$d] = [self::IGNORE, 'allowed'];
        }
        foreach (self::config_lines('criticaldomains') as $d) {
            $map[$d] = [status::CRIT, 'customcritical'];
        }
        foreach (self::config_lines('moderatedomains') as $d) {
            $map[$d] = [status::WARN, 'custommoderate'];
        }
        // Own site is never external.
        $host = parse_url($CFG->wwwroot, PHP_URL_HOST);
        if ($host) {
            $map[strtolower($host)] = [self::IGNORE, 'ignore'];
        }
        self::$domainmap = $map;
        return $map;
    }

    /**
     * Reset caches (unit tests / config change).
     */
    public static function reset_caches(): void {
        self::$domainmap = null;
    }

    /**
     * Read a textarea setting as a list of lower-case domains.
     *
     * @param string $name
     * @return string[]
     */
    public static function config_lines(string $name): array {
        $raw = (string)get_config('local_privacyscanner', $name);
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($raw)) as $line) {
            $line = trim($line, " \t.*/");
            $line = preg_replace('~^https?://~', '', $line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * Classify a domain. The most specific (longest) matching suffix wins.
     *
     * @param string $domain
     * @return array [level, category]; level self::IGNORE if ignored, null category 'unknown' if unknown.
     */
    public static function classify_domain(string $domain): array {
        $domain = strtolower(trim($domain, '.'));
        if (strpos($domain, 'www.') === 0) {
            $domain = substr($domain, 4);
        }
        // Regional endpoints of Google Vertex AI, e.g. europe-west3-aiplatform.googleapis.com.
        $domain = preg_replace('/^[a-z0-9-]+-aiplatform\.googleapis\.com$/', 'aiplatform.googleapis.com', $domain);
        $map = self::domain_map();
        $best = null;
        $bestlen = -1;
        foreach ($map as $d => $info) {
            if ($domain === $d || substr($domain, -strlen($d) - 1) === '.' . $d) {
                if (strlen($d) > $bestlen) {
                    $best = $info;
                    $bestlen = strlen($d);
                }
            }
        }
        return $best ?? [status::WARN, 'unknown'];
    }

    /**
     * Check if a captured host is plausible (not a file name or placeholder).
     *
     * @param string $host
     * @return bool
     */
    public static function plausible_host(string $host): bool {
        $host = strtolower($host);
        if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.([a-z]{2,24})$/', $host, $m)) {
            return false;
        }
        $badtld = ['php', 'js', 'css', 'html', 'htm', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'json', 'xml', 'txt',
            'mustache', 'min', 'map', 'scss', 'less', 'md', 'local', 'localhost', 'test', 'invalid', 'example',
            'lan', 'internal', 'dev', 'mp4', 'mp3', 'woff', 'ttf', 'zip', 'tpl', 'inc', 'ico', 'webp'];
        if (in_array($m[2], $badtld, true)) {
            return false;
        }
        // Placeholders like "{$a}.com" or "x.y" are filtered by the regex already.
        return true;
    }

    /**
     * Source code patterns.
     *
     * Each entry: code => [regex, level, scope (php|js|any), area (flow|privacy|personal|info)].
     *
     * @return array
     */
    public static function code_patterns(): array {
        return [
            // Outgoing connections.
            'http_moodlecurl' => ['/\bnew\s+\\\\?curl\s*\(/i', status::WARN, 'php', 'flow'],
            'http_curlext' => ['/\bcurl_(?:init|exec|multi_exec)\s*\(/i', status::WARN, 'php', 'flow'],
            'http_httpclient' => ['/\\\\?core\\\\http_client\b/', status::WARN, 'php', 'flow'],
            'http_download' => ['/\bdownload_file_content\s*\(/', status::WARN, 'php', 'flow'],
            'http_streams' => ['/\b(?:file_get_contents|fopen|readfile|get_headers|simplexml_load_file)\s*\(\s*[\'"]https?:/i',
                status::WARN, 'php', 'flow'],
            'http_socket' => ['/\b(?:fsockopen|stream_socket_client)\s*\(/i', status::WARN, 'php', 'flow'],
            'http_soap' => ['/\bnew\s+\\\\?SoapClient\s*\(/i', status::WARN, 'php', 'flow'],
            'http_guzzle' => ['/\bGuzzleHttp\\\\/', status::WARN, 'php', 'flow'],
            'http_oauth2' => ['/\\\\core\\\\oauth2\\\\client\b|\boauth2_client\b/', status::WARN, 'php', 'flow'],
            'http_extjs' => ['/->js\s*\(\s*(?:new\s+\\\\?moodle_url\s*\(\s*)?[\'"](?:https?:)?\/\//i', status::WARN, 'php', 'flow'],
            'js_fetch' => ['/\bfetch\s*\(\s*[\'"\x60](?:https?:)?\/\//', status::WARN, 'js', 'flow'],
            'js_xhr' => ['/\.open\s*\(\s*[\'"](?:GET|POST|PUT)[\'"]\s*,\s*[\'"\x60]https?:/i', status::WARN, 'js', 'flow'],
            'js_beacon' => ['/\bnavigator\.sendBeacon\s*\(\s*[\'"\x60](?:https?:)?\/\//', status::WARN, 'js', 'flow'],
            'js_websocket' => ['/\bnew\s+WebSocket\s*\(/', status::WARN, 'js', 'flow'],
            'html_script' => ['/<script[^>]+src\s*=\s*[\'"](?:https?:)?\/\//i', status::WARN, 'any', 'flow'],
            'html_iframe' => ['/<iframe[^>]+src\s*=\s*[\'"](?:https?:)?\/\//i', status::WARN, 'any', 'flow'],
            'html_recaptcha' => ['/google\.com\/recaptcha|recaptcha\/api\.js/i', status::CRIT, 'any', 'flow'],
            'css_import' => ['/@import\s+(?:url\()?\s*[\'"]?(?:https?:)?\/\//i', status::WARN, 'any', 'flow'],
            // Risky code.
            'risk_obfuscation' => ['/\b(?:eval|assert)\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|str_rot13|strrev)\s*\(/i',
                status::CRIT, 'php', 'privacy'],
            'risk_eval' => ['/(?<![\w>:$.])eval\s*\(/', status::WARN, 'any', 'privacy'],
            'risk_exec' => [
                '/(?<![\w>:$\\\\.])(?<!function )(?:shell_exec|exec|system|passthru|proc_open|popen)\s*\(/',
                status::WARN,
                'php',
                'privacy',
            ],
            'risk_cookie' => ['/\bsetcookie\s*\(|document\.cookie\s*=/', status::WARN, 'any', 'privacy'],
            'risk_fingerprint' => ['/\b(?:fingerprintjs|canvas\.toDataURL\s*\(\s*\)\s*;?\s*\/\/\s*fingerprint|' .
                'navigator\.(?:plugins|hardwareConcurrency|deviceMemory))\b/i', status::WARN, 'js', 'privacy'],
            // Processing of personal data (indicators).
            'personal_userfields' => ['/\$USER->(?:email|firstname|lastname|phone1|phone2|address|city|idnumber|username|lastip|' .
                'institution|department)\b/', status::OK, 'php', 'personal'],
            'personal_usertable' => ['/\{user\}|get_records?(?:_select|_sql|_list|_menu)?\s*\(\s*[\'"]user[\'"]|' .
                'get_complete_user_data\s*\(|\\\\?core_user::get_user(?:_by_\w+)?\s*\(/', status::OK, 'php', 'personal'],
            'personal_ip' => ['/\bgetremoteaddr\s*\(|\$_SERVER\s*\[\s*[\'"](?:REMOTE_ADDR|HTTP_X_FORWARDED_FOR)[\'"]/',
                status::OK, 'php', 'personal'],
            'info_mail' => ['/\bemail_to_user\s*\(|\bmail\s*\(\s*\$/', status::OK, 'php', 'info'],
        ];
    }

    /**
     * Personal-data-like field names in database tables.
     *
     * @return string regex
     */
    public static function personal_field_regex(): string {
        return '/^(?:.*userid.*|userto|userfrom|usermodified|.*authorid|teacherid|studentid|graderid|relateduserid|' .
            '.*email.*|ip|.*ipaddress|lastip|remoteip|firstname|lastname|fullname|username|phone\d*|mobile|address|' .
            'city|birth.*|dob|password|.*token|idnumber|gender|signature|.*_user)$/i';
    }

    /**
     * Third party SDKs (vendor directory names) indicating external services.
     *
     * @return array vendor/dir => level
     */
    public static function sdks(): array {
        return [
            'aws' => status::WARN, 'google' => status::WARN, 'googleapis' => status::WARN, 'guzzlehttp' => status::WARN,
            'microsoft' => status::WARN, 'openai-php' => status::CRIT, 'orhanerday' => status::CRIT,
            'stripe' => status::WARN, 'twilio' => status::WARN, 'facebook' => status::CRIT, 'kreait' => status::WARN,
            'firebase' => status::WARN, 'sentry' => status::WARN, 'mailchimp' => status::WARN, 'sendgrid' => status::WARN,
            'zoom' => status::WARN, 'dropbox' => status::WARN, 'anthropic-ai' => status::CRIT, 'gemini-api-php' => status::CRIT,
            'paypal' => status::WARN, 'mollie' => status::WARN, 'theodo-group' => status::CRIT, 'llphant' => status::CRIT,
        ];
    }

    /**
     * Knowledge base for known components with external data flows.
     * A language string 'kb_<component>' must exist.
     *
     * @return array component => level
     */
    public static function known_services(): array {
        return [
            'tool_mobile' => status::WARN,
            'message_airnotifier' => status::WARN,
            'core_hub' => status::WARN,
            'filter_mathjaxloader' => status::WARN,
            'media_youtube' => status::WARN,
            'media_vimeo' => status::WARN,
            'mod_lti' => status::WARN,
            'enrol_lti' => status::WARN,
            'mod_bigbluebuttonbn' => status::WARN,
            'aiprovider_openai' => status::CRIT,
            'aiprovider_azureai' => status::CRIT,
            'aiprovider_gemini' => status::CRIT,
            'aiprovider_ollama' => status::WARN,
            'aiprovider_awsbedrock' => status::CRIT,
            'repository_googledocs' => status::WARN,
            'repository_onedrive' => status::WARN,
            'repository_dropbox' => status::WARN,
            'repository_flickr' => status::WARN,
            'repository_flickr_public' => status::WARN,
            'repository_youtube' => status::WARN,
            'repository_wikimedia' => status::WARN,
            'repository_nextcloud' => status::WARN,
            'repository_url' => status::WARN,
            'repository_equella' => status::WARN,
            'repository_merlot' => status::WARN,
            'repository_contentbank' => status::OK,
            'portfolio_googledocs' => status::WARN,
            'portfolio_flickr' => status::WARN,
            'portfolio_mahara' => status::WARN,
            'portfolio_boxnet' => status::WARN,
            'fileconverter_googledrive' => status::CRIT,
            'tool_moodlenet' => status::WARN,
            'tool_brickfield' => status::WARN,
            'auth_oauth2' => status::WARN,
            'auth_cas' => status::WARN,
            'auth_ldap' => status::WARN,
            'auth_shibboleth' => status::WARN,
            'auth_mnet' => status::WARN,
            'paygw_paypal' => status::WARN,
            'enrol_paypal' => status::WARN,
            'factor_sms' => status::WARN,
            'smsgateway_aws' => status::WARN,
            'communication_matrix' => status::WARN,
            'search_solr' => status::WARN,
            'block_rss_client' => status::WARN,
            'tiny_premium' => status::WARN,
            'mlbackend_python' => status::WARN,
            'antivirus_clamav' => status::OK,
            'core_h5p' => status::WARN,
            'tool_installaddon' => status::WARN,
            'plagiarism_turnitin' => status::WARN,
            'plagiarism_urkund' => status::WARN,
            'mod_zoom' => status::WARN,
            'mod_hvp' => status::WARN,
            'mod_jitsi' => status::WARN,
            'local_ai_manager' => status::CRIT,
            'block_ai_chat' => status::CRIT,
            'tool_aiconnect' => status::CRIT,
            'local_aiquestions' => status::CRIT,
            'block_openai_chat' => status::CRIT,
        ];
    }

    /** @var string[] Code patterns for outgoing connections (combined into one finding) and their names. */
    public const MECHANISMS = [
        'http_moodlecurl' => 'Moodle curl',
        'http_curlext' => 'PHP cURL',
        'http_httpclient' => 'core\\http_client',
        'http_download' => 'download_file_content()',
        'http_streams' => 'file_get_contents()/fopen() (URL)',
        'http_socket' => 'fsockopen()/stream_socket_client()',
        'http_soap' => 'SoapClient',
        'http_guzzle' => 'Guzzle',
        'http_oauth2' => 'OAuth 2 client',
        'http_extjs' => '$PAGE->requires->js() (URL)',
        'js_fetch' => 'fetch()',
        'js_xhr' => 'XMLHttpRequest',
        'js_websocket' => 'WebSocket',
        'html_script' => '<script src>',
        'html_iframe' => '<iframe src>',
        'css_import' => '@import',
    ];

    /**
     * Markup or calls directly before an address and the usage they indicate (see scanner::usage_at()).
     *
     * @return array usage => regexes, tested on the text before the address
     */
    public static function usage_patterns(): array {
        $url = '["\'\x60]?\s*(?:(?:https?|wss?|ftps?):)?//$';
        return [
            'link' => [
                '~<a\b[^>]*\bhref\s*=\s*' . $url . '~i',
                '~(?:html_writer::link|action_link|->link|window\.open|location\.href\s*=|location\.assign)\s*\(?\s*' .
                    '(?:new\s+\\\\?moodle_url\s*\(\s*)?' . $url . '~i',
            ],
            'send' => [
                '~<form\b[^>]*\baction\s*=\s*' . $url . '~i',
                '~sendBeacon\s*\(\s*' . $url . '~i',
            ],
            'script' => [
                '~<script\b[^>]*\bsrc\s*=\s*' . $url . '~i',
                '~(?:->js|importScripts|getScript|loadScript|require)\s*\(\s*\[?\s*(?:new\s+\\\\?moodle_url\s*\(\s*)?' .
                    $url . '~i',
                '~\bpaths\s*:\s*\{[^}]*' . $url . '~i',
            ],
            'embed' => [
                '~<(?:iframe|frame|img|link|video|audio|source|embed|object|track|image)\b[^>]*\b' .
                    '(?:src|href|data|poster|srcset)\s*=\s*' . $url . '~i',
                '~url\(\s*' . $url . '~i',
                '~@import\s+(?:url\()?\s*' . $url . '~i',
                '~\.src\s*=\s*' . $url . '~i',
                '~(?:html_writer::img|setAttribute\s*\(\s*[\'"](?:src|srcset|poster)[\'"]\s*,)\s*\(?\s*' .
                    '(?:new\s+\\\\?moodle_url\s*\(\s*)?' . $url . '~i',
                '~[\'"](?:src|data-src|srcset|poster|background|backgroundimage|imageurl|image|icon|logo|avatar)[\'"]' .
                    '\s*(?:=>|:)\s*(?:new\s+\\\\?moodle_url\s*\(\s*)?' . $url . '~i',
            ],
        ];
    }

    /**
     * Data appended to an embedded address (e.g. a tracking pixel): text after the host name up to the end of the
     * statement or tag.
     *
     * @return array ['personal' => regex for user data, 'site' => regex for data about the site or the usage]
     */
    public static function appended_data_patterns(): array {
        return [
            'personal' => '~\$USER->|\$user->|\bfullname\s*\(|M\.cfg\.userId|\{\{\s*#?\s*(?:userid|user\.id|email|username|' .
                'fullname|firstname|lastname)|[?&](?:uid|userid|user_id|user|email|mail|name|username)=~i',
            'site' => '~\$CFG->(?:wwwroot|siteidentifier|release|version)|M\.cfg\.wwwroot|\{\{\s*config\.wwwroot|' .
                'get_site_identifier|\bsesskey\b|\$COURSE->|\$PAGE->|[?&](?:site|siteid|url|ref|referrer|course|cid|page|' .
                'version|ver)=~i',
        ];
    }

    /**
     * Network calls in a code block.
     *
     * @param string $kind php|js
     * @return string regex
     */
    public static function network_pattern(string $kind): string {
        if ($kind === 'php') {
            return '~\bnew\s+\\\\?curl\b|\bcurl_(?:init|exec)\s*\(|\\\\?core\\\\http_client\b|\bdownload_file_content\s*\(|' .
                '\b(?:file_get_contents|fopen|get_headers|simplexml_load_file)\s*\(\s*(?:[\'"]https?:|\$\w*url)|' .
                '\bnew\s+\\\\?SoapClient\b|GuzzleHttp\\\\|' .
                'oauth2\\\\client\b|->(?:post|put|patch|request|send_request)\s*\(~i';
        }
        return '~\bfetch\s*\(|XMLHttpRequest|\.ajax\s*\(|\baxios\b|sendBeacon|new\s+WebSocket\b|' .
            '\$\.(?:get|post|getJSON)\s*\(~';
    }

    /**
     * Access to user data in a code block.
     *
     * @return string regex
     */
    public static function personal_pattern(): string {
        return '~\$USER->(?:id|email|firstname|lastname|username|idnumber|phone1|phone2|address|city|lastip)\b|' .
            '\$user->(?:email|firstname|lastname|username|idnumber)\b|\bfullname\s*\(|\bget_complete_user_data\s*\(|' .
            '\bcore_user::get_user|\{user\}|\bgetremoteaddr\s*\(|[\'"](?:email|userid|user_id|username|firstname|' .
            'lastname)[\'"]\s*(?:=>|:)|M\.cfg\.userId~';
    }

    /**
     * JavaScript that inserts a script element (dynamic loading, e.g. tracking snippets).
     *
     * @return string regex
     */
    public static function dynamic_script_pattern(): string {
        return '~createElement\s*\(\s*[\'"]script[\'"]|\.(?:async|defer)\s*=\s*(?:true|!0|1)|insertBefore\s*\(\s*\w+\s*,|' .
            '\bimportScripts\s*\(|\$\.getScript\s*\(~i';
    }

    /**
     * Sending of data in a code block.
     *
     * @return string regex
     */
    public static function send_pattern(): string {
        return '~->(?:post|put|patch)\s*\(|CURLOPT_POST|[\'"](?:POST|PUT|PATCH)[\'"]|method\s*:\s*[\'"](?:post|put|patch)|' .
            'sendBeacon|\.send\s*\(\s*[^)\s]~i';
    }
}
