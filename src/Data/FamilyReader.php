<?php

declare(strict_types=1);

namespace Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Privacy\VisibilityPolicy;

// Adapter semantics derived from CFT 1.1.0 cft_gramps_adapter.py,
// upstream 04609bab4c0dd70942ae54fcda2f59e2fb54f592.
// Compute/render reference: 04609bab4c0dd70942ae54fcda2f59e2fb54f592.
// Copyright (C) 2019-2026 José Luís Cabral de Moura Borges (original, GPL-2.0-or-later)
// Copyright (C) 2026 Hermann Hartenthaler (webtrees adapter)
// SPDX-License-Identifier: GPL-3.0-or-later

/** Visible parent–child links with their kind per parent, plus a separate core-authorized anonymous-child path. */
final class FamilyReader
{
    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string,string> */
    private array $parentSelectionWarnings = [];

    /** Only report ambiguous choices whose parents are used in the displayed ancestry.
     *  @param list<string>|null $people
     *  @return list<string>
     */
    public function warningsForAncestry(array|null $people = null): array
    {
        $parents = $people === null ? $this->parentSelectionWarnings
            : array_intersect_key($this->parentSelectionWarnings, array_fill_keys($people, true));
        return array_values(array_unique(array_merge($this->warnings, array_values($parents))));
    }

    /** @var array<string,array{selected:array{string,string},pairs:list<array{string,string}>,family:Family|null,
     *      biological:bool,relationships:list<array{string,array{string,string},bool}>,
     *      relation_types:list<array{string,array{string,string},array{string|null,string|null}}>}>
     */
    private array $parents = [];

    /** @var array<string,list<array{family:Family,status:string,kinds:array{string|null,string|null},pair:array{string,string}}>> */
    private array $links = [];

    /** @var array<string,array<string,mixed>> */
    private array $familyRecords = [];

    /** PEDI values of webtrees PedigreeLinkageType; a missing PEDI means birth. */
    private const PEDIGREE = ['' => 'birth', 'birth' => 'birth', 'adopted' => 'adopted', 'foster' => 'foster',
        'rada' => 'rada', 'sealing' => 'sealing'];

    /** _FREL/_MREL values written by FTM, Legacy, TNG and Brother's Keeper. */
    private const PARENT_RELATION = ['natural' => 'birth', 'birth' => 'birth', 'biological' => 'birth',
        'adopted' => 'adopted', 'foster' => 'foster', 'step' => 'stepchild', 'stepchild' => 'stepchild',
        'sealed' => 'sealing', 'sealing' => 'sealing', 'sponsored' => 'sponsored', 'guardian' => 'sponsored',
        'rada' => 'rada', 'none' => 'none', 'unknown' => 'unknown'];

    public function __construct(private readonly VisibilityPolicy $visibility,
        private readonly ParentRules $rules = new ParentRules())
    {
    }

    /** @return array{Individual|null,Individual|null} */
    public function partners(Family $family): array
    {
        $partners = ['HUSB' => null, 'WIFE' => null];
        foreach ($this->visibility->familyLinkFacts($family, ['HUSB', 'WIFE']) as $fact) {
            $person = $fact->target();
            $tag = substr($fact->tag(), 4);
            if ($person instanceof Individual && $this->visibility->person($person) && $partners[$tag] === null) {
                $partners[$tag] = $person;
            }
        }
        return [$partners['HUSB'], $partners['WIFE']];
    }

    /** @return list<Family> */
    public function spouseFamilies(Individual $person): array
    {
        $families = [];
        foreach ($this->visibility->facts($person, ['FAMS']) as $fact) {
            $family = $fact->target();
            if (!$family instanceof Family || !$this->visibility->familyLinks($family)) {
                continue;
            }
            [$h, $m] = $this->partners($family);
            if ($h?->xref() === $person->xref() || $m?->xref() === $person->xref()) {
                $families[$family->xref()] = $family;
            }
        }
        return array_values($families);
    }

