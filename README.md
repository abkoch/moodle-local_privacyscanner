# Privacy Scanner for Moodle (local_privacyscanner)

Version 0.9 (beta) · Moodle 4.5 – 5.3 · GNU GPL v3 or later
Author: Andreas Koch (info@andreas-koch.de)

Privacy Scanner shows which parts of a Moodle site make browsers or the server send data to third parties, and how
many people that affects. It checks every installed component (core subsystems, standard plugins and, above all,
additional plugins), the website configuration, roles and access, and – with a PRO licence – every course. The result
is a privacy status per component and course and an overall privacy score for the whole platform.

> **Important:** the results are determined automatically and heuristically. They can be wrong or incomplete (false
> positives and false negatives). They are not a legal assessment and no legal advice, but serve as guidance for
> competent people such as the data protection officer. This note is shown on every scan page.

## What it checks

* **Code of every component** – external addresses in PHP, JavaScript, templates, CSS and configuration, rated by
  *who* receives data (tracking/analytics, AI services, advertising, social networks, video platforms, CDNs, …) and
  *how* the address is used (script loaded in the browser, embedded content, server-side request, plain link, …).
* **Privacy API** – whether the component declares the personal data it stores and implements export and deletion.
* **Website configuration** – additional HTML, custom CSS, front page, custom menu items and similar settings.
  Only the addresses found are shown, never the values themselves.
* **Roles and access** – risky capabilities of the guest, authenticated user and front page roles, guest account
  roles, open self-registration, public profiles, unrestricted web service tokens.
* **Reach** – whether a component is actually in effect (enabled, configured, used) and how many people met it in the
  reference period (default 12 months). Installed but unused components only count as "potential".
* **Courses (PRO)** – embedded media, scripts, tracking pixels, forms, external tools (LTI) including transfer of name
  and e-mail, BigBlueButton, external SCORM packages, guest access, self-enrolment without key, role overrides and
  visibility – each with the number of people who used the course and links to the exact location.
* **Deep scan (PRO)** – an optional, more thorough scan of a single component: all files including third-party
  libraries and built JavaScript, decoding of hidden (encoded or split) addresses, configured target servers and a
  role simulation of the component's page output for a guest, a user, a student, a teacher and a manager. The deep
  scan runs inside a database transaction that is always rolled back; e-mails and Moodle's HTTP client are blocked,
  and the row counts of central tables are compared before and after. Remaining risks are explained on the page and
  must be accepted before each run; use it preferably on a test site.

## Results and score

Every finding gets a risk weight between 0 and 1 (recipient weight × usage weight). A component's or course's score
lies in the range of its traffic light colour (red 0–49, orange 50–89, green 90–100). The platform score is the
**expected protection of one person**: for every person, the weakest component or course they met in the reference
period counts – independent of the number of plugins or courses. The FAQ tab inside the plugin explains the model
with tables and worked examples generated from the actual rating rules.

Findings and whole entries can be rated "unproblematic" manually, and comments can be added. Manual ratings stay valid
for future scans and appear in all exports. Domains can be listed as allowed, moderate or critical in the settings.

## Free and PRO

| Feature                                                     | Free | PRO |
|-------------------------------------------------------------|:----:|:---:|
| System-wide scan of all components, configuration, roles    |  ✓   |  ✓  |
| Platform status, score, reach, detailed component reports   |  ✓   |  ✓  |
| Manual ratings and comments                                 |  ✓   |  ✓  |
| Exports (PDF, DOCX, ODT, DOC, HTML, MD, CSV, XLSX, ODS, JSON) |  ✓   |  ✓  |
| Command line and web service                                |  ✓   |  ✓  |
| Course-wide scan of all courses, course reports and exports |      |  ✓  |
| Deep scan of single components                              |      |  ✓  |

The PRO licence key (`PSCAN1.…`) is entered under *Site administration → Plugins → Local plugins → Privacy Scanner:
settings*. It is digitally signed (Ed25519) and **verified locally only**; the plugin never contacts the vendor or any
other server. A key is bound to one or more host names (wildcards such as `*.example.org` are possible) or to the
platform's anonymous binding value, and can have an expiry date.

