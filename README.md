# WP Schulungen

Ein deutschsprachiges WordPress-Plugin für Online- und Präsenzschulungen mit öffentlicher Anmeldung und einem Monatskalender im Backend.

- Terminliste mit Bild, Kurzbeschreibung, Platzbelegung und optionalem Banner
- Einzel- und Gruppenanmeldung mit einer eigenen E-Mail-Adresse pro Person und Termin
- Cloudflare Turnstile als Bot-Schutz
- Bestätigungsmails mit Kalenderdownload (`.ics`), online mit Einwahllink und vor Ort mit Anschrift
- WordPress-Mailversand oder optional SMTP für Schulungsmails
- Teilnehmerlisten und eine eigene WordPress-Berechtigung für die Schulungsverwaltung
- Optionaler Schulungsverteiler mit E-Mail-Bestätigung und Abmeldelink

## Installation

1. Über **Code → Download ZIP** den Quellcode herunterladen. In WordPress **Plugins → Plugin hinzufügen → Plugin hochladen** wählen und die ZIP-Datei installieren und aktivieren.
2. Unter **Schulungen → Einstellungen** die Turnstile-Schlüssel für die eigene Domain hinterlegen. Ohne Schlüssel sind keine Online-Anmeldungen möglich. Dort lässt sich auch der Mailversand konfigurieren und testen.
3. Im Monatskalender eine Schulung anlegen und für die Schulungsliste veröffentlichen. Für einen Präsenztermin Name und Anschrift des Veranstaltungsorts eingeben. Termine verwenden `Europe/Berlin`.
4. Den Block **Schulungstermine** oder den Shortcode `[schulungen_termine]` in eine Seite oder einen Beitrag einfügen. Für die Liste mit Banner `[schulungen_termine banner="yes"]` verwenden.

Administratoren können die Berechtigung **Schulungen verwalten** im WordPress-Profil anderer Benutzer vergeben. Der Backend-Link in der Terminliste erscheint nur für angemeldete Benutzer mit dieser Berechtigung.

Unter **Schulungen → Schulungsverteiler** können Administratoren die standardmäßig ausgeschaltete Funktion aktivieren, Adressen einsehen oder manuell einen Bestätigungslink verschicken. Nur bestätigte Adressen werden über neu veröffentlichte Termine benachrichtigt. Der Versand läuft im Hintergrund über WP-Cron; das Abschalten blendet die Anmeldung aus und verwirft offene Benachrichtigungen.

**Voraussetzungen:** WordPress 6.3 oder neuer, PHP 7.4 oder neuer und eine InnoDB-fähige Datenbank.

## Unterstützung

Wenn dir das Plugin hilft: [Spendier mir einen Kaffee ☕](https://buymeacoffee.com/worklessit).

## Lizenz

GPL-2.0-or-later. Siehe [LICENSE](LICENSE).
