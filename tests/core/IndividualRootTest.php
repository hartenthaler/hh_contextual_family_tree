<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Registry;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\ParentRules;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\TreeReader;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Privacy\VisibilityPolicy;
use PHPUnit\Framework\TestCase;

/** Individual and single-parent roots as the administrator's alternative to the focus child (#81). */
final class IndividualRootTest extends TestCase
{
    private static bool $imported = false;

    protected function setUp(): void
    {
        $_SESSION = ['wt_user' => $GLOBALS['cft_admin']->id()];
        $GLOBALS['cft_module']->setEnabled(true);
        if (!self::$imported) {
            foreach ([
                "0 @I_SP_GRANDPA@ INDI\n1 NAME Single /Grandfather/\n1 SEX M\n1 BIRT\n2 DATE 1900\n1 FAMS @F_SP_PARENTS@",
                "0 @I_SP_GRANDMA@ INDI\n1 NAME Single /Grandmother/\n1 SEX F\n1 BIRT\n2 DATE 1902\n1 FAMS @F_SP_PARENTS@",
                "0 @I_SP_MOTHER@ INDI\n1 NAME Single /Mother/\n1 SEX F\n1 BIRT\n2 DATE 1930\n1 FAMC @F_SP_PARENTS@\n1 FAMS @F_SP@",
                "0 @I_SP_CHILD1@ INDI\n1 NAME First /Child/\n1 SEX M\n1 BIRT\n2 DATE 1955\n1 FAMC @F_SP@",
                "0 @I_SP_CHILD2@ INDI\n1 NAME Second /Child/\n1 SEX F\n1 BIRT\n2 DATE 1958\n1 FAMC @F_SP@",
                "0 @F_SP_PARENTS@ FAM\n1 HUSB @I_SP_GRANDPA@\n1 WIFE @I_SP_GRANDMA@\n1 CHIL @I_SP_MOTHER@\n1 MARR\n2 DATE 1928",
                "0 @F_SP@ FAM\n1 WIFE @I_SP_MOTHER@\n1 CHIL @I_SP_CHILD1@\n1 CHIL @I_SP_CHILD2@",
            ] as $record) {
                $GLOBALS['cft_importer']->importRecord($record, $GLOBALS['cft_tree'], false);
            }
            self::$imported = true;
        }
        Registry::cache(new CacheFactory());
    }

    private function reader(bool $individual): TreeReader
    {
        return new TreeReader(new VisibilityPolicy($GLOBALS['cft_tree'], $GLOBALS['cft_module']), new ParentRules(),
            $individual);
    }

    public function testFocusChildModeKeepsTheFamilyOfOrigin(): void
    {
        // Without a complete family of her own: family of origin with focus child; explicit single is ignored.
        $selection = $this->reader(false)->rootFamilies('I_SP_MOTHER', null, true);
        self::assertSame('F_SP_PARENTS', $selection->selected);
        self::assertSame('I_SP_MOTHER', $selection->focus);
        self::assertNull($selection->individual);
        // The single-parent family is no root in this mode, so her children have none.
        self::assertFalse($this->reader(false)->rootFamilies('I_SP_CHILD1')->hasRoot());
    }

    public function testPersonWithoutPartnerIsShownAlone(): void
    {
        $selection = $this->reader(true)->rootFamilies('I_SP_CHILD2');
        self::assertSame('I_SP_CHILD2', $selection->individual);
        self::assertNull($selection->selected);
        self::assertTrue($selection->hasRoot());
        $map = $this->reader(true)->read('I_SP_CHILD2', null, 2, 2026);
        // A woman takes the wife's slot, as in the original.
        self::assertSame(['', 'I_SP_CHILD2'], [$map->husband, $map->wife]);
        self::assertArrayHasKey('I_SP_GRANDMA', $map->people);
        self::assertSame('I_SP_CHILD2', $map->jsonSerialize()['selection']->individual);
        self::assertArrayNotHasKey('root_children', $map->jsonSerialize());
    }

    public function testSingleParentFamilyIsARootWithItsChildren(): void
    {
        $selection = $this->reader(true)->rootFamilies('I_SP_MOTHER');
        self::assertSame('F_SP', $selection->selected);
        self::assertSame([['xref' => 'F_SP', 'h' => '', 'm' => 'I_SP_MOTHER', 'label' => 'Single Mother']],
            $selection->choices);
        $map = $this->reader(true)->read('I_SP_MOTHER', null, 2, 2026);
        self::assertSame(['', 'I_SP_MOTHER'], [$map->husband, $map->wife]);
        self::assertSame(['I_SP_CHILD1', 'I_SP_CHILD2'], $map->rootChildren);
        // On request, the person is shown alone even with a family of her own.
        self::assertSame('I_SP_MOTHER', $this->reader(true)->rootFamilies('I_SP_MOTHER', null, true)->individual);
        $dir = dirname(__DIR__, 2) . '/build/individual-root';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/single-parent.json', json_encode($map, JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/individual.json',
            json_encode($this->reader(true)->read('I_SP_CHILD2', null, 2, 2026), JSON_THROW_ON_ERROR));
    }
}
