<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# WIR IN IHMERT – Releaseübergreifende Umgebungsstruktur und MCP-Abnahme

**Stand 31.12.2026 – Ausgangsbasis für RC5 und alle folgenden MCP-Releases.** Vor Beginn eines neuen Release-Arbeitspakets aktuellen Git- und Betriebsstand anhand der [zentralen Nextcloud-Dokumentation](https://github.com/wirinihmert/wir-documentation/blob/main/handbuch/anwendungen/nextcloud.md) abgleichen. Diese Umgebungsannahme gilt bis zu einer ausdrücklich dokumentierten Änderung der Topologie; insbesondere keine zweite Testinstallation voraussetzen.

## Tatsächliche Umgebungen und Grenzen

| Ebene | Stand | Abgrenzung |
| --- | --- | --- |
| DEV / CI | Git-Entwicklungsbranch, automatisierte Tests, isolierte Integrationsumgebungen und Paketworkflow | Keine produktiven Vereinsdaten verwenden; risikobehaftete Fehler- und Upgrade-Szenarien hier prüfen. |
| Nextcloud-Zielinstanz | Eine einzige Produktivinstanz, derzeit noch nicht im regulären Vorstandsbetrieb | Gemeinsame Nextcloud-/Deck-/MCP-App, Datenbank, Konfiguration und Serverinfrastruktur; Instanzänderungen wirken potenziell auf alle Benutzer. |
| NC-TEST | Separater Benutzer `nc-test` derselben Instanz mit eigener OAuth-Verbindung, expliziten MCP-Berechtigungen und eigenem Testboard | Benutzer-, Berechtigungs- und Ressourcenisolation, keine technische Testinstallation und keine isolierte Wiederherstellungsumgebung. |
| Reguläre Benutzer | Eigene Identitäten und OAuth-Verbindungen auf derselben Instanz | Fachliche Anwenderabnahme nur gesondert freigegeben; keine allgemeinen Testschreibrechte auf reguläre Ressourcen. |

Der Betriebsstand und die installierten Versionsstände stehen im zentralen Betriebshandbuch; der Release-Kandidat und die tatsächlich geprüften Versionen werden je Release festgehalten. Für RC4 siehe [RC4-Abnahmedokumentation](wir-vertrauensmodus-rc4.md).

## Vorgehen für das nächste Release

1. **Ausgangslage:** Aktuellen Git-Stand, installierte App-/Nextcloud-/Deck-Versionen, PHP-/Datenbankkompatibilität, aktuelle Topologie und offene Nachweise vor Entwicklungsbeginn prüfen. Vorhandene Testidentität und Verbindung wiederverwenden; keine zusätzliche Instanz oder Verbindung ohne begründete und ausdrückliche Betreiberentscheidung einplanen.
2. **Entwicklung und CI:** Neue Funktionen sowie relevante Regressionen und negative Sicherheitsfälle prüfen. Alte/inkompatible Versionen, reale Fault Injection und instanzweite Risikoszenarien nur in geeigneten isolierten CI-/Integrationsumgebungen testen. Kein Abschwächen der Gates oder Rechteprüfung.
3. **Kandidat:** Exakten Commit, vollständige grüne CI, Paketprovenienz, SHA-256, Kompatibilität und Integrität nachweisen. Merge-Freigabe, Installationsfreigabe und fachliche Abnahme getrennt dokumentieren; grünes CI oder ein Merge ist keine automatische Deployment-Freigabe.
4. **Instanzweiter Eingriff:** Aktuelles reguläres Backup Gate, Recovery-Bereitschaft und Rückweg vor dem Eingriff bestätigen. Bei fehlendem oder unklarem Nachweis oder laufendem Backup Eingriff verschieben und Betreiber informieren. Keine zusätzlichen anlassbezogenen Backups allein wegen der Änderung; bestehende geprüfte Deployment-Recovery-/Kompensationsmechanismen und versionierte Artefakte bleiben erhalten. Wartungsfenster, auftretende Migrationen und alle betroffenen Apps berücksichtigen. Installation und Wiederherstellung jeweils nur mit ausdrücklicher Betreiberfreigabe; keine automatische Installation.
5. **Gezielte Live-Erprobung:** Nach gesundem Instanzzustand mit NC-TEST ausschließlich auf separaten, ausdrücklich berechtigten Testressourcen prüfen. Keine Schreibprobe auf fremde oder reguläre Daten. Die Sicherheitsgrenzen (OAuth, MCP-Grants, native ACL, Ressourcenscope, Ausschlüsse und Kartenschutz) einschließlich Widerruf, soweit relevant, erhalten und nachweisen. V3 oder Nachfolgevertrauen niemals stillschweigend aktivieren; Vorschau und Bestätigung bleiben wirksam. Ungewisse Schreibresultate zuerst lesen, nicht blind wiederholen.
6. **Fachliche Anwenderabnahme:** Nur separat freigegeben mit regulärem Benutzer und den dafür freigegebenen Ressourcen. Erfolgreicher Anwenderlauf bedeutet keine allgemeine Freigabe des Vorstandsbetriebs.
7. **Abschluss:** CI-, Paket-, Live-, Anwender- und Wiederherstellungsnachweis getrennt bezeichnen; Abweichungen, nicht live geprüfte Fälle und offene Nachweise nicht als PASS werten. Rückweg muss konsistente Versionen von Nextcloud-Apps, Konfiguration und Datenbankschema berücksichtigen; ein reiner Verzeichnistausch genügt bei Migrationen oder weiteren App-Updates nicht zwingend. Nach Merge ggf. Main-CI nachprüfen, keine automatische Neuinstallation.

## Je Release festhalten

- Ausgangsstand und aktuelle Umgebungsstruktur; genaue Versionsstände und Kandidaten-/Merge-Commit.
- CI-/Paketnachweise, Backup Gate, geplanter Rückweg, Freigaben und verantworteter Ausführungszeitpunkt.
- Tatsächlich geprüfte Sicherheits- und Funktionspfade, pass/fail/offen mit Prüfumgebung und Beleg.
- Getrennte Freigaben für Code/Merge, Installation, Anwenderabnahme und allgemeinen Betrieb.
- Bekannte Abweichungen, offene Nachweise und nächste Schritte, insbesondere aus dem vorherigen Release.

Die [übergreifenden Arbeitsgrundsätze für Backup, Recovery und verhältnismäßige Abnahme](https://github.com/wirinihmert/wir-documentation/blob/main/operations/ai-assisted-work.md) bleiben maßgeblich. Eine Änderung der Testtopologie, der Berechtigungsgrenzen oder der Betriebsfreigabe wird explizit dokumentiert; die Ein-Instanz-Struktur ist keine Ausnahme von Sicherheits-, Backup-, Integritäts- oder Recovery-Anforderungen.
