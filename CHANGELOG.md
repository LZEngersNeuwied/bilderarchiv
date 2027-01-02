# Changelog

## Version 1.1

- Datum und Stichwort stehen jetzt in einer `einsatz.txt` in jedem
  Einsatzordner und lassen sich von Hand ändern. Fehlt die Datei, legt die App
  sie als Vorlage an.
- Bei Ordnern wie `007 Brand Lagerhalle` dient der Text nach der Nummer als
  Stichwort, solange in der `einsatz.txt` keines eingetragen ist.
- Die zentrale `data/einsaetze.json` dient nur noch zum Erkennen doppelter
  Alarme und als Rückfallebene für vorhandene Ordner.

## Version 1.0

Erste veröffentlichte Version.

- Upload von Bildern (JPEG, PNG, WebP, HEIC) und Videos (MP4, MOV) vom Handy,
  geschützt durch eine gemeinsame PIN
- Auswahl der letzten drei Einsätze mit Datum und Uhrzeit, im Januar auch aus
  dem Vorjahr
- Ablage in SharePoint/OneDrive (Microsoft 365) oder in einem lokalen Ordner
- `alarm.php` legt bei einem Alarm den nächsten Einsatzordner an
- Videos werden in Teilen übertragen und nach Unterbrechungen fortgesetzt
- Beispielkonfiguration für nginx hinter einem Reverse-Proxy
