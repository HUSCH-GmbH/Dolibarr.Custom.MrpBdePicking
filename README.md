# MRPBDEPICKING FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## Features

### Picking list
Unter **MRP → Kommissionierliste** werden für die Stücklistenlinks nur die
Stücklistenköpfe der angezeigten Seite geladen, nicht die einzelnen
Stücklistenpositionen.

![Screenshot mrpbdepicking](img/screenshot_mrpbdepicking.png?raw=true)

### API / WEB Service

`GET /mrpbdepicking/mobdeobjects` benötigt das MRP-Leserecht (`mrp/read`)
und liefert für die BDE-Auftragsübersicht zwei unabhängige Statuswerte (`0`/`1`):

- `status_can_picking` (orange): Bei einem validierten oder laufenden Auftrag
  hat mindestens eine Produktposition mit Bestandsänderung eine positive Restmenge
  und verfügbaren Bestand. Wie bisher zählt positiver Bestand in einem beliebigen
  Lager. Leistungen zählen nicht.
- `status_can_produce` (grün): Bei einem validierten oder laufenden Fertigungsauftrag
  ist mindestens eine Tätigkeit nach den Regeln der Tätigkeitsliste startbereit,
  **oder** alle lagerrelevanten Produkte und Tätigkeiten sind abgeschlossen und
  mindestens eine Ausgabeposition hat noch eine offene Produktionsmenge.

Sind beide Aktionen möglich, stehen beide Werte auf `1`. Die Auftragsübersicht
bucht und reserviert nichts.

Für produzierbare Fertigungsaufträge verwendet der BDE-Connector
`sqlfilters=(readiness.status_can_produce:=:1) AND (t.status:in:1,2)`.
Der Filter wird vor der Paginierung angewendet. Eine leere Ergebnisseite
liefert HTTP 200 mit `[]`.

`GET /mrpbdepicking/mopickinglines` benötigt das MRP-Leserecht (`mrp->read`).
Der optionale Query-Parameter `mode` bestimmt die Auswahl:

| `mode` | Materialpositionen |
| --- | --- |
| `active` (Standard) | Offene, teilweise und vollständig kommissionierte Positionen aus validierten oder in Bearbeitung befindlichen Fertigungsaufträgen, unabhängig vom Bestand. |
| `actionable` | Aktive Positionen mit positiver Restmenge und positivem Bestand im vorgesehenen Entnahmelager. Teilbestand genügt; Bestand in anderen Lagern zählt nicht. |
| `all` | Alle Positionen aus `active` sowie vollständig kommissionierte Positionen aus abgeschlossenen Aufträgen. |

Die API liefert jede Materialposition einmal, keine einzelnen Verbrauchsbuchungen.
Vollständig kommissioniert bedeutet `qtytoconsum = 0` bei der konfigurierten
Lagermengenpräzision. Negative Restmengen zählen nicht als vollständig.
Entwürfe und stornierte Aufträge sind in allen Modi ausgeschlossen.

Als Entnahmelager gilt das Lager der Materialposition. Fehlt es, gilt das Lager
des Fertigungsauftrags, sofern `STOCK_CONSUMPTION_FROM_MANUFACTURING_WAREHOUSE`
aktiviert und ein Lager gesetzt ist. Andernfalls gilt das Standardlager des
Materialprodukts. Ohne Entnahmelager ist die Position nicht `actionable`.

`sqlfilters` gilt in allen Modi, etwa `(t.consumableproductrowid:=:2208)` für
das Materialprodukt mit ID `2208`. Die API wendet Modus und Filter vor der
globalen Sortierung (`sortfield`, `sortorder`) und Paginierung (`limit`,
`page`, beginnend bei `0`) an. Bei Gleichstand entscheidet die Positions-ID.
Ein ungültiger `mode` liefert HTTP 400, eine leere Ergebnisseite HTTP 404.

Der serverseitige Regressionstest läuft im Dolibarr-Testwebcontainer mit einer
SQLite-Datenbank im Speicher:

