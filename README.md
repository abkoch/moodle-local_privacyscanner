# local_privacyscanner – Datenschutz-Scanner für Moodle

Version 0.9 · Autor: Andreas Koch (info@andreas-koch.de) · Lizenz: GNU GPL v3 oder später

Prüft alle Moodle-Komponenten (Kern-Subsysteme, Standard-Plugins und insbesondere Zusatzplugins) sowie – in der
PRO-Version – alle Kurse auf Datenschutz-Konformität und externe Datenflüsse und zeigt einen Gesamt-Datenschutzstatus
der Plattform. Kompatibel mit Moodle 4.5 bis 5.3. Beta-Version; Testumfang siehe Abschnitt „Tests“.
Mehrsprachig; Sprachpakete Deutsch und Englisch sind enthalten.

## Installation

* ZIP über *Website-Administration → Plugins → Plugin installieren* hochladen, oder
* den Ordner `privacyscanner` nach `local/privacyscanner` kopieren (ab Moodle 5.1: `public/local/privacyscanner`) und die Aktualisierung ausführen.

Aufruf: *Website-Administration → Nutzer/innen → Datenschutz und Richtlinien → Datenschutz-Scanner*.
Einstellungen und Lizenzschlüssel: *Website-Administration → Plugins → Lokale Plugins → Datenschutz-Scanner: Einstellungen*.
Berechtigung: `local/privacyscanner:manage` (standardmäßig nur Administrator/innen).

## Funktionen

Auf allen Scan-Seiten steht ein dauerhafter Hinweis, dass die Ergebnisse automatisiert ermittelt werden, fehlerhaft
sein können, keine juristische Einschätzung darstellen und nur als Orientierungshilfe dienen.

* **Systemweiter Scan** (kostenlos): Scan-Button, Gesamtstatus (Ampel + Score), sortier-, filter- und gruppierbare
  Komponententabelle mit optionalen Spalten, ausführlicher Scanbericht je Komponente.
* **Kursweiter Scan** (PRO): untersucht alle Kurse auf externe Datenflüsse (Einbettungen, Skripte, Tracking-Pixel,
  Medien, Formulare, LTI inkl. Übermittlung von Name/E-Mail, BigBlueButton, externe SCORM-Pakete, kostenpflichtige
  Einschreibungen, auffällige Zusatzplugins) und den Zugriff (Gastzugang, Selbsteinschreibung ohne Schlüssel,
  riskante Rechteänderungen, Rollen des Gastkontos, Sichtbarkeit) – jeweils mit den Personen, die den Kurs im
  Bezugszeitraum genutzt haben, und verlinkten Fundstellen.
* **Rollen und Zugriff**: prüft Gast-, Nutzer- und Startseitenrolle auf riskante Rechte über die Moodle-Standards
  hinaus, privilegierte Rollen des Gastkontos, Rechteänderungen in Kursbereichen, öffentliche Profile, automatischen
  Gastzugang, Selbstregistrierung und Webservice-Tokens ohne Beschränkung.
* **Manuelle Einstufung und Kommentare**: Per Schieberegler „Unbedenklich“ lässt sich ein ganzer Eintrag (in der
  Liste oder im Bericht) oder ein einzelner Befund (im Bericht) als unbedenklich einstufen; er zählt dann nicht mehr
  in Gesamtstatus und Score. Zu jedem Eintrag und Befund kann ein Kommentar hinterlegt werden; vorhandene Kommentare
  werden in den Listen dezent mit einem Sprechblasen-Symbol angezeigt. Einstufungen und Kommentare gelten auch für
  künftige Scans und erscheinen in allen Exporten.
* **Scanergebnisse & Export**: Verlauf beider Scan-Arten, Export als PDF, DOCX, ODT, DOC, HTML, Markdown, CSV, XLSX,
  ODS oder JSON (Kompakt, Ausführlich, Befunde & Handlungsbedarf, Management-Zusammenfassung). Vollständige
  Berichte werden im Hintergrund erstellt (Ad-hoc-Aufgabe, bei PHP-FPM sofort nach der Antwort) und 7 Tage zum
  Download bereitgehalten – keine Zeitüberschreitungen („504 Gateway Time-out“) auf großen Plattformen.
* **Risikogewicht und Score**: Jeder Befund erhält ein Risikogewicht zwischen 0 und 1 (bei externen Adressen
  Empfängerfaktor × Nutzungsfaktor; Dokumentationslücken der Privacy API höchstens orange). Der Score eines Eintrags
  liegt im Bereich seiner Ampelfarbe. Der Score der Plattform und der Kurse ist der **erwartete Schutz einer Person**:
  Für jede Person zählt die schwächste Komponente bzw. der schwächste Kurs, dem sie im Bezugszeitraum (Standard 12
  Monate) begegnet – unabhängig von der Zahl der Plugins und Kurse. Berechnung, Reichweite und Beispiele erklärt der
  Tab „FAQ“.
