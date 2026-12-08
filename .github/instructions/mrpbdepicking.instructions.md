---
name: mrpbdepicking
description: "Verwenden wenn: Funktionen im mrpbdepicking-Modul implementiert werden; Picklistenlogik oder REST-API erweitert wird"
applyTo: "**/*.php"
---

# MrpBdePicking Implementierungsrichtlinien

Diese Regeln ergänzen die zentralen Richtlinien aus `../../../../../.github/instructions/php-dolibarr.instructions.md`.
Sie stellen ausschließlich modul-spezifische Ergänzungen dar und dürfen `AGENTS.md`, `Dolibarr.instructions.md` und `DolibarrDocker.instructions.md` nicht aufheben.

## Modul-Schwerpunkte
- Fokus auf Picklistenfunktionen, MRP-Integration und API-Endpunkte.
- Bestehende Modulobjekte und etablierte API-Muster bevorzugen.
- Bei Unsicherheit oder mehreren validen Umsetzungswegen vor Implementierung Rueckfrage stellen.

## API-Verhalten
- Antworten konsistent und vorhersehbar halten (Status, Fehlermeldungen, Datenstruktur).
- Rechte und Eingaben vor Schreiboperationen validieren.

## Datenzugriff
- Objektorientierte Aufrufe bevorzugen; direkte SQL nur, wenn keine geeignete Objektmethode existiert.
- Bei SQL immer `MAIN_DB_PREFIX`, Escaping und Entity-Filter berücksichtigen.

## CRUD-Rechteprüfung in Objektklassen (Pflicht)
- Jede schreibende Entität implementiert oder überschreibt `create()`, `update()` und `delete()`.
- `create()` und `update()` prüfen das passende `write`-Recht.
- `delete()` prüft das passende `delete`-Recht (oder dokumentierte Sonderrechte).
- Bei fehlender Berechtigung: `$this->error = 'NotEnoughPermissions'; return -1;`
- Danach Delegation an `createCommon()`, `updateCommon()` und `deleteCommon()`.

## REST-API-Standard (Pflicht, wenn API vorhanden)
- API-Klasse basiert auf `DolibarrApi`.
- Pro Entität: list/get/post/put/delete-Endpunkte bereitstellen.
- Jeder Endpunkt prüft Rechte vor der Operation.
- Ressourcenzugriff mit `_checkAccessToResource()` absichern.
- Schreiboperationen nur über Objektmethoden (`create/update/delete`) ausführen.
- Antworten mit `_cleanObjectDatas()` bereinigen.
- Fehler als `RestException` mit `400/403/404/500` behandeln.

## Rechte-Mapping dokumentieren (Pflicht)
- Für jede API-Operation dokumentieren, welches Recht erforderlich ist.
- Sonderfälle (z. B. gemeinsame Rechte für Dictionary-Endpunkte) explizit dokumentieren.
- `GET /mrpbdepicking/mobdeobjects`: MRP-Leserecht (`mrp/read`), ausschließlich lesende Auftragsübersicht.
- `GET /mrpbdepicking/moactivities`: internes Konto mit `mrp/read`, ausschließlich lesend.
- `GET /mrpbdepicking/orderavailability`: internes Konto mit `commande/lire`
  und `stock/lire`, ausschließlich lesend. Auftragszugriff wie in der
  Dolibarr-Auftragsliste nach Mandant und Kundenzuordnung begrenzen.
  `include_product_details=1` erfordert zusätzlich `product/read`; die Ausgabe
  der Artikeldetails berücksichtigt die Dolibarr-Rechte je Feld.
- `GET /mrpbdepicking/orders/{id}/picking-sources`: internes Konto mit
  `commande/lire` und `stock/lire` sowie Zugriff auf den Kundenauftrag wie in
  `orderavailability`. Zeigt Entnahmebestände an, ohne zu buchen oder zu reservieren.
- `POST /mrpbdepicking/mos/{id}/pickingpoint`: internes Konto mit `mrp/write`
  und Zugriff auf den Fertigungsauftrag; vergibt eine Nummer oder liefert die
  vorhandene zurück. Löschen nur über die Auftragskarte im Entwurf.
- `POST /mrpbdepicking/mos/{id}/upload`: internes Konto mit `mrp/read` und
  `mrp/write` sowie Zugriff auf den Fertigungsauftrag, wie beim Datei-Upload
  über `huschfilemanagement`. Legt eine neue Datei ab und erzeugt je
  angeforderter Korrektur ein Agenda-Ereignis; überschreibt und löscht nichts.
- `POST /mrpbdepicking/pin/verify`: nur das durch `DOLAPIKEY` authentifizierte
  interne Konto mit `mrp/read`; keine separate Benutzer-ID und keine Geheimnisse
  in Antworten. Der PIN ist ein Zugangsnachweis, keine CRUD-Ressource.
- PIN-Vergabe und -Änderung nur im eigenen Benutzerprofil; Administratoren haben
  kein Sonderrecht. Die PIN wird als Ziffernfolge im Klartext gespeichert. Schreibzugriffe
  verwenden vorbereitete Statements über den Dolibarr-Treiber, damit keine
  Zugangsdaten in interpolierten SQL-Zeilen oder Fehlermeldungen landen.