## Requirements

* Moodle 4.5 to 5.3 (`$plugin->requires = 2024100700`)
* PHP as required by the Moodle version (tested with PHP 8.3)
* PostgreSQL or MariaDB/MySQL (see *Testing*)
* Capability `local/privacyscanner:manage` (not given to any role by default; site administrators have it)

## Installation

1. *Site administration → Plugins → Install plugins*, upload the ZIP file, or copy the folder `privacyscanner` to
   `local/privacyscanner` (Moodle 5.1 and later: `public/local/privacyscanner`).
2. Visit *Site administration → Notifications* to complete the installation.
3. Open *Site administration → Plugins → Local plugins → Privacy Scanner*. Confirm the usage note once and click
   **Scan**. A system-wide scan usually takes a few seconds.
4. Optional: enter a PRO licence key in the settings to enable the course-wide scan and the deep scan.

The scheduled tasks for regular scans are disabled by default and can be enabled under *Site administration → Server
→ Tasks → Scheduled tasks*.

## Command line

```
php local/privacyscanner/cli/scan.php --kind=system|course|all
php local/privacyscanner/cli/scan.php --deep=mod_lti --accept-risk          # PRO
php local/privacyscanner/cli/report.php --scan --format=json --output=/var/reports/
php local/privacyscanner/cli/report.php --type=summary --format=pdf --output=/var/reports/
php local/privacyscanner/cli/report.php --format=md --fail-on=critical       # exit code 2 if critical
```

Formats: json, csv, md, html, doc, docx, odt, pdf, xlsx, ods · Report types: compact, detailed, findings, summary.
On Moodle 5.1 and later the scripts are below `public/local/privacyscanner/cli/`.

## Web service

The service "Privacy Scanner API" (REST, disabled by default) offers `local_privacyscanner_start_scan`,
`local_privacyscanner_get_scans` and `local_privacyscanner_get_report` (binary formats base64-encoded). The account
needs the capability `local/privacyscanner:manage`. The JSON report has a fixed, versioned format
(`schema`: `local_privacyscanner_report`, `schemaversion`: 1), which makes it easy to collect the results of several
sites centrally.

## Privacy

* The plugin sends **no data** to the vendor or to third parties. It makes no outgoing connections; the PRO licence is
  checked offline.
* It stores scan results, manual ratings, comments, export jobs and (optional) feedback verdicts. The user ids
  stored with them are declared in the Privacy API and are exported and deleted with Moodle's privacy tools.
* Optional feedback: administrators can rate findings ("correct", "too strict", "too mild") and download a feedback
  file. The file contains no names, course content or data of individual people and not the address of the site; it
  is signed with a key pair created on the site so that the vendor can verify its origin. The plugin never uploads
  it – submitting it is a manual, voluntary step described on the plugin page.

## Testing

Automated tests: `vendor/bin/phpunit --testsuite local_privacyscanner_testsuite` (106 tests). The code passes the
Moodle code checker (`moodle-extra` standard) without errors or warnings, and ESLint/Stylelint via Moodle's Grunt.

Tested with PHP 8.3 on Moodle 4.5, 5.0, 5.1 and 5.2 with PostgreSQL 16 and on Moodle 4.5 and 5.1 with MariaDB 10.11,
plus Moodle 5.3.2 on MariaDB 10.11 (database version check relaxed in the test copy only). The score model was
calibrated with copies of 97 real, pseudonymised production databases and a synthetic platform with 3,000 courses
and 15,000 people. Not tested yet: MySQL, Microsoft SQL Server, PHP 8.1, 8.2 and 8.4.

## Support and feedback

* Plugin page: https://marketplace.moodle.com/plugins/local_privacyscanner
* Issues: please use the issue tracker linked on the plugin page.
* Contact: info@andreas-koch.de

## Licence

Copyright 2026 Andreas Koch. This program is free software: you can redistribute it and/or modify it under the terms
of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version. See `COPYING.txt`.
