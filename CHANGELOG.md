# Changelog

All notable changes to this project are documented in this file. Each release section is also its
release note (GitHub and Gitea) and its entry under "Changes" on the landing page; `[Unreleased]`
gets that format when it is released.

## [1.1.0] — 2026-12-22

### English

Hours now add up the same everywhere, absences are handled in Kimai's own dialogs, and the link to the personal calendar is protected better.

#### New
- Absences: approve or reject several at once, with undo for 15 minutes. Tiles show vacation taken, requested and left, and sick days.
- Absence calendar: month view, and requested absences shown faded.
- Vacation left can move to the next year: set the first year, a maximum and the month in which it expires under System → Settings. Without a first year nothing is carried over.
- Public holidays and their groups can be edited, not only created and deleted.
- A month can be locked and unlocked for absences and manual bookings on the working times page.
- The monthly report is a real PDF file, in English or German, and names holidays and absences.
- API: change and delete absences (`PATCH` and `DELETE /api/holiday/absences/{id}`).
- System administrators (permission `plugins`) see a notice when there is a newer version. Their browser asks shrippen.github.io for it at most once a day; the setting "Check for updates" switches it off.
#### Improved
- All pages follow Kimai's look, with dark mode and small screens; dialogs, tables and messages are Kimai's own.
- Mails about absences come in the recipient's language and date format, with a link to the absence.
- Requests of people without a supervisor are mailed to the leads of their teams who may approve them.
- The CSV export is in your language, counts the days and opens in Excel with correct umlauts.
- Vacation is pro-rated if a contract starts or ends during the year.
- Kimai's approval of a month now also locks its absences.
#### Fixed
- The month report, Kimai's working times page and generated time entries now give a day the same hours. A vacation day on a half public holiday no longer adds overtime; half a day sick credits at most half the day, not the whole; and absences with generated entries are not credited twice.
- Full public holidays no longer count as vacation days.
- The secret link to the personal calendar was visible to admins and team leads through Kimai's API. It is now stored separately; existing links keep working.
- Team leads no longer see or approve people of other teams, in the pages and in the API.
- Invalid entries, e.g. an end before the start or overlapping absences, are refused instead of saved.
- One broken holiday calendar no longer stops the sync of the others.
- The setting "Allow half days for holidays" now has an effect.
- Generated time entries are never billable, and exported ones are never deleted.
#### Note
- After the update run `bin/console kimai:reload -n` and `bin/console kimai:bundle:holiday:install`: it moves the calendar links and marks generated time entries.
- Balances of past days can change where they were wrong before, e.g. fall after half a sick day.
- Absences saved with 1.0.0 that overlap on a full day stay and can count twice: check them and delete or shorten the extra one. If the month is locked, unlock its absences first.
- API: `POST /api/holiday/absences` answers 400 to an unknown `type`, an unclear `halfDay`, an overlap or a date not written `YYYY-MM-DD`; approving or rejecting works only on requested absences.
- API: it now asks for the same permissions as the pages. Creating for others needs `edit_other_absence`; `approval_other_absence` alone is no longer enough and has no effect any more.
- API: sickness can no longer be requested again and stays approved.
- If you booked leftover vacation by hand, balance those bookings before you switch on the carry-over, or it counts twice.
- The CSV columns changed: scripts that read the file need an update.
- If you override translations or templates: all text keys now start with `holiday.`, and the override of `user/contract.html.twig` is gone.

All changes: https://github.com/shrippen/kimai-holiday-bundle/compare/v1.0.0...v1.1.0

### Deutsch

Stunden stimmen jetzt überall überein, Abwesenheiten bearbeitest du in Kimais eigenen Dialogen, und der Link zum persönlichen Kalender ist besser geschützt.

