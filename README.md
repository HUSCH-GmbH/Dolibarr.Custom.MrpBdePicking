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
