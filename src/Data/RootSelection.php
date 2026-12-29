<?php

declare(strict_types=1);

namespace Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data;

// Copyright (C) 2026 Hermann Hartenthaler
// SPDX-License-Identifier: GPL-3.0-or-later

final readonly class RootSelection
{
    /** @param list<array{xref:string,h:string,m:string,label:string}> $choices
     *  @param string|null $individual the person shown alone with their ancestry (#81)
     */
    public function __construct(public array $choices, public string|null $selected,
        public string|null $focus, public string|null $message, public string|null $individual = null)
    {
    }

    public function hasRoot(): bool
    {
        return $this->selected !== null || $this->individual !== null;
    }
}
