<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# NC-MCP – Vertrauensvolle Zusammenarbeit V2 (RC3-Kandidat)

Entwicklungsstand auf Basis von RC2. Keine Betriebsfreigabe. Die bisherige Bindung an
eine einzelne OAuth-Grant-ID und eine einzelne Board-ID entfällt. Es werden keine
neuen Dienste, Benutzer, Tabellen, Hintergrundjobs oder Zugriffstoken benötigt.

## Einrichtung

In der administrativen MCP-Berechtigungsmatrix unter dem jeweiligen Benutzer die
Deck-Zelle öffnen. Unter **Zusammenarbeit** das Häkchen **Vertrauensvolle Zusammenarbeit**
setzen bzw. entfernen. Die Änderung wird sofort gespeichert; sie kann durch erneutes
Umschalten zurückgenommen werden. Standardmäßig ist das Häkchen aus. Die RC2-Regel
wird bewusst nicht automatisch übernommen, da V2 einen größeren Geltungsbereich hat.
Die separate Verwaltung in „Clients und Verbindungen“ entfällt; OAuth-Verbindungen
können dort wie bisher einzeln widerrufen werden.

Die Einstellung gilt für den Benutzer und das Modul, dauerhaft über alle gültigen
MCP-OAuth-Anmeldungen dieses Benutzers hinweg. Neue Logins und Tokenrotation erfordern
keine erneute Einstellung. Widerrufene oder ungültige Tokens werden weiterhin abgelehnt.
Native und MCP-Berechtigungen, eingeschränkte Board-Scopes, globale Ausschlüsse,
Kartenschutz und native Zugangskontrollen bleiben unverändert.

## Geltungsbereich des Deck-Piloten

Direkt möglich sind auf allen durch MCP-Ressourcenscope, Ausschlüsse und native
Deck-Schreibrechte zugelassenen Boards: eigenen privaten, eigenen geteilten und
empfangenen Boards. Es gibt keine eigene Board-Vertrauensliste.

| Werkzeug | Direkt zugelassene Argumente außer execution_mode |
|---|---|
| deck_create_card | stackId, title, optional description |
| deck_edit_card | cardId, aktuelles lastModified, title und/oder description |
| deck_move_card | cardId, stackId (Ziel), expectedStackId (Quelle), aktuelles lastModified |

Fristen, explizite Reihenfolge, Label- und Zuweisungsoperationen, archivierte oder
gelöschte Karten, Karten mit bestehenden Zuweisungen, boardübergreifende Verschiebungen,
Verschiebungen zwischen einer Erledigt-Spalte und einer anderen Liste, Löschungen
und alle übrigen Werkzeuge bleiben im regulären Bestätigungsablauf. Die Einstellung
ändert keine Berechtigungen. Eine nur lesend freigegebene Karte oder Liste ist nicht
beschreibbar. Auch bei bestätigten Aufrufen werden unzulässige Ressourcen abgelehnt.

Bei einem regulären, nicht direkt zugelassenen Schreibaufruf auf einem empfangenen
Board gilt weiterhin die eigenständige Rückfrage `confirm_shared`. Der Server lässt
nur den konkreten, aktuell zugelassenen direkten Aufruf durch dieses Gate, ohne
künstlich ein Bestätigungsargument zu setzen. Geteilte Inhalte bleiben für ihre
berechtigten Empfänger sichtbar, auch wenn sie in einer direkten Operation entstehen.

Deck sortiert beim Verschieben alle aktiven Karten in der Zielliste neu. Sind durch
die vorhandene Kartenschutzkonfiguration Karten dieser Liste geschützt, wird die
Verschiebung bei einem betroffenen Kartenschutz generell abgelehnt (auch bei explizit
bestätigten Aufrufen). Die generische Ablehnung nennt keine geschützte Karte.
Dateien, Kontakte und andere Module werden erst nach eigener Implementierung und
Abnahme für vertrauensvolle Zusammenarbeit angeboten.

## Technik

