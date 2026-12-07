# dirks3n auf ALL-INKL installieren – Schritt für Schritt

Dauer: ca. 45 Minuten. Du brauchst:
- deine Zugangsdaten für das **ALL-INKL-Kundenmenü (KAS)**: <https://kas.all-inkl.com>
- ein FTP-Programm, z. B. **FileZilla** (kostenlos: <https://filezilla-project.org>)
- einen Texteditor (Windows: Notepad++ · Mac: TextEdit im Modus „Reiner Text“ oder VS Code)

> Tipp: Begriffe: **KAS** = Verwaltungsoberfläche von ALL-INKL. **FTP** = Dateien vom
> Computer auf den Server kopieren. **Datenbank** = Speicher für deine Messwerte.

Die Menüpunkte im KAS können je nach Tarif etwas anders heißen. Wenn du einen Punkt nicht
findest, such ihn über die Suche oben im KAS oder schreib mir den Namen, den du siehst.

---

## Schritt 1 – Zufällige Geheimnisse erzeugen

Du brauchst **drei lange, zufällige Zeichenketten** (Einrichtungs-Schlüssel, Kurzbefehl-Token, Cron-Schlüssel).

- Mac: Programm **Terminal** öffnen → `openssl rand -hex 24` eingeben → Enter. Dreimal wiederholen.
- Windows: In einem Passwort-Manager (z. B. Bitwarden, 1Password) ein Passwort mit 40 Zeichen,
  **nur Buchstaben und Zahlen** erzeugen. Dreimal.

Notiere sie kurz (z. B. in deinem Passwort-Manager). Sie kommen gleich in die Konfigurationsdatei.

---

## Schritt 2 – Datenbank anlegen

1. KAS → **Datenbanken** → **Neue Datenbank anlegen**.
2. Kommentar: `dirks3n`. Ein **Passwort** vergeben (lang, zufällig) und notieren.
3. Speichern. ALL-INKL zeigt dir jetzt den **Datenbanknamen** (z. B. `d0412345`).
   Bei ALL-INKL ist der **Benutzername gleich dem Datenbanknamen**.
4. In der Liste bei der neuen Datenbank auf **phpMyAdmin** klicken und mit Datenbankname + Passwort anmelden.
5. Links die Datenbank anklicken → oben Reiter **SQL**.
6. Die Datei `private/sql/schema.sql` in deinem Editor öffnen, **alles** kopieren, in das SQL-Feld einfügen → **OK**.
7. Links sollten jetzt **44 Tabellen** erscheinen, die mit `d3_` beginnen.
   (Neuinstallation: Es gibt keine einzelnen Update-Dateien mehr – `schema.sql` enthält alles.)
   **Update von einer älteren Version:** Die 13 neuen Tabellen fürs Lernen, die Wochenplanung und die
   Bewertungs-Versionen legt die App beim ersten Aufruf **selbst an** – du musst nichts in phpMyAdmin tun.

> **Du hattest schon eine ältere Version installiert?** Dann vorher in phpMyAdmin alle Tabellen mit
> `d3_` markieren → „Löschen“ (Drop). Danach `schema.sql` ausführen. Deine `config.php` bleibt gültig.
> Fitbit musst du danach einmal neu verbinden (Profil → Fitbit), der Verlauf wird automatisch neu geladen.

---

## Schritt 3 – Konfigurationsdatei ausfüllen

1. Im Projektordner `dirks3n/private/` die Datei `config.sample.php` **kopieren** und die Kopie
   **`config.php`** nennen.
2. `config.php` im Editor öffnen und ausfüllen:

| Eintrag | Was du einträgst |
|---|---|
| `db → name` und `db → user` | Datenbankname aus Schritt 2 (z. B. `d0412345`) |
| `db → password` | Datenbank-Passwort aus Schritt 2 |
| `db → host` | `localhost` lassen |
| `setup_key` | Geheimnis Nr. 1 |
| `ingest_token` | Geheimnis Nr. 2 |
| `cron_key` | Geheimnis Nr. 3 |
| `gemini_api_key` | Schlüssel aus Google AI Studio (Schritt 9, docs/GEMINI.md) |
| `encryption_key` | 64 Hex-Zeichen (`openssl rand -hex 32`) – für Fitbit-Tokens & Push-Schlüssel |
| `google → client_id / client_secret` | siehe docs/GOOGLE-HEALTH.md |
| `lyfta_api_key` | siehe docs/LYFTA.md |
| `google_webhook_secret` | optional, siehe docs/GOOGLE-HEALTH.md |
| `anthropic_api_key` | leer lassen (nur falls du statt Gemini Claude nutzt) |

3. Speichern. **Wichtig:** Die Anführungszeichen `'…'` müssen stehen bleiben.

---

## Schritt 4 – Dateien hochladen (FTP)

1. FTP-Zugangsdaten: KAS → **FTP** → dort steht dein FTP-Benutzer (z. B. `w0123456`) und der Server
   (z. B. `w0123456.kasserver.com`). Passwort ggf. dort neu setzen.
2. FileZilla → Datei → Servermanager → Neuer Server:
   - Protokoll: **FTP**, Verschlüsselung: **Explizites FTP über TLS erfordern**
   - Server, Benutzer, Passwort wie oben → Verbinden.
3. Auf dem Server (rechte Seite) bist du im Hauptverzeichnis deines Accounts. Lege dort den Ordner
   **`dirks3n`** an.
4. Lade von deinem Computer die **beiden Ordner `public` und `private`** in diesen Ordner hoch, sodass es so aussieht:

```
/dirks3n/
   ├── public/     (die App – nur dieser Ordner wird im Internet sichtbar)
   └── private/    (Konfiguration, Logik, Logs – NICHT sichtbar)
```

> Achtung: Versteckte Dateien mitkopieren: `public/.htaccess`, `public/.user.ini`, `private/.htaccess`.
> In FileZilla: Menü **Server → Anzeige versteckter Dateien erzwingen**.

---

## Schritt 5 – Subdomain anlegen und auf `public` zeigen lassen

1. KAS → **Domain** → **Subdomains** → **Neue Subdomain anlegen**.
2. Subdomain: `dirks3n`, Domain: `munzner.net`.
3. **Pfad / Zielverzeichnis:** `/dirks3n/public/` ← ganz wichtig, **nicht** `/dirks3n/`!
   Nur so bleibt `private` von außen unerreichbar.
4. **PHP-Version:** 8.2 oder neuer auswählen (falls die Option dort angeboten wird).
5. Speichern. Es kann bis zu einer Stunde dauern, bis die Subdomain erreichbar ist.

---

## Schritt 6 – HTTPS (SSL) einschalten

1. KAS → **Domain** → **Subdomains** → bei `dirks3n.munzner.net` auf **bearbeiten** (bzw. Reiter **SSL**).
2. **SSL-Schutz** aktivieren → **Let's Encrypt** wählen (kostenlos) → speichern.
3. Falls angeboten: **„SSL erzwingen“ / HTTPS-Weiterleitung** und **HSTS** aktivieren.
   (Die App leitet zusätzlich selbst auf HTTPS um.)
4. Test: <https://dirks3n.munzner.net> öffnen → Schloss-Symbol im Browser.

---

## Schritt 7 – Benutzer anlegen

1. <https://dirks3n.munzner.net/setup.php> öffnen.
2. **Einrichtungs-Schlüssel** = Geheimnis Nr. 1, Benutzername und ein **starkes Passwort (mind. 12 Zeichen)** eingeben.
3. „Benutzer anlegen“. Danach ist `setup.php` automatisch gesperrt.
4. <https://dirks3n.munzner.net> öffnen und anmelden.
5. Unter **Profil → Server** prüfen: PHP-Version OK, Max. Laufzeit 60 s OK, HTTPS aktiv OK.

> Wenn „Max. Laufzeit“ nicht 60 s zeigt: Die Datei `public/.user.ini` wirkt erst nach ca. 5 Minuten.
> Bleibt es dabei, kannst du den Wert im KAS bei den **PHP-Einstellungen** der Subdomain setzen
> (`max_execution_time = 60`). Die App funktioniert aber auch mit 30 s – KI-Aufrufe brechen
> dann in seltenen Fällen ab, und es greifen die Regeln.

---

## Schritt 8 – App aufs iPhone holen

1. Auf dem iPhone in **Safari** <https://dirks3n.munzner.net> öffnen und anmelden.
2. Teilen-Symbol (Quadrat mit Pfeil) → **„Zum Home-Bildschirm“** → Hinzufügen.
3. dirks3n startet jetzt wie eine normale App im Vollbild. Du bleibst 30 Tage angemeldet.

---

## Schritt 9 – KI-Schlüssel (Google Gemini, kostenlos)

Anleitung: **[GEMINI.md](GEMINI.md)**. Kurz: aistudio.google.com → „Get API key“ → in neuem Projekt
erstellen → Schlüssel in `config.php` bei `gemini_api_key` eintragen → hochladen → in der App
**Profil → KI-Coach → Verbindung testen**.

> Den Schlüssel **nie** ins Frontend, in Chats oder in Git. Er liegt nur in `private/config.php`.

---

## Schritt 10 – Cronjob einrichten (alle 5 Minuten)

Ein einziger Cronjob erledigt alles. Bei jedem Aufruf prüft dirks3n selbst, was fällig ist:
Fitbit-Schnellabruf (alle 5 Min.), kompletter Fitbit-Abruf (stündlich), Lyfta (alle 15 Min.),
Kalender (stündlich), Tagesplan, Gewohnheits-Erinnerungen, Monatsbericht (am 1.), Aufräumen (nachts).

**Empfohlen: cron-job.org (kostenlos, alle 5 Minuten möglich)**
1. <https://cron-job.org> → kostenloses Konto anlegen → **Cronjob erstellen**.
2. Titel `dirks3n`, URL: `https://dirks3n.munzner.net/cron.php?key=GEHEIMNIS-NR-3`
3. Ausführung: **Alle 5 Minuten**.
4. Unter „Erweitert“: Timeout **30 Sekunden**, Benachrichtigungen nur **bei Fehlschlag**.
5. Speichern → „Test-Lauf“ → Antwort enthält Zeilen wie „Fitbit (schnell): …“.

**Alternative ALL-INKL-KAS:** Tools → Cronjobs → gleiche URL. Je nach Tarif geht dort oft nur
stündlich – das funktioniert auch, die Daten sind dann eben nur stündlich aktuell
(plus „Jetzt aktualisieren“ in der App).

> Der Cron-Schlüssel steht in der URL. Behandle die URL wie ein Passwort.

---

## Schritt 11 – Kalender verbinden (nur lesend)

**iPhone/iCloud-Kalender:**
1. iPhone → App **Kalender** → unten **Kalender** → beim gewünschten Kalender auf **(i)**.
2. **Öffentlicher Kalender** einschalten → **Link teilen…** → **Kopieren**.
3. Achtung: Jeder, der diesen Link kennt, kann die Termine sehen. Gib ihn nirgendwo anders ein.

**Google Kalender:**
1. Am Computer <https://calendar.google.com> → Zahnrad → **Einstellungen** → links deinen Kalender.
2. Ganz unten **„Privatadresse im iCal-Format“** kopieren.

Dann in dirks3n → **Profil → Externe Kalender** den Link einfügen (ein Link pro Zeile) → **Kalender jetzt laden**.

---

## Schritt 12 – Kurzbefehl für Apple Health

Siehe **[KURZBEFEHL.md](KURZBEFEHL.md)** (bringt u. a. deine Strava-Läufe über Apple Health in die App).

---

## Schritt 13 – Fitbit, Lyfta, Mitteilungen

- Fitbit Charge 6: **[GOOGLE-HEALTH.md](GOOGLE-HEALTH.md)**
- Lyfta (Krafttraining): **[LYFTA.md](LYFTA.md)**
- iPhone-Mitteilungen (Erinnerungen, Coach, Monatsbericht): App **vom Home-Bildschirm** öffnen →
  Profil → **Mitteilungen aktivieren** → erlauben → „Test senden“. Klappt ab iOS 16.4.
  Details und Habits/Yoga: **[MODULE.md](MODULE.md)**

---

## Typische Grenzen von Shared Hosting (und was das für dich heißt)

| Grenze | Wo sie dich betrifft | Lösung in dirks3n |
|---|---|---|
| PHP-Laufzeit (oft 30 s) | KI-Aufrufe dauern 5–20 s | `.user.ini` setzt 60 s; die KI-Anfrage bricht nach 55 s ab und dann greifen die Regeln |
| Keine dauerhaften Prozesse | Nichts läuft „im Hintergrund“ | Cronjob alle 5 Minuten (cron-job.org) + Webhook + „Jetzt aktualisieren“ |
| Upload-Größe | Fotos (spätere Module) | Fotos werden auf dem iPhone auf ca. 1024 px verkleinert, Limit 10 MB |
| Arbeitsspeicher | große Datenmengen | Daten werden in Blöcken gespeichert; 256 MB reichen locker |
| Cron-Anzahl je Tarif | Häufigkeit | Ein einziger Cronjob erledigt alles |

## Sicherheit – was bereits eingebaut ist

- Passwort-Hashing mit Argon2id (oder bcrypt), Sperre nach 5 Fehlversuchen pro 15 Minuten.
- Sitzungs-Cookie: `Secure`, `HttpOnly`, `SameSite=Strict`; CSRF-Schutz für alle Änderungen.
- HTTPS-Zwang + HSTS, strenge Content-Security-Policy, keine Fremd-Skripte (Chart.js liegt lokal).
- `private/` liegt außerhalb des Web-Verzeichnisses und ist zusätzlich per `.htaccess` gesperrt.
- Datenempfang und Cron nur mit geheimem Token/Schlüssel; Vergleich zeitkonstant.
- Der Service Worker speichert **keine** Gesundheitsdaten zwischen.

## Updates einspielen

Neue Versionen: einfach die geänderten Dateien per FTP überschreiben. **`private/config.php` nie überschreiben.**
Falls sich die Datenbank ändert, liefere ich ein kleines SQL-Update mit.

Nach einem Update zeigt das iPhone manchmal noch die alte Oberfläche (Zwischenspeicher):
App einmal komplett schließen und neu öffnen – beim zweiten Start ist die neue Version da.