    /** Only authorized FAMC, CHIL and ADOP facts supply PEDI, STAT, _FREL/_MREL and ADOP; hidden links are never inferred.
     *  @return list<array{family:Family,status:string,kinds:array{string|null,string|null},pair:array{string,string}}>
     */
    private function links(Individual $person): array
    {
        if (isset($this->links[$person->xref()])) {
            return $this->links[$person->xref()];
        }
        $adoptions = $this->adoptions($person);
        $links = [];
        foreach ($this->visibility->facts($person, ['FAMC']) as $fact) {
            $family = $fact->target();
            if (!$family instanceof Family || !$this->visibility->familyLinks($family)) {
                continue;
            }
            foreach ($this->visibility->familyLinkFacts($family, ['CHIL']) as $childLink) {
                if ($childLink->target()?->xref() !== $person->xref()) {
                    continue;
                }
                $status = strtolower(trim($fact->attribute('STAT')));
                $status = in_array($status, ['disproven', 'challenged', 'proven'], true) ? $status : '';
                $id = $family->xref();
                // An explicit rejection must not be undone by a duplicate FAMC entry.
                $priority = ['' => 0, 'proven' => 1, 'challenged' => 2, 'disproven' => 3];
                if (!isset($links[$id]) || $priority[$status] > $priority[$links[$id]['status']]) {
                    [$h, $m] = $this->partners($family);
                    $links[$id] = ['family' => $family, 'status' => $status,
                        'kinds' => $this->kinds($fact->attribute('PEDI'), $childLink->attribute('_FREL'),
                            $childLink->attribute('_MREL'), $adoptions[$id] ?? null, $h !== null, $m !== null),
                        'pair' => [$h?->xref() ?? '', $m?->xref() ?? '']];
                }
            }
        }
        return $this->links[$person->xref()] = array_values($links);
    }

    /** Visible ADOP events with FAMC: adopting parents per family (HUSB, WIFE or BOTH).
     *  @return array<string,string>
     */
    private function adoptions(Individual $person): array
    {
        $adoptions = [];
        foreach ($this->visibility->facts($person, ['ADOP']) as $fact) {
            if (preg_match('/\n2 FAMC @([^@]+)@((?:\n[3-9] [^\n]*)*)/', $fact->gedcom(), $match)) {
                preg_match('/\n3 ADOP (\w+)/', $match[2], $by);
                $value = strtoupper($by[1] ?? 'BOTH');
                $adoptions[$match[1]] = in_array($value, ['HUSB', 'WIFE'], true) ? $value : 'BOTH';
            }
        }
        return $adoptions;
    }

    /** Kind per parent: PEDI, refined by the ADOP event, overridden by explicit _FREL/_MREL.
     *  @return array{string|null,string|null}
     */
    private function kinds(string $pedigree, string $father, string $mother, string|null $adopted,
        bool $hasFather, bool $hasMother): array
    {
        $base = self::PEDIGREE[strtolower(trim($pedigree))] ?? 'unknown';
        $kinds = [$base, $base];
        if ($adopted !== null) {
            foreach (['HUSB', 'WIFE'] as $index => $role) {
                if ($adopted === 'BOTH' || $adopted === $role) {
                    $kinds[$index] = 'adopted';
                } elseif ($base === 'adopted') {
                    // A one-parent adoption (for example a step-parent adoption) keeps the other parent biological.
                    $kinds[$index] = 'birth';
                }
            }
        }
        foreach ([$father, $mother] as $index => $value) {
            $value = strtolower(trim($value));
            if ($value !== '') {
                $kinds[$index] = self::PARENT_RELATION[$value] ?? 'unknown';
            }
        }
        return [$hasFather ? $kinds[0] : null, $hasMother ? $kinds[1] : null];
    }