#### Neu
- Abwesenheiten: mehrere auf einmal genehmigen oder ablehnen, 15 Minuten lang rückgängig zu machen. Kacheln zeigen genommenen, beantragten und verbleibenden Urlaub und Krankheitstage.
- Abwesenheitskalender: Monatsansicht, und beantragte Abwesenheiten sind blass zu sehen.
- Resturlaub lässt sich ins neue Jahr übertragen: Startjahr, Höchstzahl und Verfallsmonat stellst du unter System → Einstellungen ein. Ohne Startjahr wird nichts übertragen.
- Feiertage und ihre Gruppen lassen sich bearbeiten, nicht nur anlegen und löschen.
- Ein Monat lässt sich auf der Arbeitszeiten-Seite für Abwesenheiten und manuelle Buchungen sperren und entsperren.
- Der Monatsnachweis ist eine echte PDF-Datei, auf Deutsch oder Englisch, und nennt Feiertage und Abwesenheiten.
- API: Abwesenheiten ändern und löschen (`PATCH` und `DELETE /api/holiday/absences/{id}`).
- System-Administratoren (Recht `plugins`) sehen einen Hinweis, wenn es eine neuere Version gibt. Ihr Browser fragt dafür höchstens einmal am Tag bei shrippen.github.io nach; die Einstellung „Nach Updates suchen“ schaltet das ab.
#### Verbessert
- Alle Seiten sehen aus wie Kimai, auch dunkel und auf kleinen Bildschirmen; Dialoge, Tabellen und Meldungen sind Kimais eigene.
- Mails zu Abwesenheiten kommen in Sprache und Datumsformat des Empfängers, mit Link zur Abwesenheit.
- Anträge von Personen ohne Vorgesetzten gehen per Mail an die Leiter ihrer Teams, die sie genehmigen dürfen.
- Der CSV-Export ist in deiner Sprache, zählt die Tage und öffnet sich in Excel mit richtigen Umlauten.
- Urlaub wird anteilig berechnet, wenn ein Vertrag im Lauf des Jahres beginnt oder endet.
- Kimais Freigabe eines Monats sperrt jetzt auch seine Abwesenheiten.
#### Behoben
- Monatsnachweis, Kimais Arbeitszeiten-Seite und erzeugte Zeiteinträge geben einem Tag jetzt dieselben Stunden. Ein Urlaubstag am halben Feiertag bringt keine Überstunden mehr; ein halber Krankheitstag schreibt höchstens den halben Tag gut, nicht mehr den ganzen; und Abwesenheiten mit erzeugten Einträgen zählen nicht doppelt.
- Ganze Feiertage zählen nicht mehr als Urlaubstage.
- Der geheime Link zum persönlichen Kalender war über Kimais API für Admins und Teamleiter sichtbar. Er liegt jetzt getrennt; bestehende Links gelten weiter.
- Teamleiter sehen und genehmigen keine Personen fremder Teams mehr, auf den Seiten und in der API.
- Ungültige Eingaben, z. B. Ende vor Beginn oder sich überschneidende Abwesenheiten, werden abgelehnt statt gespeichert.
- Ein kaputter Feiertagskalender stoppt den Abgleich der anderen nicht mehr.
- Die Einstellung „Halbe Urlaubstage erlauben“ wirkt jetzt.
- Erzeugte Zeiteinträge sind nie abrechenbar, exportierte werden nie gelöscht.
#### Hinweis
- Nach dem Update `bin/console kimai:reload -n` und `bin/console kimai:bundle:holiday:install` ausführen: Das zieht die Kalender-Links um und kennzeichnet erzeugte Zeiteinträge.
- Salden vergangener Tage können sich ändern, wo sie bisher falsch waren, z. B. nach einem halben Krankheitstag sinken.
- Abwesenheiten aus 1.0.0, die sich an einem ganzen Tag überschneiden, bleiben und können doppelt zählen: prüfen und die überzählige löschen oder kürzen. Ist der Monat gesperrt, vorher seine Abwesenheiten entsperren.
- API: `POST /api/holiday/absences` antwortet mit 400 auf unbekanntes `type`, unklares `halfDay`, Überschneidungen und jedes Datum, das nicht `JJJJ-MM-TT` ist; genehmigen und ablehnen geht nur bei beantragten Abwesenheiten.
- API: Sie verlangt jetzt dieselben Rechte wie die Seiten. Für andere anlegen braucht `edit_other_absence`; `approval_other_absence` allein reicht nicht mehr und ist ohne Wirkung.
- API: Krankmeldungen lassen sich nicht erneut beantragen und bleiben genehmigt.
- Hast du Resturlaub von Hand gebucht, gleiche diese Buchungen aus, bevor du den Übertrag einschaltest, sonst zählt er doppelt.
- Die CSV-Spalten haben sich geändert: Skripte, die die Datei lesen, brauchen eine Anpassung.
- Wer Texte oder Vorlagen überschreibt: Alle Textschlüssel beginnen jetzt mit `holiday.`, die Überschreibung von `user/contract.html.twig` ist weg.

