<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# RC4 – Vertrauensvolle Zusammenarbeit und Deck-Erweiterungen

**Entwicklungsstand**, keine Produktivfreigabe. Kandidatenversion 1.7.3.

## Vertrauensmodus V3

In der MCP-Administration wird die Zusammenarbeit für einen konkreten Nextcloud-Benutzer und das Modul Deck ausdrücklich aktiviert. V3 speichert eine eigene Einstellung (`wir_collaboration_v3_deck`); eine RC3/V2-Freigabe autorisiert keine RC4-Schreibvorgänge. Auch eine alte Administrationsoberfläche kann V3 nicht aktivieren. Vorhandene V2-Daten bleiben für einen kontrollierten Rollback erhalten.

Der Modus autorisiert serverseitig alle bereits durch MCP-Berechtigungen zugelassenen Schreibwerkzeuge des Moduls, einschließlich gemeinsam genutzter Ressourcen und Löschoperationen. Er gilt für alle authentifizierten OAuth-Verbindungen dieses Benutzers, auch bei künftig veränderten MCP-Berechtigungen. Er ersetzt keine OAuth-Anmeldung, keine MCP-Freigabe, keine native Deck-ACL, keine Ressourcenauswahl und keinen Ausschluss oder Schutz einer Karte. Andere Module können nicht aktiviert werden.

Der Client muss einen vom Benutzer gewünschten Vorgang ausdrücklich mit `execution_mode: "direct"` anfordern; `confirm: false` bleibt eine Vorschau, `confirm: true` darf nicht mit dem Direktmodus kombiniert werden. Ohne gültige V3-Autorisierung folgt der normale Bestätigungspfad. Der Server bindet die Ausführung an einen frisch berechneten Plan, prüft die Freigabe und ihre Revision sowie die Zugriffsrechte erneut und protokolliert vor dem nativen Schreibvorgang die Modulfreigabe. Interne Planparameter bedeuten keine fingierte Bestätigung durch den Benutzer. Bereits vom Client erzwungene Bestätigungen lassen sich serverseitig nicht entfernen.

## Deck

- `deck_create_card` und `deck_edit_card`: optional `color` (sechs Hex-Ziffern, optional #). Nicht gesetzt = vorhandene bzw. Standardfarbe beibehalten; `null` = zurücksetzen. Nur mit nativer Deck-Kartenfarbunterstützung, sonst wird abgelehnt. Keine zusätzliche Farbberechtigung.
- `deck_create_labels`: bis zu 60 eindeutige Labels auf einem Board; optional eigene Farbe; bestehende Label-Berechtigung.
- `deck_classify_cards`: bis zu 60 unterschiedliche Karten und maximal 300 Zuordnungsänderungen; vorhandene Bearbeitungsberechtigung. Andere Labels bleiben erhalten.
- Sammeloperationen prüfen alle Ziele vorab, verwenden die bestehenden Einzelhandler und verifizieren jedes Ergebnis durch Lesen. Sie sind nicht atomar. Ein Fehler oder ungewisses Ergebnis stoppt weitere Änderungen. `verified`, `failed`, `uncertain`, `not_attempted` unterscheiden verifizierte, abgelehnte, ungewisse und nicht begonnene Schritte. Nicht blind erneut ausführen.
- Ergebnisdarstellung: Label-Quittungen enthalten Titel und Farbe; Sammelergebnisse zeigen Status je Ziel. Textantworten sind keine nicht verfügbaren Karten.

## Abnahme auf NC-TEST (isolierte Installation)

Erst nach grünen CI- und Paketprüfungen, mit separatem Testboard und nachgewiesener Testinstallation, nicht auf der Produktionsinstanz:

1. Upgrade von RC3 prüfen: V3 bleibt aus; alte Freigabe genügt nicht. V3 bewusst aktivieren.
2. Direkt Erstellung, Bearbeitung, Bewegung, Labels, Kommentare, Status, Klassifizierung, weitere erlaubte Operationen testen. Explizite Vorschau und normale Bestätigung gegenprüfen.
3. Fehlende Berechtigungen (MCP/nativ), fremdes privates Board, Scope, Ausschlüsse, Kartenschutz, anderer Benutzer und widerrufene OAuth-Verbindung prüfen. V3 deaktivieren und erneute Direkt-Ausführung prüfen.
4. Farbe setzen, ändern, zurücksetzen, weglassen; erneut lesen und native Darstellung prüfen. Berechtigung und alte Deck-Version gegenprüfen.
5. Sammlung vollständig verifizieren; fehlerhaftes Ziel, doppeltes Label, Änderung zwischen Plan und Ausführung sowie Abbruch nach Teilfehler prüfen. Erfolgs-/Fehleransicht in ChatGPT iOS prüfen.
6. Paketprovenienz, SHA-256, Backup und Rollback vor Freigabe dokumentieren. Eine produktive Installation benötigt eine eigene Freigabe.