```sh
php test/phpunit/mopickinglines.php
```

![Screenshot mrpbdepicking](img/screenshot_mrpbdepicking_api.png?raw=true)

### Kommissionier- und Versandstatus für Kundenaufträge

Unter **MRP BDE Picking → Einstellungen → Entnahmelager für Kundenaufträge**
pro Mandant ein oder mehrere Lager auswählen, z. B. `EL` und `HL`, und in der
Zeile mit **Ändern** übernehmen. Die
Auswahl schließt deren Unterlager auf allen Ebenen ein, sofern sie für interne
Umbuchungen geöffnet sind. Das jeweilige Auftragslager selbst zählt nicht
als Entnahmequelle. Ein übergeordnetes Lager für Auftragslager (z. B. `CO`)
muss dafür nicht als Entnahmelager ausgewählt werden.

`GET /api/index.php/mrpbdepicking/orderavailability?limit=100&page=0` benötigt
`DOLAPIKEY` für ein internes Konto mit `commande/lire` und `stock/lire`. Die
Liste enthält freigegebene und im Versand befindliche Kundenaufträge mit
zugeordnetem Warenlager und mindestens einer lagergeführten Artikelposition.
Dienstleistungen, Freitext und nicht lagergeführte Artikel zählen nicht.
Die Aufträge sind nach ID sortiert. `limit` ist `1` bis `500` (Standard `100`),
`page` beginnt bei `0`. Eine leere Seite liefert `200` mit `[]`.

```json
[
  {
    "id": 123,
    "ref": "CO2601-0123",
    "status": 1,
    "warehouse_id": 45,
    "status_can_picking": 1,
    "status_can_send": 0,
    "thirdparty_name": "Müller & Söhne GmbH",
    "order_date": 1796169600,
    "delivery_date": null
  }
]
```

- `thirdparty_name`: Name des Geschäftspartners des Auftrags.
- `order_date` und `delivery_date`: Auftragsdatum und geplanter Liefertermin
  als Unix-Zeitstempel in Sekunden; nicht gesetzte Termine sind `null`.
- `status_can_picking`: Im Auftragslager fehlt mindestens ein Artikel, für
  den aus den Entnahmelagern mindestens eine Teilmenge umbuchbar ist.
- `status_can_send`: Es gibt noch offene Lagerartikel und ihr gesamter Bedarf
  ist durch das zugeordnete Auftragslager gedeckt. Unterlager des Auftragslagers
  zählen dafür nicht.

Validierte und abgeschlossene Sendungen mindern den Bedarf positionsgenau,
Versandentwürfe nicht. Mehrere offene Positionen desselben Artikels werden
zusammengezählt. Erfolgt die Lagerbuchung erst beim Abschließen der Sendung,
zählt der Bestand bereits validierter Sendungen nicht nochmals als verfügbar.
Der Abruf bucht und reserviert nichts. Beide Merkmale werden als Zahlen ausgegeben:
`1` für Ja, `0` für Nein. Beide können `0` sein.
Ungültige Seiten- oder Filterparameter liefern `400`, fehlende Leserechte `403`, eine
fehlende oder ungültige Lagerkonfiguration `409`.

#### Statusfilter für den BDE-Connector

Der Alias in `sqlfilters` lautet `availability`. Unterstützt werden
Gleichheitsfilter auf `availability.status_can_picking` und
`availability.status_can_send`. Die Werte sind `1` für ✓ (Ja) und `0` für
□ (Nein). Bei – den jeweiligen Ausdruck weglassen; ohne Ausdrücke den
Parameter weglassen. Sind beide Filter gesetzt, werden sie mit `AND` verknüpft.

Beispiele für den URL-dekodierten Wert von `sqlfilters`:

```text
(availability.status_can_picking:=:1)
(availability.status_can_send:=:0)
(availability.status_can_picking:=:0) AND (availability.status_can_send:=:1)
```

