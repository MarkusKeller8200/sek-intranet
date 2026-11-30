# Konzept ClickTime

Plugin `plugins/Clicktime` (Meilenstein «ClickTime – Integration», #27). Quelle: OpenAPI-Export der Postman-Sammlung
von dev.clicktime.ch (05.11.2026), 51 Endpunkte; dazu `/approvals` (freigeschaltet 30.11.2026).

## Grundsätze

- Die **eigene Zeiterfassung** (Modul Zeiterfassung) funktioniert ohne ClickTime. Das Plugin ergänzt sie; ob ClickTime
  nur Daten liefert (Variante A) oder parallel läuft (Variante C), entscheidet sich aus den Möglichkeiten der API (#27).
- **Anmeldung:** OAuth 2 Client Credentials, Token 1 Stunde (zwischengespeichert). Basis
  `https://login2.clicktime.ch/api/v3/customers/{customer}`, Token `https://login.clicktime.ch/auth/realms/openapi/…`.
  client_id und client_secret verschlüsselt (Einstellungen), im Live-System von ClickTime erstellt.
- **Filter:** `filters=feld::OP::wert` mehrfach (OP: EQ, IN, LIKE, GE, LE). Buchungen höchstens ein Monat pro Abfrage.
- **Datenschutz:** Endpunkte mit Personendaten (`personal_data`) gehen nur vom Schweizer Server an ClickTime. Auf dem
  Testserver Demo-Modus; mit «Endtest» nur Abteilungen, Feiertage, Projekte, Kunden.
- **Abgleich:** Datenherkunft System `clicktime`, ID = `employee_no`; sonst über die E-Mail. Es wird nichts angelegt oder
  gelöscht.

## Monatsdaten und Abschluss (#32, #97)

- **Monatsblatt:** `entries` (Monat), `cumulatives` (Monat), `balances` (Monatsende), `public-holiday-calendars`
  (Jahr). Vollständigkeit: Mo–Fr ohne Buchung, Feiertage ausgenommen. PDF mit `SimplePdf`, Ablage in «Dokumente &
  Links» (Kategorie `monatsblaetter`, Recht `manage-signatures`, Herkunft `clicktime:monatsblatt:<Monat>:<Nr.>`).
- **Abschluss:** im Intranet (ClickTime hat keinen Abschluss-Endpunkt). Stand je Person ohne Notizen unter
  `storage/app/private/plugins/clicktime/abschluss/<JJJJ-MM>.json`. Vergleich über die Buchungsnummer (Felder Tag,
  Zeit, Stunden, Art, Tätigkeit). Hinweis an Recht `manage-signatures` und die Vorgesetzten (über die Datenherkunft).
- Später möglich: Abschluss automatisch beim Visum der Zeiterfassung, regelmässige Prüfung.

## Abgleich mit der Zeiterfassung (#99, #100)

- Echte Antworten (05.11.2026): Buchungen mit `entry_type_name` {de, en}, `entry_type_number` meist leer,
  `entry_type_type` (WORK, HOLIDAYS, COMPENSATION …), Pause als Buchung mit negativen Stunden, gelöschte Buchungen mit
  `deleted: true`; Kumulative je Person unter `cumulative_values`.
- Zeiterfassung: eigene Buchungsarten (Modul, Sammlung `zeit_buchungsarten`), ohne Bezug zu ClickTime.
- Plugin: Mapping-Tabelle (Einstellung `mapping`, «Name = Schlüssel», `pause`, `-`), Vorschlag über gleichen Namen
  bzw. Kategorie. Vergleich je Tag und Buchungsart; Pause wird von der grössten Arbeit-Buchungsart des Tages abgezogen.
- Import (#101): `Plugins\Clicktime\Importer` – Einträge mit `quelle = clicktime`, `quelle_id` = ClickTime-Nr.;
  neu/geändert/gelöscht nur für übernommene Einträge, von Hand erfasste bleiben. Unbekannte Buchungsarten →
  `ct_<name>` «Name (clicktime)», Mapping ergänzt. Kategorie bei Arbeit `ct:<Name>`. Pause in den längsten
  Arbeitsblock. Nur offene/zurückgegebene Monate. Knopf in der Zeiterfassung für die Administration, Mitarbeitende
  mit Einstellung `import_self`; später Zeitplan möglich.
- Offen: Export Zeiterfassung → ClickTime.

## Genehmigungen (#228, #200)

- Quelle: ClickTime API V3 (dev.clicktime.ch, Ordner «Approvals», freigeschaltet 30.11.2026). `GET /approvals`, Scope
  `APPROVALS_READ`. Filter: `day::GE` und `day::LE` (JJJJ-MM-TT, beide nötig, höchstens 1 Monat), `entry_type::IN`,
  `last_update::GE`/`LE` (JJJJ-MM-TT_HH:MM:SS).
- Felder je Zeiteintrag: `number` (wie in `/entries`), `day`, `entry_type_number`, `approved_1_by`/`approved_1_at` bis
  `approved_3_by`/`approved_3_at` (Personalnummer und Zeitpunkt je Stufe), `final_approver_level` (Stufe 1–3, auf der
  der Tag laut Abteilung ganz genehmigt ist), `deleted` (Genehmigung zurückgenommen), `last_update`
  (JJJJ-MM-TT HH:MM:SS).
- Umsetzung: `Months::entries()` ruft nach den Buchungen `approvals` für denselben Monat ab und gleicht über `number` ab.
  Mehrere Datensätze je Nummer: der mit der jüngsten `last_update` gilt; `deleted` = offen. Antwortet `/approvals` nicht
  (Scope fehlt, Fehler), bleibt `approval` leer – Buchungen, Abschluss und Import funktionieren unverändert.
- Je Buchung `approval`: «Genehmigt» (höchste erreichte Stufe ≥ `final_approver_level`, fehlt dieser: 1), «Teilweise
  genehmigt» (mindestens Stufe 1, abschliessende Stufe fehlt) oder «Offen»; `approval_level` «erreichte/abschliessende
  Stufe» (z. B. «1/2»); `approved_by`, `approved_at` = Person und Zeitpunkt der höchsten erreichten Stufe.
- Anzeige: Monatsblatt (eine Person: «Genehmigt – Name, Datum» bzw. «Teilweise genehmigt (Stufe 1 von 2) – Name,
  Datum»; alle: «genehmigt / Buchungen (n teilweise)»), Zeiterfassung in der Spalte «Genehmigung» (#231): Tageszeile
  mit Anzahl je Status, je Buchung `quelle_status` («Genehmigt», «Teilweise genehmigt 1/2», «Offen») sowie
  `genehmigt_von` (Name aus ClickTime, sonst «Nr. …») und `genehmigt_am`; erst nach erneutem Übernehmen aktuell. Der Monatsabschluss vergleicht die Genehmigung nicht (nur die Buchungsfelder).
- Einstellungen je Abteilung in ClickTime (Maske «Abteilung bearbeiten», Stand 30.11.2026): «Manager» (eine oder
  mehrere Personen), «Stellvertreter», «Controller»; «Genehmigung 2. bzw. 3. Vorgesetzter in Monatsgenehmigung
  hinzufügen» (ergibt `final_approver_level`: 1 plus die gesetzten Häkchen); «Kann 1. bzw. 2. Vorgesetzten
  genehmigen» (höhere Stufe darf anstelle der tieferen genehmigen); «1. Vorgesetzter bei Genehmigungsanfragen
  überspringen»; dieselben Einstellungen getrennt für Spesen; «Übergeordnete Organisationseinheit».
- Annahmen, zu bestätigen (Support oder erster Monat einer Abteilung mit zwei Managern):
    - Bei mehreren Managern genügt die Genehmigung von einem (wie die Unterschrift des Monatsrapports im Intranet,
      #208: alle Manager als Vorgesetzte hinterlegt, eine Person unterschreibt).
    - Der 2. bzw. 3. Vorgesetzte ist der Manager der übergeordneten Organisationseinheit (bzw. von deren übergeordneter).
    - Eine Stellvertretung kann die 1. Stufe genehmigen.
    - Ob die API diese Abteilungseinstellungen liefert (`GET /departments`, `/departments/{nr}/managers`), ist offen –
      die Doku nennt keine Antwortfelder. Erst dann lässt sich anzeigen, wie viele und wer noch genehmigen müssen.
- Wer genehmigt hat, zeigt `/approvals` (`approved_<n>_by`); die Zeiterfassung zeigt es in der Spalte «Genehmigung»
  (#231).
- Demo: erste Monatshälfte genehmigt, bei Andrea Muster die Genehmigung vom 15. zurückgenommen, Daniel Probe zweistufig
  (bis zum 10. beide Stufen, danach nur Stufe 1).
- Zu prüfen beim ersten echten Aufruf: Format von `approved_<n>_at` und ob `deleted` als eigener Datensatz oder als
  Zustand desselben Datensatzes kommt (beides wird verarbeitet). Die Doku enthält keine Beispielantwort.

## Offen (#28)

- Antwortfelder aller Endpunkte (die Beschreibung enthält keine Antworten) – Demo-Daten sind geraten, nach dem ersten
  echten Aufruf auf dem Schweizer Server anpassen.
- Body von `POST/PUT employees`, Felder von `employments` (Arbeitsplan, Pensum), Bedeutung der Buchungsarten
  (`entry_type_number`), Feldname `entry_number`/`entry_type_number`, Pfad von `PUT entities/{n}/categories`.
- Scopes des Clients, Rate-Limits, Serverstandort/IDG.
