<!--
SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# NC-MCP-04.02 / 04.03 – Vertrauensmodus (Entwicklungspilot)

Basis: `1.7.2-wir-rc1`, Commit `8166400b315488d80bfa1ddb7ac4aaa027197df9` einschließlich PDF-Parser-Sicherheitsfix. Entwicklungsbranch, noch keine Betriebsfreigabe. Die bewusst eng begrenzte Pilotkonfiguration ist in der vorhandenen MCP-Verbindungsverwaltung verfügbar (04.03). Standardmäßig deaktiviert. Es gibt keine neuen Dienste, Benutzer, Tabellen, Hintergrundjobs oder zusätzlichen Zugriffstoken.

## Geltungsbereich

Die vorhandene MCP- und native Nextcloud-Berechtigungsprüfung bleibt in allen Pfaden zwingend. Für genau eine vorhandene OAuth-Verbindung (UID, Client-ID, Grant-ID, Erstellungszeit) und genau ein eigenes, nicht freigegebenes Deck-Board können folgende Operationen einzeln zugelassen werden:

| Werkzeug | Direkt zugelassene Argumente außer `execution_mode` |
|---|---|
| `deck_create_card` | `stackId`, `title`, optional `description` |
| `deck_edit_card` | `cardId`, `lastModified` aus aktuellem Lesen, `title` und/oder `description` |
| `deck_move_card` | `cardId`, `stackId` (Ziel), `expectedStackId` (Quelle), `lastModified` aus aktuellem Lesen |

Fristen, explizite Reihenfolge, Label- und Zuweisungsoperationen, archivierte oder gelöschte Karten, Karten mit bestehenden Zuweisungen, weitere Boards, Freigaben, Löschungen und alle übrigen Werkzeuge bleiben im regulären Ablauf. Das gilt auch für Routinen, E-Mail, Kontakte und Kalender. Fehlende, fehlerhafte oder nicht passende Konfiguration erlaubt niemals Direktausführung. Basic- und native Session-Anmeldungen ohne das entsprechende MCP-OAuth-Grant bleiben im bisherigen Ablauf. Bei jedem Aufruf werden die Zugangsdaten normal geprüft; die OAuth-Tokenrotation behält die Grant-Identität, eine neue Einwilligung muss erneut autorisiert werden.

## Konfigurieren (erst nach technischer Freigabe)

1. Mit einem Nextcloud-Administratorkonto die **MCP for Cloud → Clients und Verbindungen**-Einstellungen öffnen.
2. In der Liste **Aktive Verbindungen** die konkrete OAuth-Verbindung auswählen und **Deck-Vertrauensmodus** anklicken. Die Verbindung wird anhand UID, Client-ID, Grant-ID und Erstellungszeit eindeutig gebunden. Die Oberfläche darf keine anderen Benutzer impersonieren oder deren private Boards lesen.
3. Die numerische Board-ID aus der Deck-Adresse eingeben und die gewünschten drei Aktionen einzeln auswählen. Alle Kontrollkästchen sind in einer neuen Regel standardmäßig aus. Nur ein eigenes, nicht freigegebenes Board ist zulässig; dies wird beim tatsächlichen Schreibzugriff unter dem jeweiligen Nutzer geprüft.
4. **Vertrauenseinstellungen speichern** und den ausdrücklichen Verwaltungsdialog bestätigen. Die Anzeige nennt die konfigurierte Verbindung, Board-ID und Operationen. Konfiguriert bedeutet nicht, dass die bestehenden Rechte oder die Prüfungen beim Aufruf bestanden sind.
5. **Vertrauensmodus deaktivieren** entfernt die Freigabe. Um eine andere Verbindung zu konfigurieren, muss die bisherige Regel zunächst deaktiviert werden. Ein widerrufener oder neu angemeldeter OAuth-Grant übernimmt keine alte Regel. Eine noch gespeicherte Regel kann auch nach dem Widerruf der Verbindung deaktiviert werden.

Die Freigabe erfolgt ausschließlich über die administrativen, CSRF-geschützten GET-/PUT-Routen `/api/deck-trust`; weder persönliche Einstellungen noch MCP-Tools können sie verändern. Vor dem Speichern wird die Identität des nicht abgelaufenen Grant-Datensatzes erneut gelesen (ohne Hashes oder Token); nur die normale OAuth-Authentifizierung entscheidet, ob ein Aufruf tatsächlich zulässig ist. Die Serverkonfiguration enthält keine Zugangstoken. Gespeichert wird ein einzelner versionierter Eintrag im existierenden Nextcloud-AppConfig von `mcp` (`wir_deck_trust`). Die frühere Systemkonfiguration `mcp_wir_deck_trust` aus dem nie installierten Backend-Piloten wird absichtlich nicht übernommen und niemals als Fallback verwendet.