Die Filter gelten vor `limit` und `page`. Eine leere Trefferliste liefert
HTTP 200 mit `[]`. Für die Tab-Farben je Aktion separat mit `:=:1`,
`limit=1` und `page=0` abfragen, damit Treffer aus unterschiedlichen
Aufträgen berücksichtigt werden.

#### Entnahmelager für einen Kundenauftrag

`GET /api/index.php/mrpbdepicking/orders/{id}/picking-sources` liefert die
Entnahmemöglichkeiten für einen Kundenauftrag aus `orderavailability`. `{id}`
ist die numerische Auftrags-ID (`id` aus der Liste), nicht die Auftragsreferenz. Der Abruf
benötigt keinen Request-Body und verwendet dieselben Rechte (`commande/lire`
und `stock/lire` für ein internes Konto mit `DOLAPIKEY`), dieselbe Lagerkonfiguration
und dieselbe Bestandslogik. Das Auftragslager selbst wird nicht als Quelle angezeigt.

```json
{
  "id": 123,
  "warehouse_id": 45,
  "products": [
    {
      "product_id": 2208,
      "missing_qty": 5,
      "sources": [
        {"warehouse_id": 12, "warehouse_ref": "EL-01", "available_qty": 3},
        {"warehouse_id": 17, "warehouse_ref": "HL-02", "available_qty": 8}
      ]
    }
  ]
}
```

`warehouse_id` auf der obersten Ebene ist das Ziellager. Pro Artikel erscheint
die Fehlmenge im Ziellager (`missing_qty`) und je Entnahmelager der verfügbare
Bestand (`available_qty`). Dieser kann größer als die Fehlmenge sein. Für den
ersten Umbuchungsvorschlag höchstens den kleineren Wert verwenden; nach einer
Buchung den Abruf aktualisieren. Der Abruf bucht und reserviert nichts.
Ohne mögliche Entnahme liefert er `200` mit `"products": []`.
Ungültige numerische IDs liefern `400`, fehlende Leserechte `403`, nicht sichtbare oder
nicht in der Auftragsliste berücksichtigte Aufträge `404` und fehlende oder
ungültige Lagerkonfiguration `409`.

Der isolierte Regressionstest verwendet SQLite im Speicher:

```sh
php test/phpunit/orderavailability.php
```

### Tätigkeitsliste

Unter **MRP → Tätigkeitsliste** stehen die Leistungspositionen validierter und
laufender Fertigungsaufträge. Die Liste startet mit **Startbereit**. Weitere
Ansichten sind **Nächste je Auftrag** und **Alle Tätigkeiten**. Materialstatus,
Auftrag, Leistung und mehrere Workstations lassen sich unabhängig filtern.
Wie in der Kommissionierliste stehen die Filter im Tabellenkopf. Die
Spalten lassen sich ein- und ausblenden und über ihre Überschriften sortieren.
Auftrag und Artikelnummer verwenden die Dolibarr-Standardlinks mit Symbol
und Tooltip. Der Auftragslink führt zur Produktionsmaske, der Artikellink
bei vorhandenem Leserecht zur Artikelkarte. Die Liste bucht nichts.

Die Artikelreferenz und das geplante Enddatum stammen vom Fertigungsauftrag,
nicht von der Leistungsposition. Über die Spaltenauswahl können Benutzer mit
Artikelleserecht weitere Standard-Stammdaten und die für Artikellisten
freigegebenen Extrafelder des Zielartikels einblenden. Artikelreferenz,
geplantes Enddatum und gespeicherte Artikelfelder sind sortierbar.
Sonderansichten wie Fotos, aktuelle oder virtuelle Bestände und Preisstufen
werden nicht übernommen.

