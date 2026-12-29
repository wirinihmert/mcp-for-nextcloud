<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# NC-MCP-04.02 – Vertrauensmodus (Entwicklungspilot)

Basis: `1.7.2-wir-rc1`, Commit `8166400b315488d80bfa1ddb7ac4aaa027197df9` einschließlich PDF-Parser-Sicherheitsfix. Entwicklungsbranch, noch keine Betriebsfreigabe. Die Oberfläche bleibt zunächst unverändert; die bewusst eng begrenzte Pilotkonfiguration erfolgt über die Nextcloud-Systemkonfiguration. Es gibt keine neuen Dienste, Benutzer, Tabellen, Hintergrundjobs oder zusätzlichen Zugriffstoken.

## Geltungsbereich

Die vorhandene MCP- und native Nextcloud-Berechtigungsprüfung bleibt in allen Pfaden zwingend. Für genau eine vorhandene OAuth-Verbindung (UID, Client-ID, Grant-ID, Erstellungszeit) und genau ein eigenes, nicht freigegebenes Deck-Board können folgende Operationen einzeln zugelassen werden:

| Werkzeug | Direkt zugelassene Argumente außer `execution_mode` |
|---|---|
| `deck_create_card` | `stackId`, `title`, optional `description` |
| `deck_edit_card` | `cardId`, `lastModified` aus aktuellem Lesen, `title` und/oder `description` |
| `deck_move_card` | `cardId`, `stackId` (Ziel), `expectedStackId` (Quelle), `lastModified` aus aktuellem Lesen |

Fristen, explizite Reihenfolge, Label- und Zuweisungsoperationen, archivierte oder gelöschte Karten, Karten mit bestehenden Zuweisungen, weitere Boards, Freigaben, Löschungen und alle übrigen Werkzeuge bleiben im regulären Ablauf. Das gilt auch für Routinen, E-Mail, Kontakte und Kalender. Fehlende, fehlerhafte oder nicht passende Konfiguration erlaubt niemals Direktausführung. Basic- und native Session-Anmeldungen ohne das entsprechende MCP-OAuth-Grant bleiben im bisherigen Ablauf. Bei jedem Aufruf werden die Zugangsdaten normal geprüft; die OAuth-Tokenrotation behält die Grant-Identität, eine neue Einwilligung muss erneut autorisiert werden.

## Konfigurieren (erst nach technischer Freigabe)

Der Administrator ermittelt zunächst die exakte UID, Client-ID, numerische Grant-ID und die Unix-Erstellungszeit der gewünschten Verbindung aus der bestehenden MCP-Verbindungsverwaltung (deren JSON-Lesemodell liefert `uid`, `client.id`, `id`, `createdAt`). Die Board-ID stammt aus Deck. Keine Anzeigenamen verwenden. Die Freigabe ist bewusst serverseitig; MCP selbst stellt dafür kein schreibendes Werkzeug bereit.

Beispiel mit **fiktiven Werten**, niemals unverändert übernehmen:

```json
{"uid":"alice","clientId":"https://example.test/mcp-client","grantId":5,"createdAt":1700000000,"boardId":1,"tools":["deck_create_card","deck_edit_card","deck_move_card"]}
```

Der Nextcloud-Systemkonfigurationsschlüssel `mcp_wir_deck_trust` erhält dieses JSON **als String** (z. B. über `occ config:system:set mcp_wir_deck_trust --type=string --value='<JSON>'` unter dem vorhandenen Nextcloud-Betriebsbenutzer). Ohne diesen Schlüssel ist der Pilot deaktiviert. Zur Abschaltung: `occ config:system:delete mcp_wir_deck_trust`. Die Konfiguration enthält keine Zugangstoken.

## Ausführung

Der Client muss zusätzlich `execution_mode: "direct"` anfordern; das bloße Weglassen von `confirm` führt wie bisher zur Vorschau. `confirm: false` bleibt eine Vorschau, die Kombination mit `confirm: true` wird abgelehnt. Wenn eine direkte Ausführung nicht autorisiert ist, folgt eine normale Vorschau oder eine Ablehnung; sie darf nicht automatisch als bestätigt wiederholt werden. Die separate Bestätigungsentscheidung des MCP-Clients bleibt völlig unverändert. Kein Schreibwerkzeug wird als lesend deklariert.

Beispiel für einen ausdrücklich vom Benutzer gewünschten Auftrag:

```json
{"stackId":10,"title":"MCP-Anbindung verproben","description":"Erste Karte im Entwicklungsboard","execution_mode":"direct"}
```

Der tatsächliche Write-Gateway kontrolliert den aktiven Pilotkontext, die Board-ID, die Eigentümerschaft, die vollständigen ACL-Zeilen und, bei Änderungen, den aktuellen Kartenstatus erneut; er verweigert zusätzliche native Schreiboperationen. Pro zugelassenem Schreibversuch entsteht vor dem nativen Aufruf ein Logeintrag mit Tool, Grant-, Board- und Objekt-ID, ohne Kartentext oder Token. Wenn diese Protokollierung fehlschlägt, wird nicht geschrieben. Eine normale direkte Ergebnisquittung enthält `authorizationMode: "direct"`; bei mehrdeutiger Quittung weiterhin den gespeicherten Zustand prüfen, nicht automatisch wiederholen.

## Abnahme vor der Installation

- Lokal: neue positive und negative Tests; bestehende Rechte-, Modul-, OAuth-, Protokoll-, Golden- und Architekturverträge; Package-/Frontend-Prüfung. Geänderte Golden-Dateien enthalten ausschließlich die beabsichtigte Änderung an drei Werkzeugschemata, Initialisierungsanweisung, Deck-Hilfe und dem zusätzlichen DI-Registrierungseintrag.
- Live: Trial-only-Paket installieren bei deaktiviertem Pilot; Basisfunktion und Health prüfen. Verbindung/Board eindeutig kontrollieren. Freigabe setzen; an einer Karte anlegen, bearbeiten und innerhalb des Boards verschieben. Danach Regel entfernen, erneuten Aufruf als Vorschau verifizieren. Negativtest auf abweichendem Board und bei nicht passender Verbindung, keine Lösch- oder Mailoperation auslösen.
- Weitere Ausbaustufe: eine granulare Verwaltungsoberfläche, Bedienung und Audit der Freigaben; erst danach automatisierte Git-Issue-Synchronisierung inklusive eigener Idempotenz.

**Grenzen:** Native Deck-APIs stellen keine atomare Compare-and-Swap-Operation über Rechte, Boardfreigaben und Kartenstatus bereit. Gleichzeitige native Änderungen zwischen der letzten Prüfung und dem Schreibaufruf sind daher nicht vollständig ausgeschlossen; der Pilot ist nur für ein privates Board in der kontrollierten Erprobung vorgesehen. Die bestehende Bestätigung über den booleschen Parameter `confirm` ist weiterhin eine Client-Konvention und kein unabhängiger Nachweis einer menschlichen Freigabe. Client-eigene Genehmigungen werden nicht beeinflusst.
