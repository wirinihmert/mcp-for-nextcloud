<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# RC4 – Vertrauensvolle Zusammenarbeit und Deck-Erweiterungen

**Stand 31.12.2026:** RC4, Version 1.7.3. Kandidaten-CI, kontrollierte Installation, gezielte Live-Erprobung und funktionale Anwenderabnahme erfolgreich. [PR #3](https://github.com/wirinihmert/mcp-for-nextcloud/pull/3) ist gemergt. Keine allgemeine Freigabe für den Vorstandsbetrieb; offene technische Nachweise bleiben separat bestehen.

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

## Abnahme auf der Nextcloud-Zielinstanz mit NC-TEST

Die [releaseübergreifende Umgebungsstruktur und Abnahmeregeln](wir-release-abnahme.md) gelten auch für RC5 und folgende Releases, solange der Betreiber keine Änderung der Topologie bestätigt.

Es existiert eine einzige als Produktivinstanz vorgesehene Nextcloud-Installation, die sich noch nicht im regulären Vorstandsbetrieb befindet. Eine separate Testinstallation existiert nicht.

NC-TEST bezeichnet den separaten Nextcloud-Testbenutzer `nc-test` mit eigener OAuth-Verbindung, expliziten MCP-Berechtigungen und eigenem Testboard. Die Isolation erfolgt auf Benutzer-, Berechtigungs- und Ressourcenebene, nicht auf Ebene der Anwendung, der Datenbank oder der Serverinfrastruktur. App-Updates, Migrationen, Konfigurationsänderungen und Wiederherstellungen können die gesamte Instanz betreffen.

Live-Abnahmen erfolgen erst nach erfolgreichen CI- und Paketprüfungen sowie ausdrücklich freigegebener, kontrollierter Installation. Funktionale Live-Schreibtests werden ausschließlich mit NC-TEST auf ausdrücklich freigegebenen Testressourcen durchgeführt. Eine fachliche Anwenderabnahme mit regulärem Benutzer auf regulären Ressourcen ist davon zu trennen und gesondert freizugeben.

Negative Berechtigungsprüfungen müssen den Schutz nicht freigegebener Ressourcen und anderer Benutzeridentitäten nachweisen; keine Schreibproben mit Auswirkungen auf fremde oder reguläre Daten. Tests mit potenziell instanzweiten Auswirkungen, realer Fault Injection oder absichtlich inkompatiblen App-Versionen erfolgen in geeigneten isolierten CI-/Integrationsumgebungen, nicht auf der gemeinsam genutzten Zielinstanz. Nicht live durchgeführte Prüfungen werden mit ihrem tatsächlichen Prüfnachweis dokumentiert; fehlende Nachweise bleiben ausdrücklich offen.

Folgende Prüfkriterien gelten unverändert:

1. Upgrade von RC3 prüfen: V3 bleibt aus; alte Freigabe genügt nicht. V3 bewusst aktivieren.
2. Direkt Erstellung, Bearbeitung, Bewegung, Labels, Kommentare, Status, Klassifizierung, weitere erlaubte Operationen testen. Explizite Vorschau und normale Bestätigung gegenprüfen.
3. Fehlende Berechtigungen (MCP/nativ), fremdes privates Board, Scope, Ausschlüsse, Kartenschutz, anderer Benutzer und widerrufene OAuth-Verbindung prüfen. V3 deaktivieren und erneute Direkt-Ausführung prüfen.
4. Farbe setzen, ändern, zurücksetzen, weglassen; erneut lesen und native Darstellung prüfen. Berechtigung und alte Deck-Version gegenprüfen.
5. Sammlung vollständig verifizieren; fehlerhaftes Ziel, doppeltes Label, Änderung zwischen Plan und Ausführung sowie Abbruch nach Teilfehler prüfen. Erfolgs-/Fehleransicht in ChatGPT iOS prüfen.
6. Paketprovenienz, exakten Kandidaten-Commit, SHA-256, Kompatibilität, reguläres Backup Gate und Rollback-Bereitschaft vor jeder Installation oder Aktualisierung prüfen und dokumentieren. Bestehende geprüfte Deployment-Recovery-/Kompensationsmechanismen und versionierte Artefakte bleiben erhalten. Keine zusätzlichen anlassbezogenen Datensicherungen allein wegen des Eingriffs; bei fehlendem oder unklarem Backup-Nachweis oder laufendem Backup Eingriff verschieben und Betreiber informieren. Jede Installation auf der einzigen Zielinstanz benötigt eine ausdrückliche Betreiberfreigabe, unabhängig vom anschließend verwendeten Testkonto. Der Rückweg muss die Konsistenz von App-Versionen, Konfiguration und Datenbankschema berücksichtigen. Bei zusätzlichen App-Updates oder Migrationen genügt ein Austausch des MCP-App-Verzeichnisses allein nicht zwingend für einen vollständigen Rollback. Wiederherstellungen benötigen eine gesonderte Betreiberfreigabe.

## Abnahmeprotokoll vom 31.12.2026

Installierter und getesteter [Candidate `0fc65702a3984eeaa8fb0002fc713aecfa2ce34f`](https://github.com/wirinihmert/mcp-for-nextcloud/commit/0fc65702a3984eeaa8fb0002fc713aecfa2ce34f), Version 1.7.3. Die drei finalen Candidate-Workflows wurden nachgelesen:

| Workflow | Nachweis | Ergebnis |
| --- | --- | --- |
| Tests | [52972488732](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52972488732) | 15/15 PASS |
| Integration | [52972488815](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52972488815) | 25/25 PASS |
| Package inkl. Provenienz | [52972609662](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52972609662) | 2/2 PASS |

Gesamt: **42/42 PASS**. Kontrollierte Installation und gezielte Live-Erprobung mit NC-TEST auf separatem Testboard PASS gemäß Arbeitsprotokoll. Kein vollständiger isolierter Restore nach RC4; keine reale Fault Injection auf der gemeinsamen Instanz.

Die separat freigegebene funktionale Anwenderabnahme mit regulärem Benutzer laut Betreiberbericht vom 31.12.2026: V3 bewusst aktiviert, 58/58 Karten vollständig bearbeitet, 32 Labels insgesamt, 174 Labelzuweisungen, 58 Kartenfarben; abschließender Readback bestätigt die Änderungen. Strukturierte iOS-Erfolgsquittungen wurden positiv beobachtet. Keine serverseitigen Einzelbestätigungen; ungefähr vier bis fünf ChatGPT-seitige Werkzeugfreigaben, Ursache nicht abschließend belegt. Die funktionale Abnahme ist keine allgemeine Freigabe für den Vorstandsbetrieb.

Nach gesonderter Betreiberfreigabe in main gemergt ([Mergecommit `584e4a0af959c12991b5494a30c9aa2554b4d45d`](https://github.com/wirinihmert/mcp-for-nextcloud/commit/584e4a0af959c12991b5494a30c9aa2554b4d45d)); keine Dateiänderungen gegenüber Candidate, kein erneutes Deployment.

Offene Nachweise und dokumentierte Einschränkungen:

- Gezielter Live-Nachweis des V3-Widerrufs steht separat aus; kein RC5-Komfortthema.
- Vollständige isolierte Wiederherstellung nach RC4 nicht nachgewiesen.
- Bei der damaligen RC4-Installation wurde eine lokale Rückfallsicherung dokumentiert; der reguläre Backup-Gate-Nachweis war in den gelieferten Ausgaben nicht vollständig belegt. Dies ändert nicht die für künftige Eingriffe verbindliche Backup-Regel.
- Main-CI-Nachlauf zum Dokumentationszeitpunkt nicht abgeschlossen: [Package](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52983989062) PASS, [Tests](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52983988966) laufen, [Integration](https://github.com/wirinihmert/mcp-for-nextcloud/actions/runs/52983989023) wartet.

Maßgeblich für die detaillierte Betriebshistorie, Abweichungen, Live-/CI-Prüfgrenzen und Rückfallbedingungen ist das [zentrale Arbeitsprotokoll NC-MCP-04](https://github.com/wirinihmert/wir-documentation/blob/main/handbuch/arbeit/nc-mcp-04.md). Die [übergreifende Arbeitsvereinbarung zu Backup und Abnahme](https://github.com/wirinihmert/wir-documentation/blob/main/operations/ai-assisted-work.md) bleibt maßgeblich.
