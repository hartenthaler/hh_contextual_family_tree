<?php

declare(strict_types=1);

namespace Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data;

// Selection rule derived from CFT 1.1.0 cft_gramps_adapter.py (parental_families),
// upstream 04609bab4c0dd70942ae54fcda2f59e2fb54f592.
// Copyright (C) 2019-2026 José Luís Cabral de Moura Borges (original, GPL-2.0-or-later)
// Copyright (C) 2026 Hermann Hartenthaler (webtrees adapter)
// SPDX-License-Identifier: GPL-3.0-or-later

/** Which recorded parent family becomes the ancestral family (E-10). */
final readonly class ParentRules
{
    public const BIOLOGICAL = 'biological';
    public const NON_BIOLOGICAL = 'non_biological';
    public const SOURCE = 'source';

    /** Relationship kinds passed per parent; the Gramps child reference types plus rada and sealing. */
    public const KINDS = ['birth', 'adopted', 'foster', 'stepchild', 'sponsored', 'rada', 'sealing', 'unknown', 'none'];

    public function __construct(
        public string $order = self::BIOLOGICAL,
        public bool $rada = false,
        public bool $sealing = false,
    ) {
    }

    /** Settings value of the user preference: 0 biological, 1 non-biological, 2 source order. */
    public static function fromSettings(int $order, bool $rada, bool $sealing): self
    {
        return new self([self::BIOLOGICAL, self::NON_BIOLOGICAL, self::SOURCE][$order] ?? self::BIOLOGICAL,
            $rada, $sealing);
    }

    /** A family is eligible if at least one present parent has a kind that can found an ancestral family.
     *  @param array{string|null,string|null} $kinds
     */
    public function eligible(array $kinds): bool
    {
        $excluded = ['sponsored', 'none'];
        if (!$this->rada) {
            $excluded[] = 'rada';
        }
        if (!$this->sealing) {
            $excluded[] = 'sealing';
        }
        foreach ($kinds as $kind) {
            if ($kind !== null && !in_array($kind, $excluded, true)) {
                return true;
            }
        }
        return false;
    }

    /** @param array{string|null,string|null} $kinds */
    public static function biological(array $kinds): bool
    {
        foreach ($kinds as $kind) {
            if ($kind !== null && $kind !== 'birth') {
                return false;
            }
        }
        return true;
    }
}