In der Liste und der API gilt eine Tätigkeit bereits bei einer positiven
Nettobuchung als abgeschlossen, auch wenn die Sollmenge noch nicht erreicht
ist. Maßgeblich ist die Dolibarr-Lagerpräzision. Eine vollständig
zurückgenommene Teilbuchung blockiert nachfolgende offene Tätigkeiten wieder.
Die Reihenfolge ergibt sich aus der Position im Auftrag, bei gleicher Position
aus der Positions-ID. Offene Vorgänger blockieren auch dann, wenn sie
weggefiltert wurden. Startbereit ist der nächste offene Schritt
bei vollständig kommissioniertem Material, ohne kommissionierpflichtiges
Material oder wenn in der Leistung **MRP - Tätigkeit ohne Material möglich**
aktiviert ist. Die Ausnahme überspringt nur die Materialprüfung.

Material zählt als vollständig kommissioniert, wenn für jede lagerrelevante
Materialposition die Restmenge bei der Dolibarr-Lagerpräzision null ist.
Lagerbestand allein zählt nicht. Die Workstation kommt von der Auftragsposition;
ohne Zuordnung bleibt sie in der ungefilterten Liste sichtbar.

### Tätigkeits-API für BDE

`GET /mrpbdepicking/moactivities` benötigt einen internen Benutzer mit
MRP-Leserecht (`mrp/read`). Ohne Parameter werden alle Tätigkeiten aktiver
Fertigungsaufträge zurückgegeben, einschließlich abgeschlossener Tätigkeiten.

| Parameter | Werte |
| --- | --- |
| `workstation_ids` | Optionale kommagetrennte positive IDs, z. B. `4,7`. Eine passende Workstation genügt. Ohne Parameter auch nicht zugeordnete Tätigkeiten. |
| `view` | `all` (Standard), `next` (nächste je Auftrag), `ready` (startbereit) |
| `material` | `all` (Standard), `complete`, `open`, `not_required` |
| `limit`, `page` | Seitengröße `1`–`500` (Standard `100`), nullbasierte Seitennummer (Standard `0`) |
| `include_product_details` | `0` (Standard) oder `1`. Mit `1` zusätzlich Standard-Stammdaten und freigegebene Extrafelder des Zielartikels. Benötigt Artikelleserecht (`product/read`). |

Die Antwort ist ein JSON-Array. Je Eintrag enthält es `id` (eindeutige
Auftragspositions-ID), `manufacturing_order` (`id`, `ref`), `position`,
`service` (`id`, `ref`, `label`), `planned_qty`, `booked_qty`, `activity_status`
(`ready`, `waiting_predecessor`, `waiting_material`, `completed`),
`material_status` (`complete`, `open`, `not_required`), `without_material`
(Boolean), `planned_start` und `planned_end` (jeweils Unix-Zeitstempel oder
`null`), `workstation` (`id`, `ref`, `label` oder `null`) und
`produced_product` (`id`, `ref`, `label` oder `null`). Sortierung und Paginierung folgen nach
den Filtern: geplanter Start (leere Werte zuletzt), Auftragsreferenz,
Auftrags-ID, Position und Positions-ID. Leere Ergebnisse liefern `200` mit
`[]`; ungültige Filter `400`; fehlendes Leserecht `403`.

Beispiel: `GET /mrpbdepicking/moactivities?workstation_ids=4,7&include_product_details=1`.
Damit enthält ein vorhandener `produced_product` zusätzlich die Objekte
`standard_fields` (z. B. `description`, `weight`) und `extrafields` mit
Dolibarr-Schlüsseln der Form `options_<feldname>`. Die verfügbaren Felder
richten sich nach Konfiguration und Rechten (z. B. bei Preisen).

### Fertigungsauftrag bei vollständiger Produktion automatisch schließen

In der Moduladministration von **MRPBDEPICKING** gibt es den Schalter **Beim
Auto-Schließen nur produzierte Mengen prüfen**. Ein Klick speichert die
Einstellung sofort. Ist Ajax in Dolibarr deaktiviert, wird stattdessen das
Formular mit **Speichern** angezeigt. Der Schalter ist standardmäßig aus;
dann gilt unverändert die Dolibarr-Standardprüfung.

