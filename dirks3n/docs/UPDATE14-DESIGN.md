# Update 14 (Version 36): Design-Korrektur – Anleitung

Dieses Update ändert **nur das Aussehen und die Anzeige**:
- keine Datenbank-Änderung, keine Migration, keine Daten werden gelöscht;
- `config.php` bleibt, wie sie ist.

## Hochladen (FTP)

1. **Sicherheitshalber vorher:** In der App unter **Profil → Daten → Sicherung** eine Sicherung anlegen. Oder im KAS unter **Datenbanken → phpMyAdmin → Exportieren**.
   Nötig ist das nicht, weil keine Tabelle geändert wird.
2. Die ZIP auf dem Computer entpacken.
3. Per FTP die Ordner `public/` und `private/src/` sowie `private/tests/` und `docs/` **in den gleichen Ordner** wie bisher hochladen. „Überschreiben“ bestätigen.
   - **Nicht** hochladen bzw. nicht überschreiben: `private/config.php`. Diese Datei ist in der ZIP auch nicht enthalten.
   - Neu dabei: `public/assets/css/design.css`, `private/tests/bereitschaft.php`, `docs/DESIGN-AUDIT.md`.
4. Auf dem iPhone die App öffnen. Sie lädt die neue Version 36 von selbst. Falls nicht: App ganz schließen (nach oben wischen) und neu öffnen.

## Prüfen (2 Minuten)

- **Heute:**
  - Der Ring ist ein ganzer Kreis, die Zahl steht in der Mitte.
  - Unter dem Ring stehen HRV, Ruhepuls und Schlaf mit Einheit, jeweils mit „über/unter deinem Schnitt“.
  - Tippen auf die Karte öffnet die Erklärung.
- **Plan-Karte:** Oben steht die Kategorie (z. B. „LAUFEN“), darunter der Name ohne Minuten. Die Minuten stehen nur im Chip, z. B. „45 Min. Lauf + 30 Min. Rahmen“.
- **Unten:** Der letzte Text ist ganz sichtbar, nichts verschwindet unter der Tab-Leiste.
- **Körper:** Die Bereitschaft zeigt dieselbe Zahl wie auf Heute.
- **Optional:** Selbsttest unter Profil → System. Oder per SSH: `php private/tests/bereitschaft.php` sollte „16/16 bestanden“ ausgeben.

## Zurück zur alten Version

Die Dateien der vorherigen ZIP (Update 12+13) wieder hochladen. Danach `public/assets/css/design.css` löschen. Daten sind nicht betroffen.
