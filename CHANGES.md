# Changelog

## 0.9 (2026121300) – first public release (beta)

First public release on Moodle Marketplace. Supports Moodle 4.5 to 5.3.

### Free
- System-wide scan of all components: code analysis of external addresses with recipient and usage weights,
  Privacy API check, website configuration, roles and access.
- Reach per component (in effect, configured, used; people in the reference period) and platform score as the
  expected protection of one person.
- Detailed reports with links to every location, manual ratings ("unproblematic") and comments for entries and
  single findings, allowed/moderate/critical domain lists.
- Scan history and background exports in PDF, DOCX, ODT, DOC, HTML, Markdown, CSV, XLSX, ODS and JSON (compact,
  detailed, findings, management summary).
- Command line scripts, web service "Privacy Scanner API" and disabled-by-default scheduled tasks.
- FAQ tab that explains the rating model with tables generated from the actual rules.
- Optional, voluntary feedback on findings, exported as a signed file without personal data; the plugin itself never
  transmits anything.

### PRO (licence key, verified offline)
- Course-wide scan of all courses: embedded media, scripts, tracking pixels, forms, LTI (incl. name/e-mail
  transfer), BigBlueButton, external SCORM, guest access, self-enrolment, role overrides, visibility.
- Deep scan of single components with role simulation inside an always rolled-back transaction.