Ist der Schalter an und **Automatisch schließen** bei der Buchung aktiv,
wechselt der Auftrag auf **Produziert**, sobald jede geplante Ausgabeposition
ihre Sollmenge erreicht hat. Offene Material- oder Leistungsbuchungen
verhindern das Schließen nicht und werden nicht automatisch nachgebucht.
Produktionskorrekturen werden bei der Nettomenge berücksichtigt.

Die Regel gilt für die Produktionsmaske und für Buchungen auf vorhandene
Planpositionen über `POST /mos/{id}/produceandconsume` und
`POST /mos/{id}/produceandconsumeall` (Dolibarr-Recht `mrp/write`).
`autoclose: 0`, `autoclose: false` oder ein abgewähltes Kontrollkästchen
lassen den Auftrag offen. Wird `autoclose` in REST weggelassen, gilt die
Dolibarr-Vorgabe: Auto-Schließen ist aktiv.
Werden die Planpositionen mit `produceandconsumeall` und beiden Arrays erst
angelegt und im selben Aufruf gebucht, bleibt dieser Sonderfall unverändert.
Die Regel greift weder rückwirkend noch bei Demontageaufträgen oder beim
manuellen Schließen bzw. Wiederöffnen.

### Projektpflicht bei der Freigabe

Der Schalter **Fertigungsaufträge nur mit zugeordnetem Projekt freigeben** ist
standardmäßig aus. Ist er aktiv, sind Zuordnen, Wechseln und Entfernen des
Projekts nur im Status **Entwurf** möglich. Für die Freigabe muss ein
vorhandenes Projekt zugeordnet sein. Das gilt auch für Sammelfreigaben,
REST und den Nachschub. Im Nachschub wird eine Freigabe ohne Projekt
abgelehnt; ein Entwurf kann separat ohne Projekt angelegt werden.

Bestehende Aufträge werden beim Aktivieren nicht verändert. Bei bereits
freigegebenen Aufträgen ohne Projekt kann die Zuordnung erst nach einer
nach Dolibarr-Standard zulässigen Rückkehr zum Entwurf nachgeholt werden.

### Kommissionierplatz am Fertigungsauftrag

Interne Benutzer mit `mrp/write` können auf der Auftragskarte und im
Produktionstab freigegebener oder laufender Fertigungsaufträge einen
**Kommissionierplatz erstellen**. Die
Nummer wird nur einmal vergeben und im schreibgeschützten Extrafeld
`mrp_pickingpoint` angezeigt. Je Mandant und Projekt gilt: höchste vorhandene
Nummer plus eins, beginnend bei 1. Aufträge ohne Projekt haben je Mandant eine
eigene Nummernfolge. Wird die höchste Nummer gelöscht, kann sie erneut
vergeben werden.

Solange die Nummer vorhanden ist, bleibt die Projektzuordnung gesperrt,
auch wenn kein Projekt zugeordnet ist. Im Entwurf lässt sich die Nummer
nach Bestätigung über **Kommissionierplatz löschen** entfernen. Kopien
eines Fertigungsauftrags erhalten keine Nummer.

`POST /mrpbdepicking/mos/{id}/pickingpoint` benötigt dieselben Rechte und
keinen Request-Body. Die Antwort ist HTTP `200` mit
`{"id":123,"mrp_pickingpoint":1}`. Ein Wiederholungsaufruf gibt die vorhandene
Nummer unverändert zurück. Ist noch keine Nummer vorhanden und der Status
erlaubt keine Vergabe, antwortet der Endpunkt mit `409`. Nicht zugängliche
oder unbekannte Aufträge liefern `404`. Löschen ist nicht über die API möglich.

Nach dem Upgrade kann der Regressionstest in der geprüften Testinstanz
ausgeführt werden. Die Testaufträge werden nicht gespeichert:

```sh
MRPBDEPICKING_TEST_PICKING_POINT=1 php test/phpunit/mopickingpoint.php
```

