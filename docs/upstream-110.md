# Übernahme von CFT 1.1.0 (#78, #80)

## Quellen

Original: `jlmborges/ContextualFamilyTrees`, stabiler Release-Commit
`04609bab4c0dd70942ae54fcda2f59e2fb54f592` vom 28. Dezember 2026. Der Folge-Commit
`038df0e` ändert nur Hilfe und Bilder. Die beiden Python-Module sind bytegleich
übernommen; `cft_gramps_adapter.py` dient als Semantikreferenz für den PHP-Reader.

| Datei | SHA-256 |
|---|---|
| `cft_preprocessing.py` | `a2ae87bb62c0b106c4aee65b21caf40bac07e628f41432aa99e6ce0dc335a0d8` |
| `cft_cairo_renderer.py` | `aa388aebe59fc6aaba70b2b8e8b070e526791c632e9858b1cb89fbab7def0060` |
| `cft_gramps_adapter.py` (Referenz) | `1494109b644cc5dba2f46b277eb629ad20603f4bad6aab0fc30f1b8df3272b4f` |

Pyodide, Dougs GPL-Stand-ins und die Datenschutzregeln bleiben unverändert.

## Datenvertrag `cft-people-map/1`

Je Person:

| Feld | Inhalt |
|---|---|
| `parent_pairs` | alle sichtbaren Elternpaare in FAMC-Reihenfolge, ohne Duplikate |
| `parent_relationships` | `[Familie, [Vater, Mutter], biologisch]` je Elternfamilie |
| `parent_relation_types` | `[Familie, [Vater, Mutter], [Art Vater, Art Mutter]]`; fehlender Elternteil `null` |
| `parent_biological` | biologisch-Flag der gewählten Elternfamilie |
| `has_descendants` | Kinder jeder Eltern-Kind-Art |
| `father`, `mother`, `parent_family_handle` | Ergebnis der Elternwahl |

`families[].child_order_by_parents` enthält alle Kinder der Familie in
CHIL-Reihenfolge, auch nicht biologische. Datumsspannen liefern weiterhin
`end_year` mit Qualifier `range`; CFT 1.1.0 zeigt bei Geburt und Tod beide Jahre.

`adapter.py` und `tests/reference/compare.py` wandeln Paare in Tupel um, weil
das Original sie wertgleich vergleicht. Eingaben mit `biological_parent_pairs`
bleiben lesbar.

## Art der Beziehung je Elternteil

Grundlage ist die sichtbare FAMC-Verknüpfung, verfeinert durch ein sichtbares
ADOP-Ereignis und überschrieben durch `_FREL`/`_MREL` an der CHIL-Verknüpfung.

| GEDCOM | Art |
|---|---|
| `PEDI birth` oder ohne PEDI | `birth` |
| `PEDI adopted`, `foster`, `rada`, `sealing` | gleichnamig |
| anderer PEDI-Wert | `unknown` |
| `ADOP` mit `FAMC … ADOP HUSB`/`WIFE` | `adopted` beim genannten Elternteil; bei `PEDI adopted` ist der andere `birth` |
| `ADOP` mit `ADOP BOTH` oder ohne Angabe | `adopted` bei beiden |
| `_FREL`/`_MREL` | Natural/Birth → `birth`, Adopted, Foster, Step → `stepchild`, Sealed → `sealing`, Sponsored/Guardian → `sponsored`, sonst `unknown` |
| `STAT disproven` | Verknüpfung ausgeschlossen (#61) |

Eine Familie ist biologisch, wenn jeder vorhandene Elternteil `birth` ist.

## Elternwahl (E-10)

Wie im Gramps-Adapter wählt der Reader die Elternfamilie, nicht das Preprocessing.

- Benutzereinstellung *Elternfamilie für die Vorfahren*: biologisch zuerst
  (Vorgabe), nicht biologisch zuerst, erfasste Reihenfolge. Sie gilt für Diagramm,
  Personen-Tab und Wurzelauswahl.
- Nicht wählbar ist eine Familie, wenn jeder vorhandene Elternteil `sponsored`
  oder `none` ist, ebenso `rada` und `sealing`, solange der Administrator sie nicht
  zulässt (Moduleinstellungen `rada_parent_family`, `sealing_parent_family`;
  Oberfläche in #82). Das Kind bleibt in dieser Familie sichtbar.
- Innerhalb einer Vorrangstufe hat ein vollständiges Paar Vorrang vor einem
  Teilpaar (E-2), danach gilt die FAMC-Reihenfolge. Die Warnung zu mehreren
  Elternfamilien erscheint nur bei mehreren vollständigen Paaren derselben Stufe.

## Ergänzungen im Adapter

CFT 1.1.0 verwendet drei Cairo-Aufrufe, die die gepinnten Stand-ins nicht kennen:
`Context.path_extents()` und `Context.append_path()` für schraffierte
Kindersymbole sowie `RecordingSurface.ink_extents()` für die Vermessung der
Wurzelbeschriftung. `adapter.py::cairo_compatibility()` ergänzt sie zur Laufzeit;
die Stand-in-Dateien bleiben unverändert.

Die Zeitachse (#31) setzt nach `spread_generations()` an, das in 1.1.0 auf
`layout_for()` folgt, und zeichnet nur im sichtbaren Durchgang. Der Abgleich mit
der neuen Zeitskala folgt in #84.

## Übersetzungen

Neu: *Non-biological parental relationship* (Legende) und die Einstellung zur
Elternfamilie. Die Legendentexte zu Nachkommen lauten wieder wie im Original,
weil Nachkommen nun Kinder jeder Art umfassen. Der Hinweis zu Datumsspannen
beschreibt die Anzeige beider Jahre.

## Prüfung

- Referenz-Harness: neue Goldens; gegenüber 1.0.0 kommen `child_biological`,
  `child_parent_families` und `parent_biological_*` hinzu. `cft-test` enthält
  zusätzlich das Adoptivkind `I_ADOPTED` bei den Großeltern.
- Core-Tests auf webtrees 2.2.6: `ParentRelationshipTest` mit den Fällen aus
  `komplex-erweitert.ged` (Stiefvater-/Stiefmutteradoption, Pflege, Rada, Siegelung,
  `_FREL`/`_MREL`, Elternwahl in allen drei Modi).
- Laufzeit- und Adaptertests einschließlich Zeitachse mit den Stand-ins.
- Sichtprüfung der gerenderten SVGs (Adoption, Pflegefamilie, Stiefvateradoption,
  Legende).