Alle Änderungen: https://github.com/shrippen/kimai-holiday-bundle/compare/v1.0.0...v1.1.0

## [1.0.0] — 2026-08-10

### English

The first release of Working Hours & Holidays for Kimai: absences with approval, public holidays from ICS calendars and a vacation account, built into Kimai's own contract and working times pages.

#### New
- Absences (vacation, sickness, time off in lieu, other) with an approval workflow; an edited absence needs approval again. Type icons, and only workdays count (weekends are left out).
- Vacation account on the absence page; future absences and public holidays in the working times table.
- Extends Kimai's Profile → Contract and Working times pages (Absence menu) instead of a second contract page.
- Public holiday groups, imported and synced from ICS calendars.
- A personal ICS feed per user for calendar apps, in the user's language.
- Absence calendar for the whole year, CSV export, system settings for the calculation modes, and an API.
#### Note
- Needs Kimai 2.64 or newer. Clone or extract into `var/plugins/HolidayBundle`, then run `bin/console kimai:reload -n` and `bin/console kimai:bundle:holiday:install`.
- Do not install it alongside the commercial WorkContractBundle.

All changes: https://github.com/shrippen/kimai-holiday-bundle/commits/v1.0.0

### Deutsch

Die erste Version von Arbeitszeiten & Feiertage für Kimai: Abwesenheiten mit Genehmigung, Feiertage aus ICS-Kalendern und ein Urlaubskonto, eingebaut in Kimais eigene Seiten für Arbeitsvertrag und Arbeitszeiten.

#### Neu
- Abwesenheiten (Urlaub, Krankheit, Freizeitausgleich, Sonstiges) mit Genehmigung; eine geänderte Abwesenheit muss neu genehmigt werden. Symbole je Art, und es zählen nur Arbeitstage (Wochenenden nicht).
- Urlaubskonto auf der Abwesenheitsseite; künftige Abwesenheiten und Feiertage in der Arbeitszeiten-Tabelle.
- Erweitert Kimais Seiten Profil → Arbeitsvertrag und Arbeitszeiten (Menü Abwesenheit) statt einer zweiten Vertragsseite.
- Feiertagsgruppen, importiert und abgeglichen aus ICS-Kalendern.
- Ein persönlicher ICS-Feed je Benutzer für Kalender-Apps, in der Sprache des Benutzers.
- Abwesenheitskalender für das ganze Jahr, CSV-Export, Systemeinstellungen für die Berechnungsarten und eine API.
#### Hinweis
- Braucht Kimai 2.64 oder neuer. Nach `var/plugins/HolidayBundle` klonen oder entpacken, dann `bin/console kimai:reload -n` und `bin/console kimai:bundle:holiday:install` ausführen.
- Nicht zusammen mit dem kommerziellen WorkContractBundle installieren.

Alle Änderungen: https://github.com/shrippen/kimai-holiday-bundle/commits/v1.0.0