### Scan-Upload mit Korrekturanforderung

`POST /mrpbdepicking/mos/{id}/upload` legt eine gescannte Datei im
Dokumentenverzeichnis des Fertigungsauftrags ab und kann im selben Aufruf eine
Korrektur der Zeichnung und/oder der Arbeitsvorbereitung anfordern. Ablageort,
Dateiregeln und Rechte entsprechen `POST /huschfilemanagement/upload` mit
`modulepart=mrp`: internes Konto mit `mrp/read` und `mrp/write`, Zugriff auf
den Fertigungsauftrag und ein für den API-Benutzer eingerichteter
Nextcloud-Zugang. Das Modul `huschfilemanagement` muss aktiv sein.

```json
{
  "filename": "261208143324 MO2612-0001.pdf",
  "fileencoding": "base64",
  "filecontent": "<Base64>",
  "changeDrawingRequested": false,
  "changeProductionplanRequested": true
}
```

`filename` ist Pflicht und enthält keinen Verzeichnisanteil, `fileencoding` ist
immer `base64`. Die beiden Kennzeichen sind optional und standardmäßig `false`.

Die Empfänger werden unter **Einstellungen Modul Kommissionieren** je
Korrekturart als Mehrfachauswahl aktiver Benutzer hinterlegt:

| Konstante | Bedeutung |
| --- | --- |
| `MRPBDEPICKING_DRAWING_CORRECTION_USERS` | Empfänger für „Korrektur Zeichnung“ |
| `MRPBDEPICKING_PRODUCTIONPLAN_CORRECTION_USERS` | Empfänger für „Korrektur Arbeitsvorbereitung“ |

Je gesetztem Kennzeichen entsteht genau ein Agenda-Ereignis am
Fertigungsauftrag mit dem Status „zu bearbeiten“. Es ist allen hinterlegten
Benutzern zugewiesen, der erste ist Besitzer, Autor ist der API-Benutzer. Der
Titel lautet „Korrektur Zeichnung angefordert – {MO-Ref}“ bzw. „Korrektur
Arbeitsvorbereitung angefordert – {MO-Ref}“, die Beschreibung nennt den
relativen Pfad der Datei.

Beim Anlegen werden keine Rechte der Empfänger geprüft. Für die Bearbeitung
benötigen sie im Modul „Agenda (Ereignisse/Termine)“ folgende Rechte:

| Zweck | Recht |
| --- | --- |
| Ereignis sehen | „Aktionen (Ereignisse oder Aufgaben) lesen, die mit seinem Benutzerkonto verknüpft sind“ |
| Ereignis ändern oder erledigen als Eigentümer (erster hinterlegter Benutzer) | „Aktionen (Ereignisse oder Aufgaben) erstellen/bearbeiten, die mit seinem Benutzerkonto verknüpft sind“ |
| Ereignis ändern oder erledigen als weiterer Empfänger | „Ereignisse (Termine/Aufgaben) Anderer erstellen/bearbeiten“ |

Ohne das letzte Recht kann bei mehreren Empfängern nur der Eigentümer das
Ereignis abschließen. Zum Öffnen des verknüpften Fertigungsauftrags ist
zusätzlich `mrp/read` nötig, für die Datei der Nextcloud-Zugriff auf den
Ordner des Fertigungsauftrags.

Die Antwort ist HTTP `201`. Die Ereignis-IDs sind `null`, wenn das jeweilige
Kennzeichen nicht gesetzt war:

```json
{
  "name": "261208143324 MO2612-0001.pdf",
  "path": "261208143324 MO2612-0001.pdf",
  "size": 123456,
  "mimeType": "application/pdf",
  "drawingCorrectionEventId": null,
  "productionplanCorrectionEventId": 4711
}
```

Der Aufruf gilt ganz oder gar nicht:

| Code | Fall |
| --- | --- |
| `400` | ungültiger Dateiname, fehlender oder nicht dekodierbarer Inhalt |
| `401` | nicht authentifiziert |
| `403` | keine Berechtigung |
| `404` | Fertigungsauftrag nicht gefunden oder nicht zugänglich |
| `409` | Datei existiert bereits; nichts wird überschrieben, kein Ereignis angelegt |
| `422` | Korrektur angefordert, aber kein Empfänger hinterlegt; nichts wird gespeichert |
| `500` | Ereignis konnte nicht angelegt werden; die Datei wird wieder entfernt |

Die Ablage kann zusätzlich die Fehler von `huschfilemanagement/upload`
liefern, etwa `415` für ausführbare Dateien oder `502`/`503`, wenn Nextcloud
nicht erreichbar ist. Auch dann entsteht kein Ereignis. Kann die Datei nach
einem `500` nicht entfernt werden, nennt die Fehlermeldung das ausdrücklich.

Nach einer Zeitüberschreitung prüft das Terminal die Dateiliste, statt blind
erneut zu senden: Ein erneuter Upload derselben Datei liefert immer `409` und
legt keine weiteren Ereignisse an.

Der Regressionstest läuft in der geprüften Testinstanz gegen einen lokalen
Dateispeicher statt Nextcloud. Testauftrag und Ereignisse werden danach
wieder entfernt:

```sh
MRPBDEPICKING_TEST_CORRECTION_UPLOAD=1 php test/phpunit/mocorrectionupload.php
```

### BDE-PIN

Interne Benutzer mit MRP-Leserecht setzen oder ändern ihren PIN in ihrem
eigenen Benutzerprofil unter **MRP - PIN Login**. Der PIN hat genau vier Ziffern
und muss in der gesamten Instanz eindeutig sein. Führende Nullen zählen mit.
Bereits gespeicherte längere PINs müssen im eigenen Profil neu gesetzt werden.
Angezeigt wird nur, ob ein PIN eingerichtet ist; auch Administratoren können
den PIN-Tab anderer Benutzer weder anzeigen noch bearbeiten.

Das Terminal ruft `POST /mrpbdepicking/pin/verify` über HTTPS auf:

```http
DOLAPIKEY: <persönlicher Dolibarr-API-Key>
Content-Type: application/json

{"pin":"0123"}
```

`204` ohne Antwortinhalt bestätigt den PIN des Kontos, das zum API-Key gehört.
Ein falscher, fehlender oder nicht eingerichteter PIN liefert `403`, fehlende
oder ungültige API-Authentifizierung `401`. Es wird kein `429` erzeugt.
Der PIN stellt keine eigene Dolibarr-Anmeldung dar: API-Keys bleiben im
geschützten Schlüsselspeicher des Terminals; die Prüfung erteilt keine neuen
API-Rechte. Nach einem PIN-Wechsel muss das Terminal die Zuordnung aktualisieren;
es darf eine abgelehnte oder nicht erreichbare Prüfung nicht offline umgehen.
PIN und API-Key gehören nie in die URL oder in Terminal-/Proxy-Protokolle.

Für den PIN-Speicher wird der Dolibarr-Datenbanktreiber `mysqli` (MySQL oder
MariaDB) benötigt. PINs werden in der Modultabelle im Klartext gespeichert und
sind für Personen mit Zugriff auf die Datenbank oder ihre Sicherungen lesbar.
Ein separater Instanzschlüssel ist nicht erforderlich. Keine PINs anderer
Systeme wiederverwenden.
Weder Request-Body-Logging auf dem Proxy noch Logging gebundener SQL-Parameter
auf dem DB-Server für diese Zugangsdaten aktivieren.

Der PIN-Regressionstest setzt das Upgrade voraus. Er legt keine echten Konten
oder PINs an, sondern verwendet temporäre Tabellen auf seiner Verbindung:

```sh
MRPBDEPICKING_TEST_PIN=1 DOLIBARR_DOCUMENT_ROOT=/pfad/zu/htdocs \
  php /pfad/zu/htdocs/custom/mrpbdepicking/test/phpunit/bdepin.php
```