Administrationsänderungen werden unter einem vorhandenen Nextcloud-Locking-Provider serialisiert. Ein geänderter oder widerrufener Stand hat eine neue Revisionskennung; veraltete Browser-Eingaben werden mit 409 abgewiesen, auch wenn zwischenzeitlich derselbe Inhalt wieder gespeichert wurde. Die Oberfläche verifiziert den tatsächlichen gespeicherten Stand und verlangt bei einem Konflikt/Fehler explizites Neuladen. Fehler beim Lesen oder ungültige Daten erlauben keine Direktausführung. Ein ungültiger JSON-Eintrag kann in der Oberfläche deaktiviert werden; bei einem unlesbaren AppConfig-Backend oder falschem Datentyp muss die Administration die Ursache beheben. Bei Unsicherheit über einen gespeicherten Zustand kann die betroffene OAuth-Verbindung widerrufen werden, wodurch ihre Zugangstoken nicht mehr authentifizieren.

## Ausführung

Der Client muss zusätzlich `execution_mode: "direct"` anfordern; das bloße Weglassen von `confirm` führt wie bisher zur Vorschau. `confirm: false` bleibt eine Vorschau, die Kombination mit `confirm: true` wird abgelehnt. Wenn eine direkte Ausführung nicht autorisiert ist, folgt eine normale Vorschau oder eine Ablehnung; sie darf nicht automatisch als bestätigt wiederholt werden. Die separate Bestätigungsentscheidung des MCP-Clients bleibt völlig unverändert. Kein Schreibwerkzeug wird als lesend deklariert.

Beispiel für einen ausdrücklich vom Benutzer gewünschten Auftrag:

```json
{"stackId":10,"title":"MCP-Anbindung verproben","description":"Erste Karte im Entwicklungsboard","execution_mode":"direct"}
```

Der tatsächliche Write-Gateway kontrolliert den aktiven Pilotkontext einschließlich aktueller Revisionskennung, die Board-ID, die Eigentümerschaft, die vollständigen ACL-Zeilen und, bei Änderungen, den aktuellen Kartenstatus erneut; er verweigert zusätzliche native Schreiboperationen. Pro zugelassenem Schreibversuch entsteht vor dem nativen Aufruf ein Logeintrag mit Tool, Grant-, Board- und Objekt-ID, ohne Kartentext oder Token. Wenn diese Protokollierung fehlschlägt, wird nicht geschrieben. Eine normale direkte Ergebnisquittung enthält `authorizationMode: "direct"`; bei mehrdeutiger Quittung weiterhin den gespeicherten Zustand prüfen, nicht automatisch wiederholen.

## Abnahme vor der Installation

- Lokal: neue positive und negative Tests; bestehende Rechte-, Modul-, OAuth-, Protokoll-, Golden- und Architekturverträge; Package-/Frontend-Prüfung. Geänderte Golden-Dateien enthalten ausschließlich die beabsichtigte Änderung an drei Werkzeugschemata, Initialisierungsanweisung, Deck-Hilfe, DI-Registrierung und zwei Administrationsrouten. Frontend-Prüfung umfasst den ausgelieferten Bundle-Build sowie positive und negative Tests der Verwaltungsoberfläche.
- Live: Trial-only-Paket installieren bei deaktiviertem Pilot; Basisfunktion und Health prüfen. Verbindung/Board eindeutig kontrollieren. Freigabe über die Oberfläche setzen; eine Karte anlegen, bearbeiten und innerhalb des Boards verschieben. Danach Regel entfernen, erneuten Aufruf als Vorschau verifizieren. Negativtest auf abweichendem Board und bei nicht passender Verbindung, keine Lösch- oder Mailoperation auslösen.
- Weitere Ausbaustufe: echte Integration/Abnahme, gegebenenfalls mehrere explizit abgegrenzte Regeln und geteilte Boards nur nach separater Sicherheitsanalyse; erst danach automatisierte Git-Issue-Synchronisierung inklusive eigener Idempotenz.

**Grenzen:** Native Deck-APIs stellen keine atomare Compare-and-Swap-Operation über Rechte, Boardfreigaben und Kartenstatus bereit. Gleichzeitige native Änderungen zwischen der letzten Prüfung und dem Schreibaufruf sind daher nicht vollständig ausgeschlossen; der Pilot ist nur für ein privates Board in der kontrollierten Erprobung vorgesehen. Die bestehende Bestätigung über den booleschen Parameter `confirm` ist weiterhin eine Client-Konvention und kein unabhängiger Nachweis einer menschlichen Freigabe. Client-eigene Genehmigungen werden nicht beeinflusst.