Administrations- und CSRF-geschützte GET-/PUT-Routen unter /api/collaboration
akzeptieren UID und Modul (derzeit ausschließlich deck). Die Einstellung wird als
versionierter JSON-Wert im bestehenden Nextcloud-Benutzerkonfigurationsspeicher
(mcp, wir_collaboration_v2_deck) abgelegt. Alte RC2-AppConfig-Werte sind weder
Fallback noch Migrationsquelle. Mit einer neuen Revision pro Änderung, einer
benutzerspezifischen Sperre und Compare-and-set werden konkurrierende Einstellungen
abgewiesen. Fehler oder unbekannte Zustände erlauben keine direkte Ausführung.
Enable und tatsächlicher Direktversuch werden ohne Tokens oder Kartentext protokolliert.
Ein fehlgeschlagener Audit vor dem Schreiben verhindert die Direktausführung.

Der Client muss zusätzlich execution_mode: "direct" ohne confirm anfordern.
confirm: false bleibt eine Vorschau; die Kombination mit confirm: true wird abgelehnt.
Bei einem zurückgegebenen Plan ist weiterhin die Zustimmung einzuholen. Die
client-eigene Genehmigungsentscheidung bleibt unverändert. Kein Schreibtool wird
als lesend gekennzeichnet.

Die tatsächliche Ausführung prüft unmittelbar vor dem nativen Aufruf die Freigabe,
Revision, Board, Karten-/Listenstatus und Argumente erneut; bei einer zweiten oder
abweichenden Schreiboperation wird der Effekt abgelehnt. Die tatsächliche
OAuth-Grant-ID wird im Audit protokolliert, aber nicht mit der Freigabe verglichen.
Eine erfolgreiche direkte Quittung enthält authorizationMode: "direct".
Bei unklaren Ergebnissen den Ist-Zustand prüfen, nicht automatisch wiederholen.

## Abnahme vor Installation

- Vollständige PHP-/Frontend-/Package- und Regressionstests der bestehenden CI.
- In einer kontrollierten Umgebung: Häkchen aus -> Vorschau, Häkchen an -> Karte
  anlegen, bearbeiten und innerhalb eines Boards verschieben.
- Zweites zulässiges Board und neuer gültiger OAuth-Grant desselben
  Benutzers: direkte Ausführung ohne neue Einstellung.
- Eigenes geteiltes und empfangenes beschreibbares Board: direkte Ausführung.
  Empfangenes nur lesbares Board, anderer Benutzer ohne Vertrauen, ausgeschlossene
  oder nicht zugelassene Boards und deaktivierte Einstellung: kein direkter Effekt.
- Verschiebung in/aus einer Erledigt-Spalte: Bestätigung; geschützte Zielnachbarkarten:
  generische Ablehnung ohne native Sortierung, auch bei expliziter Reihenfolge.
- Gruppen- und Teamfreigaben: dieselben nativen EDIT-Prüfungen; in der Zielversion
  mit realen Freigaben separat durchprüfen.
- Widerruf, fehlerhafte Konfiguration, gleichzeitige Verwaltungsänderung und
  fehlgeschlagener Audit: sicherer Abbruch bzw. Vorschau.
- RC2-Rollback: Die V2-Einstellung wird nicht ausgewertet; die RC2-Regel ist separat
  zu prüfen, bevor eine alte Version wieder in Betrieb genommen wird.

Native Deck-APIs stellen keine atomare Compare-and-Swap-Operation über Rechte,
Freigaben und Kartenstatus bereit. Gleichzeitige native Änderungen zwischen der
letzten Prüfung und dem Schreibaufruf sind daher nicht vollständig ausgeschlossen.
Dies gilt auch für den Kartenschutz bei nativer Sortierung. Die Zeitmarke
`lastModified` hat nur Sekundenauflösung; sie ist kein atomarer Versionszähler.
Die bestehende Ressourcenrichtlinie bleibt eine Momentaufnahme je MCP-Aufruf.
Die bestehende Bestätigung über confirm ist eine Client-Konvention und kein
unabhängiger Nachweis einer menschlichen Freigabe.