### Lagerkennzeichnung

Auf der Lagerkarte steht das optionale Ja/Nein-Feld **Kein Standardlager**
(`mrp_nodefaultwarehouse`). Der Standardwert ist **Nein**. Das Feld dient
nur der Kennzeichnung und ändert die automatische Lagerauswahl nicht.

### Update von 1.0 auf 1.1 (in Entwicklung)

Bei Neuinstallation werden die Extrafelder, das Menü, die PIN-Tabelle und
der Profil-Tab regulär angelegt. Bei einem bestehenden Modul das gezielte
Update statt einer Deaktivierung und Reaktivierung ausführen. Nach Prüfung
der Zielinstanz und des Mandanten:

```sh
MRPBDEPICKING_APPLY_UPGRADE_1_1=1 DOLIBARR_DOCUMENT_ROOT=/pfad/zu/htdocs \
  php /pfad/zu/htdocs/custom/mrpbdepicking/scripts/upgrade_1_1.php 1
```

`1` ist die erwartete Mandanten-ID. Das Skript ergänzt die Extrafelder für
Leistungen, Warenlager und den Kommissionierplatz, den Menüeintrag, die
PIN-Tabelle, den Profil-Tab und die Fertigungs-Hooks und -Trigger. Bei einer
bereits installierten ursprünglichen Sichtbarkeitsregel korrigiert es das
Speichern von **MRP - Tätigkeit ohne Material möglich** auf der Leistungskarte,
ohne gespeicherte Werte zu ändern. Es kann sicher erneut ausgeführt werden.
Das Leistungsfeld ist standardmäßig **Nein**. Bei `000_SLS_Ruest` muss es auf der Leistung
ausdrücklich aktiviert werden. Der oben genannte SQLite-Regressionstest prüft
auch den neuen Endpunkt und die gemeinsame Freigabelogik.

Other external modules are available on [Dolistore.com](https://www.dolistore.com).

## Translations

Translations can be completed manually by editing files into directories *langs*.

<!--
This module contains also a sample configuration for Transifex, under the hidden directory [.tx](.tx), so it is possible to manage translation using this service.

For more informations, see the [translator's documentation](https://wiki.dolibarr.org/index.php/Translator_documentation).

There is a [Transifex project](https://transifex.com/projects/p/dolibarr-module-template) for this module.
-->

<!--

## Installation

### From the ZIP file and GUI interface

If the module is a ready to deploy zip file, so with a name module_xxx-version.zip (like when downloading it from a market place like [Dolistore](https://www.dolistore.com)),
go into menu ```Home - Setup - Modules - Deploy external module``` and upload the zip file.

Note: If this screen tell you that there is no "custom" directory, check that your setup is correct:

- In your Dolibarr installation directory, edit the ```htdocs/conf/conf.php``` file and check that following lines are not commented:

    ```php
    //$dolibarr_main_url_root_alt ...
    //$dolibarr_main_document_root_alt ...
    ```

- Uncomment them if necessary (delete the leading ```//```) and assign a sensible value according to your Dolibarr installation

    For example :

    - UNIX:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = '/var/www/Dolibarr/htdocs/custom';
        ```

    - Windows:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = 'C:/My Web Sites/Dolibarr/htdocs/custom';
        ```

### From a GIT repository

Clone the repository in ```$dolibarr_main_document_root_alt/mrpbdepicking```

```sh
cd ....../custom
git clone git@github.com:gitlogin/mrpbdepicking.git mrpbdepicking
```

### <a name="final_steps"></a>Final steps

From your browser:

  - Log into Dolibarr as a super-administrator
  - Go to "Setup" -> "Modules"
  - You should now be able to find and enable the module

-->

## Licenses

### Main code

GPLv3 or (at your option) any later version. See file COPYING for more information.

### Documentation

All texts and readmes are licensed under GFDL.