    /** Recorded parent families except disproven links, in FAMC order.
     *  @return list<Family>
     */
    public function parentFamilies(Individual $person): array
    {
        $families = [];
        foreach ($this->links($person) as $link) {
            if ($link['status'] !== 'disproven') {
                $families[] = $link['family'];
            }
        }
        if (($warning = $this->missingParentsWarning($person)) !== null) {
            $this->warnings[] = $warning;
        }
        return $families;
    }

    public function missingParentsWarning(Individual $person): string|null
    {
        $links = $this->links($person);
        if ($links === [] || array_filter($links, static fn (array $link): bool => $link['status'] !== 'disproven')) {
            return null;
        }
        return I18N::translate('A disproven parent–child link was excluded. No biological parent family remains.');
    }

    /** @return list<string> */
    public function parentNotices(Individual $person): array
    {
        $notices = [];
        foreach ($this->links($person) as $link) {
            if ($link['status'] === 'challenged') {
                $notices[] = I18N::translate('The parent–child link to family %s is challenged.', $link['family']->xref());
            }
        }
        if (($warning = $this->missingParentsWarning($person)) !== null) {
            $notices[] = $warning;
        }
        return $notices;
    }

    /** Ancestral family by the selected rule (E-10); complete pairs before partial ones (E-2).
     *  @return array{selected:array{string,string},pairs:list<array{string,string}>,family:Family|null,
     *      biological:bool,relationships:list<array{string,array{string,string},bool}>,
     *      relation_types:list<array{string,array{string,string},array{string|null,string|null}}>}
     */
    public function parents(Individual $person): array
    {
        if (isset($this->parents[$person->xref()])) {
            return $this->parents[$person->xref()];
        }
        $this->parentFamilies($person);
        $pairs = [];
        $relationships = [];
        $types = [];
        $candidates = [];
        foreach ($this->links($person) as $position => $link) {
            $pair = $link['pair'];
            if ($link['status'] === 'disproven' || $pair === ['', ''] || ($pair[0] !== '' && $pair[0] === $pair[1])) {
                continue;
            }
            if (!in_array($pair, $pairs, true)) {
                $pairs[] = $pair;
            }
            $biological = ParentRules::biological($link['kinds']);
            $relationships[] = [$link['family']->xref(), $pair, $biological];
            $types[] = [$link['family']->xref(), $pair, $link['kinds']];
            if ($this->rules->eligible($link['kinds'])) {
                $rank = match ($this->rules->order) {
                    ParentRules::NON_BIOLOGICAL => $biological ? 1 : 0,
                    ParentRules::SOURCE => 0,
                    default => $biological ? 0 : 1,
                };
                $complete = $pair[0] !== '' && $pair[1] !== '';
                $candidates[] = ['rank' => [$rank, $complete ? 0 : 1, $position], 'pair' => $pair,
                    'family' => $link['family'], 'biological' => $biological, 'complete' => $complete];
            }
        }
        usort($candidates, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
        $selected = $candidates[0] ?? null;
        $alternatives = array_filter($candidates, static fn (array $candidate): bool => $selected !== null
            && $candidate['complete'] && $candidate['rank'][0] === $selected['rank'][0]);
        if (count($alternatives) > 1) {
            // Collection also reads buffer generations and children. Keep the owner
            // so the chart can suppress choices outside its displayed ancestry.
            $this->parentSelectionWarnings[$person->xref()] =
                $person->canShowName() && $this->visibility->facts($person, ['NAME']) !== []
                ? I18N::translate('Several parent-family links are recorded for %s; the first eligible family is used for ancestry.',
                    $this->visibility->name($person))
                : I18N::translate('Several parent-family links are recorded for a person in the chart; the first eligible family is used for ancestry.');
        }
        return $this->parents[$person->xref()] = ['selected' => $selected['pair'] ?? ['', ''],
            'pairs' => $pairs, 'family' => $selected['family'] ?? null, 'biological' => $selected['biological'] ?? true,
            'relationships' => $relationships, 'relation_types' => $types];
    }

    /** @return list<Individual> */
    public function children(Family $family): array
    {
        $children = [];
        foreach ($this->visibility->familyLinkFacts($family, ['CHIL']) as $fact) {
            $child = $fact->target();
            if (!$child instanceof Individual || !$this->visibility->person($child)) {
                continue;
            }
            foreach ($this->parentFamilies($child) as $parents) {
                if ($parents->xref() === $family->xref()) {
                    $children[$child->xref()] = $child;
                }
            }
        }
        return array_values($children);
    }

    /** Core-authorized existence only; callers must never serialize these records.
     *  @return list<Individual>
     */
    public function privateChildren(Family $family): array
    {
        if (!$this->visibility->familyLinks($family)
            || $this->visibility->tree->getPreference('SHOW_PRIVATE_RELATIONSHIPS') !== '1') {
            return [];
        }
        $children = [];
        $links = $this->visibility->anonymousChildLinks($family);
        // The core applies its private-relationships rule here. No explicit Hidden access level.
        foreach ($family->children() as $child) {
            if (isset($links[$child->xref()]) && $child->tree()->id() === $this->visibility->tree->id()
                && !$this->visibility->person($child)) {
                $children[$child->xref()] = $child;
            }
        }
        return array_values($children);
    }

    /** Source FAMS/CHIL order of all authorized parent–child links, including STAT.
     *  @return list<array<string,mixed>>
     */
    public function familyRecords(Individual $person): array
    {
        $records = [];
        foreach ($this->spouseFamilies($person) as $family) {
            $id = $family->xref();
            if (!isset($this->familyRecords[$id])) {
                [$h, $m] = $this->partners($family);
                $father = $h?->xref() ?? '';
                $mother = $m?->xref() ?? '';
                $union = $this->union($family, '');
                $children = array_map(static fn (Individual $child): string => $child->xref(), $this->children($family));
                $this->familyRecords[$id] = ['handle' => $id, 'id' => $id,
                    'father' => $father, 'mother' => $mother,
                    'date' => $union->date, 'split' => $union->split, 'status' => $union->status,
                    'child_order_by_parents' => [['father' => $father, 'mother' => $mother, 'children' => $children]]];
            }
            $records[] = $this->familyRecords[$id];
        }
        return $records;
    }

    public function union(Family $family, string $spouse): Union
    {
        $married = false;
        $date = null;
        $split = null;
        $status = null;
        foreach ($this->visibility->facts($family, ['MARR', 'DIV', 'ANUL']) as $fact) {
            $candidate = CftDate::fromGedcom($fact->attribute('DATE'));
            if ($fact->tag() === 'FAM:MARR') {
                $married = true;
                $date = Union::earliest($date, $candidate);
            } elseif ($status === null || Union::latest($split, $candidate) === $candidate) {
                $split = Union::latest($split, $candidate);
                $status = $fact->tag() === 'FAM:ANUL' ? 'A' : 'D';
            }
        }
        return new Union($spouse, $status ?? ($married ? 'M' : 'O'), $date, $split);
    }

    /** @return list<Union> */
    public function unions(Individual $person): array
    {
        $unions = [];
        foreach ($this->spouseFamilies($person) as $family) {
            [$h, $m] = $this->partners($family);
            $spouse = $h?->xref() === $person->xref() ? $m : $h;
            if ($spouse === null || $spouse->xref() === $person->xref()) {
                continue;
            }
            $union = $this->union($family, $spouse->xref());
            if (isset($unions[$spouse->xref()])) {
                $union = $unions[$spouse->xref()]->merge($union);
                $this->warnings[] = I18N::translate('Repeated visible unions of the same couple have been combined.');
            }
            $unions[$spouse->xref()] = $union;
        }
        return array_values($unions);
    }
}
