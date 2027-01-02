# bilderarchiv

WebApp, mit der Feuerwehrangehörige Einsatzbilder und -videos direkt vom Handy
in ein geordnetes Archiv hochladen: Link öffnen, Einsatz antippen, Bilder
auswählen, fertig. Niemand braucht dafür eine App oder ein eigenes Konto.

- Ablage nach Jahr und Einsatznummer: `2027/001`, `2027/002` …
- Speicherort wahlweise **SharePoint/OneDrive** (Microsoft 365) oder ein
  **lokaler Ordner**, etwa auf einem Server oder eingebundenen NAS
- Ein Alarm kann den nächsten Einsatzordner automatisch anlegen
- Zur Auswahl stehen die letzten drei Einsätze mit Datum und Uhrzeit
- Zugang über eine gemeinsame PIN. Die App nimmt nur an, sie zeigt keine Bilder.
- Reines PHP ohne fremde Bibliotheken und ohne Datenbank

Entstanden beim Löschzug Engers der Feuerwehr Neuwied.

## Inhalt

- [bilderarchiv](#bilderarchiv)
  - [Inhalt](#inhalt)
  - [1. Vorher klären](#1-vorher-klären)
  - [2. Lokal ausprobieren](#2-lokal-ausprobieren)
  - [3. Auf dem Server installieren](#3-auf-dem-server-installieren)
  - [4. Microsoft 365 anbinden](#4-microsoft-365-anbinden)
    - [4.1 Site anlegen](#41-site-anlegen)
    - [4.2 App registrieren](#42-app-registrieren)
    - [4.3 App für die Site freischalten](#43-app-für-die-site-freischalten)
    - [4.4 Eintragen und testen](#44-eintragen-und-testen)
  - [5. Alarm anbinden](#5-alarm-anbinden)
  - [6. Betrieb](#6-betrieb)
  - [7. Fehlersuche](#7-fehlersuche)
  - [Projektstruktur](#projektstruktur)
  - [Sicherheit und Lizenz](#sicherheit-und-lizenz)

## 1. Vorher klären

**Datenschutz.** Einsatzbilder zeigen oft Betroffene, Kennzeichen oder Wohnungen.
Klärt mit eurer Wehrleitung und dem Träger der Feuerwehr, wer fotografieren darf,
wer das Archiv sehen darf, wie lange Bilder aufbewahrt werden und wann sie vom
privaten Handy zu löschen sind. Diese Software nimmt euch das nicht ab.

**Microsoft 365.** Microsoft bietet gemeinnützigen Organisationen kostenlose und
vergünstigte Lizenzen an. Staatliche Stellen sind ausgeschlossen, daher kommt am
ehesten ein als gemeinnützig anerkannter Förderverein in Frage. Auch für die
Frage, wer eine Lizenz bekommen darf, gibt es Regeln. Maßgeblich sind die
[Bedingungen von Microsoft](https://www.microsoft.com/de-de/nonprofits/eligibility).
Ohne Microsoft 365 funktioniert die App mit lokalem Speicher.

**Voraussetzungen**

- Webserver mit PHP ab 8.1 und den Modulen `curl`, `exif`, `fileinfo`, `mbstring`
- eine aus dem Internet erreichbare Adresse mit HTTPS
- für Microsoft 365: ein Konto mit Administratorrechten

## 2. Lokal ausprobieren

```bash
cp config.example.php config.php
php -r "echo password_hash('EURE-PIN', PASSWORD_DEFAULT), PHP_EOL;"   # -> pin_hash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"                     # -> geheimnis
```

Beide Werte in `config.php` eintragen und `url` auf `http://localhost:8080` setzen. Dann:

```bash
php bin/einsatz_neu.php "Testeinsatz"
php -d upload_max_filesize=50M -d post_max_size=55M -S localhost:8080 -t public
```

Mit `'speicher' => 'lokal'` landen die Bilder in `data/archiv`.

## 3. Auf dem Server installieren

Beispiel für Debian mit nginx und PHP-FPM:

```bash
sudo apt install nginx php-fpm php-curl php-mbstring
sudo git clone https://github.com/LZEngersNeuwied/bilderarchiv.git /var/www/bilderarchiv
cd /var/www/bilderarchiv
sudo cp config.example.php config.php      # danach anpassen
sudo chown -R www-data:www-data data
sudo chown root:www-data config.php
sudo chmod 640 config.php

sudo cp nginx/bilderarchiv.conf.example /etc/nginx/sites-available/bilderarchiv.conf
# die mit ANPASSEN markierten Zeilen ändern
sudo ln -s /etc/nginx/sites-available/bilderarchiv.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Worauf es ankommt:

- **Document-Root ist `public/`.** `config.php`, `data/` und `src/` dürfen nicht über das Web erreichbar sein.
- **Reverse-Proxy**: Der Webserver muss die echte Adresse aus `X-Forwarded-For` übernehmen, sonst sperren zehn falsche PINs alle Nutzer gemeinsam aus. Die Beispielkonfiguration enthält das. Zeitlimits am Proxy auf 300 Sekunden stellen.
- **Uploadgröße:** `public/.user.ini` gilt für PHP-FPM. Bei mod_php die Werte in der `php.ini` setzen.
- **PIN:** mindestens 6, besser 8 Stellen. Die Sperre gilt nur pro IP-Adresse.

## 4. Microsoft 365 anbinden

Das Archiv liegt am besten in einer eigenen SharePoint-Site. Dann bekommt die App
nur Zugriff auf diese eine Site, und das Archiv hängt nicht an einem persönlichen
Konto.

### 4.1 Site anlegen

1. `https://EUERTENANT-admin.sharepoint.com` öffnen > **Aktive Websites** >
   **Erstellen** > **Teamwebsite**. Name „Einsatzbilder“, Datenschutz „Privat“.
   `EUERTENANT` steht in der Adresse eures OneDrive:
   `https://EUERTENANT-my.sharepoint.com`.
2. Die Site im Browser öffnen und unter **Dokumente** den Ordner `Einsatzbilder`
   anlegen. Vorhandene Jahresordner kommen dort hinein.

Mitglied der Site wird nur, wer das ganze Archiv sehen darf. Zum Hochladen braucht
niemand Zugriff auf SharePoint.

### 4.2 App registrieren

1. Entra Admin Center > **App-Registrierungen** > **Neue Registrierung**, Name
   „Bilderarchiv“. Mandanten-ID und Anwendungs-ID (Client) notieren.
2. **API-Berechtigungen** > Microsoft Graph > **Anwendungsberechtigungen** >
   `Sites.Selected`, dann **Administratorzustimmung** erteilen.
3. **Zertifikate & Geheimnisse** > neuer Clientschlüssel. Den **Wert** kopieren,
   nicht die ID. Das Ablaufdatum in den Kalender eintragen: Danach geht ohne
   neuen Schlüssel nichts mehr.

### 4.3 App für die Site freischalten

Im [Graph Explorer](https://developer.microsoft.com/graph/graph-explorer) als
Administrator anmelden. Über das Profilbild > **Consent to permissions** der
Berechtigung `Sites.FullControl.All` zustimmen, dann ab- und wieder anmelden.

Site-ID abfragen (`id`, drei Teile mit Kommas, vollständig übernehmen):

```
GET https://graph.microsoft.com/v1.0/sites/EUERTENANT.sharepoint.com:/sites/Einsatzbilder
```

App freischalten, erwartet wird `201 Created`:

```
POST https://graph.microsoft.com/v1.0/sites/SITE-ID/permissions

{
  "roles": ["write"],
  "grantedToIdentities": [{
    "application": { "id": "CLIENT-ID", "displayName": "Bilderarchiv" }
  }]
}
```

Bibliothek abfragen, die `id` ist die `drive_id`:

```
GET https://graph.microsoft.com/v1.0/sites/SITE-ID/drive?$select=id,name,webUrl
```

Zum Schluss die Zustimmung zu `Sites.FullControl.All` mit **Unconsent** wieder
zurückziehen. Die Freischaltung der App bleibt bestehen.

### 4.4 Eintragen und testen

In `config.php` die vier IDs eintragen, `'speicher' => 'graph'` setzen und prüfen,
dass `pfad` dem angelegten Ordner entspricht. Dann:

```bash
sudo -u www-data php bin/einsatz_neu.php "Testeinsatz"
```

Den Testordner danach löschen, sonst zählt er bei der nächsten Nummer mit.

## 5. Alarm anbinden

`alarm.php` legt bei jedem Aufruf den nächsten Einsatzordner an. Dafür in
`config.php` einen `alarm_schluessel` eintragen, erzeugt wie `geheimnis`, aber mit
eigenem Wert.

```
POST https://bilder.example.org/alarm.php
x-api-key: SCHLÜSSEL
Content-Type: application/json

{"alarm_id": "eindeutige-id", "zeit": 1798807441}
```

- `alarm_id`: 8 bis 64 Zeichen aus Buchstaben, Ziffern, `-` und `_`. Wiederholt der
  Absender eine Meldung mit derselben ID, entsteht kein zweiter Ordner.
- `zeit`: Alarmzeitpunkt als Unix-Zeit in Sekunden, höchstens einen Tag alt
- Antwort: `201` mit neuem Ordner, `200` bei bekannter `alarm_id`. Bei `5xx` sollte
  der Absender es später erneut versuchen.

Test:

```bash
curl -X POST https://bilder.example.org/alarm.php -H 'x-api-key: SCHLÜSSEL' \
  -H 'Content-Type: application/json' \
  -d "{\"alarm_id\":\"test-$(date +%s)\",\"zeit\":$(date +%s)}"
```

Bei uns sendet [elaserver](https://github.com/LZEngersNeuwied/elaserver) (ab Version 1.3) die Meldung, ausgelöst durch den Alarmmonitor. Jedes andere System, das einen POST-Request absetzen kann, geht genauso. Ohne Alarmanbindung legt ihr die Ordner von Hand oder mit `bin/einsatz_neu.php` an.

## 6. Betrieb

- **Nummern:** Die nächste Nummer ist immer die höchste vorhandene des Jahres plus eins, Lücken werden nicht gefüllt. Gezählt werden Ordner, die mit genau drei Ziffern beginnen, auch `007 Brand Lagerhalle`.
- **Umnummerieren:** den Ordner einfach umbenennen. Datum und Link bleiben erhalten.
- **Datum und Stichwort** stehen in der Datei `einsatz.txt` im jeweiligen Einsatzordner und lassen sich dort von Hand ändern, zum Beispiel direkt in SharePoint:

  ```
  Datum: 01.01.2027 03:15
  Stichwort: Brand 2
  ```

  Die Uhrzeit darf fehlen. Ohne Stichwort nimmt die App den Text hinter der Nummer im Ordnernamen. Tragt keine Namen oder Adressen ein, die Angaben sieht jeder mit der PIN. Die Reihenfolge in der Auswahl richtet sich immer nach der Nummer, nicht nach dem Datum.
- **Von Hand angelegte Ordner** erscheinen zuerst mit ihrem Anlagedatum. Sobald sie in der Auswahl stehen, legt die App die `einsatz.txt` als Vorlage hinein.
- **Dateinamen:** `Aufnahmezeit_Name_Prüfsumme.jpg`. Dieselbe Datei derselben Person wird nicht doppelt gespeichert.
- **Videos:** MP4 und MOV bis `max_video_mb` (Standard 2000, `0` schaltet Videos ab). Sie werden in Teilen von 5 MB übertragen und nach einem Funkloch fortgesetzt, solange die Seite offen bleibt. Zwischenstände liegen in `data/videos/` und werden nach drei Tagen beim nächsten Videoupload entfernt.
- **Neue PIN:** `pin_hash` ändern. Alle Handys müssen sich dann neu anmelden.
- **Update:** `sudo git pull`. `config.php` und `data/` bleiben unberührt.

## 7. Fehlersuche

Die App zeigt Nutzern nur allgemeine Meldungen. Der Grund steht im Log des
Webservers:

```bash
sudo grep bilderarchiv /var/log/nginx/bilderarchiv.error.log | tail
```

| Meldung | Ursache |
|---|---|
| `Datenordner … nicht beschreibbar` | `data/` gehört nicht dem PHP-Benutzer (`www-data`) |
| `undefined function curl_init()` | PHP-Modul `curl` fehlt, danach PHP-FPM neu starten |
| `Anmeldung bei Microsoft 365: HTTP 401` | Clientschlüssel falsch oder abgelaufen; oft wurde die ID statt des Werts kopiert |
| `Ordner … lesen: HTTP 403` | Site nicht für die App freigeschaltet (Abschnitt 4.3) |
| `Archivordner „…“ öffnen: HTTP 404` | Der Ordner aus `pfad` existiert nicht |
| 502 Bad Gateway | Socket in `fastcgi_pass` passt nicht, siehe `ls /run/php/` |
| 413 | nginx begrenzt die Uploadgröße (`client_max_body_size`) |

Beim Einrichten von Microsoft 365:

- **`AADSTS50020` im Admin Center:** Ihr seid im falschen Mandanten gelandet. Die
  Adresse aus 4.1 in einem privaten Browserfenster öffnen.
- **`itemNotFound` bei der Site-Abfrage:** Die Site gibt es noch nicht, oder sie
  heißt anders. `GET …/sites?search=Einsatzbilder` zeigt die tatsächliche Adresse.
- **`403` beim POST:** Die Zustimmung aus 4.3 fehlt, oder das Konto ist kein
  Websiteadministrator.
- **Leere Liste bei `/drives`:** Die Site einmal im Browser öffnen und kurz warten.

## Projektstruktur

```
public/                  Document-Root: Oberfläche, Upload, Alarmannahme
src/                     Archivlogik, Speicheranbindung, PIN-Zugang
bin/einsatz_neu.php      Einsatzordner von Hand anlegen
nginx/                   Beispielkonfiguration
config.example.php       Vorlage für config.php
data/                    Laufzeitdaten, nicht im Repo
```

## Sicherheit und Lizenz

Sicherheitslücken bitte vertraulich melden, siehe [SECURITY.md](SECURITY.md).

[MIT-Lizenz](LICENSE), Nutzung ohne Gewähr. Änderungen stehen im
[CHANGELOG](CHANGELOG.md).
