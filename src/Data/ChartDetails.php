<?php

declare(strict_types=1);

namespace Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data;

use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Http\ChartPage;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Http\PlaceDetails;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Internationalization\MoreI18N;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Privacy\VisibilityPolicy;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\Places\EventPlaces;
use LengthException;

// Copyright (C) 2026 Hermann Hartenthaler
// SPDX-License-Identifier: GPL-3.0-or-later

/** Request-local detail data. Never serialize GEDCOM, core record objects or inferred dates. */
final class ChartDetails
{
    public const MAX_EVENTS = 20000;
    public const MAX_TEXT_BYTES = 8192;

    private int $events = 0;

    private readonly EventPlaces $eventPlaces;

    /** @param array<string,bool|int|float> $options */
    public function __construct(private readonly VisibilityPolicy $visibility, private readonly array $options = [],
        private readonly ParentRules $rules = new ParentRules(), private readonly bool $individualRoots = false)
    {
        $this->eventPlaces = new EventPlaces($visibility, $options);
    }

    /** @return array{persons:object,families:object} */
    public function read(PeopleMap $map, string|null $tab = null): array
    {
        $this->visibility->assertScope();
        $this->events = 0;
        $reader = new FamilyReader($this->visibility, $this->rules);
        $persons = [];
        $families = [];
        foreach ($map->people as $xref => $data) {
            if (($data['private'] ?? false) === true) {
                continue;
            }
            $person = Registry::individualFactory()->make((string) $xref, $this->visibility->tree);
            if ($person === null || !$this->visibility->person($person)) {
                $this->visibility->deny();
            }
            $own = [];
            foreach ($reader->spouseFamilies($person) as $family) {
                [$husband, $wife] = $reader->partners($family);
                // Detail links must not expose a protected or absent partner/link.
                if ($husband === null || $wife === null || $husband->xref() === $wife->xref()) {
                    continue;
                }
                $id = $family->xref();
                $own[] = $id;
                if (!isset($families[$id])) {
                    $families[$id] = ['xref' => $id, 'url' => $this->recordUrl($family, 'FamilyPage'),
                        'partners' => [$this->identity($husband, $tab), $this->identity($wife, $tab)],
                        'events' => $this->facts($family, ['MARR', 'DIV', 'ANUL', 'ENGA'])];
                }
            }
            // With individual roots (#81) everyone can become a root, alone if without partner.
            $canRoot = $own !== [] || $this->individualRoots;
            if (!$canRoot && $map->selection->focus !== $person->xref()) {
                $parents = $reader->parents($person);
                $canRoot = $parents['selected'][0] !== '' && $parents['selected'][1] !== '';
            }
            $identity = $this->identity($person, $tab);
            $persons[$xref] = $identity + [
                'interactive' => $person->canShowName() && $this->visibility->facts($person, ['NAME']) !== [],
                // Compatibility alias: editing is offered by the core on the person page.
                'edit_url' => $person->canEdit() ? $identity['url'] : null,
                'root_url' => !$canRoot ? null : ($tab !== null ? $identity['url'] : route(ChartPage::class,
                    ['tree' => $this->visibility->tree->name(), 'xref' => $person->xref(), 'generations' => $map->generations])),
                'root_family_parameter' => $tab !== null ? 'cft_family' : 'family',
                'single_root_url' => $this->individualRoots && $tab === null && $own !== []
                    ? route(ChartPage::class, ['tree' => $this->visibility->tree->name(), 'xref' => $person->xref(),
                        'generations' => $map->generations, 'single' => '1'])
                    : null,
                'events' => $this->facts($person, ['BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI', 'CREM']),
                'places_url' => ($this->options['place_gov_historical'] ?? false)
                    || ($this->options['place_gov_current'] ?? false)
                    ? route(PlaceDetails::class, ['tree' => $this->visibility->tree->name(), 'xref' => $person->xref()])
                    : null,
                'families' => $own, 'notices' => $reader->parentNotices($person),
                'parents' => $this->parentFamilies($person, $reader, $tab),
            ];
        }
        return ['persons' => (object) $persons, 'families' => (object) $families];
    }

