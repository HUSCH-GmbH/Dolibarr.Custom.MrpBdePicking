# MRPBDEPICKING FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## Features

### Picking list
The picking list is displayed under *MRP => Picking list*. Test.

![Screenshot mrpbdepicking](img/screenshot_mrpbdepicking.png?raw=true)

### API / WEB Service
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

### Tätigkeitsliste

Unter **MRP → Tätigkeitsliste** stehen die Leistungspositionen validierter und
laufender Fertigungsaufträge. Die Liste startet mit **Startbereit**. Weitere
Ansichten sind **Nächste je Auftrag** und **Alle Tätigkeiten**. Materialstatus,
Auftrag, Leistung und mehrere Workstations lassen sich unabhängig filtern.
Der Auftragslink führt zur Dolibarr-Produktionsmaske. Die Liste bucht nichts.

Eine Tätigkeit ist abgeschlossen, wenn ihre netto gebuchte Menge die
Sollmenge erreicht. Die Reihenfolge ergibt sich aus der Position im Auftrag,
bei gleicher Position aus der Positions-ID. Offene Vorgänger blockieren auch
dann, wenn sie weggefiltert wurden. Startbereit ist der nächste offene Schritt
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

Die Antwort ist ein JSON-Array. Je Eintrag enthält es `id` (eindeutige
Auftragspositions-ID), `manufacturing_order` (`id`, `ref`), `position`,
`service` (`id`, `ref`, `label`), `planned_qty`, `booked_qty`, `activity_status`
(`ready`, `waiting_predecessor`, `waiting_material`, `completed`),
`material_status` (`complete`, `open`, `not_required`), `without_material`
(Boolean), `planned_start` (Unix-Zeitstempel oder `null`) und `workstation`
(`id`, `ref`, `label` oder `null`). Sortierung und Paginierung folgen nach
den Filtern: geplanter Start (leere Werte zuletzt), Auftragsreferenz,
Auftrags-ID, Position und Positions-ID. Leere Ergebnisse liefern `200` mit
`[]`; ungültige Filter `400`; fehlendes Leserecht `403`.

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

### Update von 1.0 auf 1.1 (in Entwicklung)

Bei Neuinstallation werden Extrafeld, Menü, PIN-Tabelle und Profil-Tab
regulär angelegt. Bei einem
bestehenden Modul das gezielte Update statt einer Deaktivierung und
Reaktivierung ausführen. Nach Prüfung der Zielinstanz und des Mandanten:

```sh
MRPBDEPICKING_APPLY_UPGRADE_1_1=1 DOLIBARR_DOCUMENT_ROOT=/pfad/zu/htdocs \
  php /pfad/zu/htdocs/custom/mrpbdepicking/scripts/upgrade_1_1.php 1
```

`1` ist die erwartete Mandanten-ID. Das Skript ergänzt Extrafeld, Menüeintrag,
PIN-Tabelle und Profil-Tab und kann sicher erneut ausgeführt werden. Das Extrafeld ist
standardmäßig **Nein**. Bei `000_SLS_Ruest` muss es auf der Leistung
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