* **Erlaubte Domains**: Datenflüsse zu Domains, die in den Einstellungen als erlaubt eingetragen sind, gelten als sicher.
* **Hinweis zur Nutzung**: Vor der ersten Nutzung bestätigt jede Person, dass der Scanner nur ein Hilfsmittel ist und
  keine fachkundige Einschätzung ersetzt.

CLI: `php local/privacyscanner/cli/scan.php --kind=system|course|all`; geplante Aufgaben sind standardmäßig deaktiviert.

## PRO-Lizenz

Die PRO-Funktion wird mit einem Lizenzschlüssel freigeschaltet (`PSCAN1.…`). Der Schlüssel ist digital signiert
(Ed25519) und wird ausschließlich lokal geprüft – es werden keine Daten an den Anbieter oder Dritte übertragen.
Er ist an eine oder mehrere Domains (auch `*.example.org`) gebunden und optional befristet.

## Codequalität

Der Code entspricht den Moodle Coding Guidelines; `local_codechecker` meldet weder Fehler noch Warnungen (auch nicht
mit dem strengeren Standard `moodle-extra`).

## Automatisierung (CLI und Webservice)

Bericht per Kommandozeile erzeugen, optional nach einem neuen Scan (ab Moodle 5.1 unter `public/local/privacyscanner/cli/`):

```
php local/privacyscanner/cli/report.php --scan --format=json --output=/var/reports/
php local/privacyscanner/cli/report.php --type=summary --format=pdf --output=/var/reports/
php local/privacyscanner/cli/report.php --format=md --fail-on=critical   # Exit-Code 2 bei kritischem Gesamtstatus
```

Formate: json, csv, md, html, doc, docx, odt, pdf, xlsx, ods · Berichtsarten: compact, detailed, findings, summary.

Webservice „Privacy Scanner API“ (REST, standardmäßig deaktiviert): `local_privacyscanner_start_scan`, `local_privacyscanner_get_scans`,
`local_privacyscanner_get_report` (PDF, DOCX, ODT, XLSX und ODS base64-kodiert). Das Konto braucht die Berechtigung `local/privacyscanner:manage`.

Beispiel: Berichte mehrerer Moodle-Plattformen zentral einsammeln und als Tabelle zusammenfassen:

```
#!/bin/sh
# sites.txt: eine Zeile je Plattform: <Moodle-Adresse> <Token>
while read -r site token; do
  name=$(echo "$site" | sed 's~https\?://~~; s~[:/]~_~g')
  curl -s -d wstoken="$token" -d wsfunction=local_privacyscanner_get_report -d moodlewsrestformat=json \
       -d format=json -d type=compact "$site/webservice/rest/server.php" | jq -r '.content' > "$name.json"
done < sites.txt
echo 'site,score,status,findings,critical' > overview.csv
jq -r '[.site, .scan.score, .scan.overallstatus, .scan.findings, .scan.criticalcomponents] | @csv' *.json >> overview.csv
```

Der JSON-Bericht hat ein festes, versioniertes Format (`schema`: `local_privacyscanner_report`, `schemaversion`: 1).

## Tests

Automatisierte Tests (PHPUnit) liegen in `tests/`: Risikogewichte und Score, Nutzungserkennung von Adressen,
Bewertung eines Test-Plugins mit typischen Datenflüssen (`tests/fixtures/trackerplugin`, wird nur gelesen, nie
ausgeführt), Website-Konfiguration, Decoder, manuelle Bewertungen, Kurs-Scan, Tiefenscan (Rollen-Simulation ohne
Datenbankänderung), Reichweite und Score je Person, Rollen- und Zugriffsprüfungen, Hintergrund-Exporte,
API/Webservice, Datenschutz-Provider, Hinweis-Bestätigung und Lizenzprüfung.

```
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_privacyscanner_testsuite
```

Getestet mit PHP 8.3: Moodle 4.5.17, 5.0.12, 5.1.10 und 5.2.6 mit PostgreSQL 16 sowie Moodle 4.5.17 und 5.1.10 mit
MariaDB 10.11 (Installation, Scans, alle Berichtsformate, Kommandozeile, Tiefenscan mit Vergleich der Zeilenzahlen
aller Tabellen); PHPUnit auf 4.5 (PostgreSQL und MariaDB), 5.0 und 5.1 (PostgreSQL). Lasttest mit einer
synthetischen Plattform (3.000 Kurse, 15.000 Personen, 45.000 Kurszugriffe): systemweiter Scan 5 s, kursweiter Scan
1,5 s, ausführlicher PDF-Bericht aller Kurse 43 s bei 222 MB Speicher. Moodle 5.3 verlangt PostgreSQL 17,
MariaDB 11.4 oder MySQL 8.4 und wurde nur statisch gegen den Quellcode geprüft. Nicht getestet: MySQL, MS SQL Server,
PHP 8.1/8.2/8.4.