    /** Recorded parent families with the kind of each parent relationship (#30).
     *  Only shown when there is more than one family or a non-biological link.
     *  @return list<array{xref:string,url:string,ancestry:bool,parents:list<array{role:string,kind:string,person:array{xref:string,name:string,url:string}}>}>
     */
    private function parentFamilies(Individual $person, FamilyReader $reader, string|null $tab): array
    {
        $parents = $reader->parents($person);
        $types = $parents['relation_types'];
        $plain = count($types) === 1 && ParentRules::biological($types[0][2]);
        if ($types === [] || $plain) {
            return [];
        }
        // The visible SEX fact; Individual::sex() is a string in 2.2 and an enum in 2.3.
        $sex = 'Pedigree';
        foreach ($this->visibility->facts($person, ['SEX']) as $fact) {
            $sex = match ($fact->value()) { 'M' => 'Male pedigree', 'F' => 'Female pedigree', default => 'Pedigree' };
            break;
        }
        $result = [];
        foreach ($types as [$xref, $pair, $kinds]) {
            $family = Registry::familyFactory()->make($xref, $this->visibility->tree);
            if ($family === null) {
                continue;
            }
            $members = [];
            foreach ([0 => MoreI18N::xlate('Father'), 1 => MoreI18N::xlate('Mother')] as $index => $role) {
                $parent = $pair[$index] === '' ? null : Registry::individualFactory()->make($pair[$index], $this->visibility->tree);
                if ($parent !== null && $kinds[$index] !== null && $this->visibility->person($parent)) {
                    $members[] = ['role' => $role, 'kind' => self::kindLabel($kinds[$index], $sex),
                        'person' => $this->identity($parent, $tab)];
                }
            }
            $result[] = ['xref' => $xref, 'url' => $this->recordUrl($family, 'FamilyPage'),
                'ancestry' => $xref === $parents['family']?->xref(), 'parents' => $members];
        }
        return $result;
    }

    /** Core PEDI terms in the child's grammatical context (literal for extraction); module terms otherwise. */
    private static function kindLabel(string $kind, string $context): string
    {
        return match ($kind . '/' . $context) {
            'birth/Male pedigree' => MoreI18N::xlateContext('Male pedigree', 'Birth'),
            'birth/Female pedigree' => MoreI18N::xlateContext('Female pedigree', 'Birth'),
            'birth/Pedigree' => MoreI18N::xlateContext('Pedigree', 'Birth'),
            'adopted/Male pedigree' => MoreI18N::xlateContext('Male pedigree', 'Adopted'),
            'adopted/Female pedigree' => MoreI18N::xlateContext('Female pedigree', 'Adopted'),
            'adopted/Pedigree' => MoreI18N::xlateContext('Pedigree', 'Adopted'),
            'foster/Male pedigree' => MoreI18N::xlateContext('Male pedigree', 'Foster'),
            'foster/Female pedigree' => MoreI18N::xlateContext('Female pedigree', 'Foster'),
            'foster/Pedigree' => MoreI18N::xlateContext('Pedigree', 'Foster'),
            'sealing/Male pedigree' => MoreI18N::xlateContext('Male pedigree', 'Sealing'),
            'sealing/Female pedigree' => MoreI18N::xlateContext('Female pedigree', 'Sealing'),
            'sealing/Pedigree' => MoreI18N::xlateContext('Pedigree', 'Sealing'),
            'rada/Male pedigree' => MoreI18N::xlateContext('Male pedigree', 'Rada'),
            'rada/Female pedigree' => MoreI18N::xlateContext('Female pedigree', 'Rada'),
            'rada/Pedigree' => MoreI18N::xlateContext('Pedigree', 'Rada'),
            default => match ($kind) {
                'stepchild' => I18N::translate('Stepchild'),
                'sponsored' => I18N::translate('Sponsored'),
                'none' => I18N::translate('No parental relationship'),
                default => MoreI18N::xlate('Unknown'),
            },
        };
    }

    /** @return array{xref:string,name:string,url:string} */
    private function identity(Individual $person, string|null $tab = null): array
    {
        return ['xref' => $person->xref(), 'name' => $this->bounded($this->visibility->name($person)),
            'url' => $this->recordUrl($person, 'IndividualPage')
                . ($tab !== null ? '#tab-' . rawurlencode($tab) : '')];
    }

    private function recordUrl(GedcomRecord $record, string $page): string
    {
        $modern = 'Fisharebest\\Webtrees\\Http\\Controllers\\' . $page;
        $legacy = 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\' . $page;
        // Avoid record->url(): a core-generated slug can contain a protected NAME.
        return route(class_exists($modern) ? $modern : $legacy,
            ['tree' => $this->visibility->tree->name(), 'xref' => $record->xref()]);
    }

    /** @param list<string> $tags
     *  @return list<array<string,mixed>>
     */
    private function facts(GedcomRecord $record, array $tags): array
    {
        $events = [];
        foreach ($this->visibility->facts($record, $tags) as $fact) {
            if (++$this->events > self::MAX_EVENTS) {
                throw new LengthException();
            }
            $date = $fact->date();
            $places = $this->eventPlaces->read($fact);
            $events[] = ['event_key' => PlaceDetails::eventKey($record, $fact->id()),
                'tag' => $fact->tag(), 'label' => $this->text($fact->label()),
                'date' => $this->text($date->display($this->visibility->tree)),
                'sort_value' => $date->isOK() ? $date->minimumJulianDay() : null,
                'date_original' => $this->bounded($fact->attribute('DATE')),
                'places' => $places, 'place' => $places[0] ?? null];
        }
        return $events;
    }

    private function text(string $html): string
    {
        return $this->bounded(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function bounded(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            throw new LengthException();
        }
        return $text;
    }
}
