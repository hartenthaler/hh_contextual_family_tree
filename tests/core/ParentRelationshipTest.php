<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Http\Middleware\LoadRoutes;
use Fisharebest\Webtrees\Module\ModuleThemeInterface;
use Fisharebest\Webtrees\Module\WebtreesTheme;
use Fisharebest\Webtrees\Services\ModuleService;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\ChartDetails;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\FamilyReader;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\ParentRules;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\PersonReader;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Data\TreeReader;
use Hartenthaler\Webtrees\Module\ContextualFamilyTree\Privacy\VisibilityPolicy;
use PHPUnit\Framework\TestCase;

/** Parent relationships per parent and the ancestral family rule (E-10, #80) with komplex-erweitert.ged. */
final class ParentRelationshipTest extends TestCase
{
    private static bool $imported = false;

    protected function setUp(): void
    {
        $_SESSION = ['wt_user' => $GLOBALS['cft_admin']->id()];
        $GLOBALS['cft_module']->setEnabled(true);
        if (!self::$imported) {
            // Only the self-contained extension cases (X200 and above); the base records belong to komplex.ged.
            $file = dirname(__DIR__) . '/fixtures/komplex-erweitert.ged';
            foreach (preg_split('/\n(?=0 )/', trim((string) file_get_contents($file))) as $record) {
                if (preg_match('/^0 @X(\d+)@ (INDI|FAM)\b/', $record, $match) && (int) $match[1] >= 200) {
                    $GLOBALS['cft_importer']->importRecord($record, $GLOBALS['cft_tree'], false);
                }
            }
            self::$imported = true;
        }
        Registry::cache(new CacheFactory());
    }

    private function reader(ParentRules $rules = new ParentRules()): FamilyReader
    {
        return new FamilyReader(new VisibilityPolicy($GLOBALS['cft_tree'], $GLOBALS['cft_module']), $rules);
    }

    private function person(string $xref): Individual
    {
        $person = Registry::individualFactory()->make($xref, $GLOBALS['cft_tree']);
        self::assertNotNull($person);
        return $person;
    }

    /** @return array<string,array{string|null,string|null}> */
    private function kinds(FamilyReader $reader, string $xref): array
    {
        $kinds = [];
        foreach ($reader->parents($this->person($xref))['relation_types'] as [$family, , $types]) {
            $kinds[$family] = $types;
        }
        return $kinds;
    }

    public function testKindsPerParentFromPedigreeAdoptionAndImportTags(): void
    {
        $reader = $this->reader();
        // Step-parent adoptions: ADOP names the adopting parent, the other parent stays biological.
        self::assertSame(['birth', 'birth'], $this->kinds($reader, 'X204')['X205']);
        self::assertSame(['adopted', 'birth'], $this->kinds($reader, 'X204')['X206']);
        self::assertSame(['birth', 'adopted'], $this->kinds($reader, 'X214')['X216']);
        // Foster child and birth child in the same family.
        self::assertSame(['foster', 'foster'], $this->kinds($reader, 'X224')['X226']);
        self::assertSame(['birth', 'birth'], $this->kinds($reader, 'X229')['X226']);
        self::assertSame(['X224', 'X229'], array_map(static fn (Individual $child): string => $child->xref(),
            $reader->children(Registry::familyFactory()->make('X226', $GLOBALS['cft_tree']))));
        self::assertSame(['rada', 'rada'], $this->kinds($reader, 'X233')['X234']);
        self::assertSame(['sealing', 'sealing'], $this->kinds($reader, 'X243')['X244']);
        // _FREL/_MREL on the CHIL link apply to one parent each.
        self::assertSame(['adopted', 'birth'], $this->kinds($reader, 'X253')['X254']);
        self::assertSame(['birth', 'foster'], $this->kinds($reader, 'X255')['X254']);
    }

    public function testAncestralFamilyFollowsTheSelectedOrder(): void
    {
        $birth = ['X276', 'X277'];
        $adoptive = ['X271', 'X272'];
        self::assertSame($birth, $this->reader()->parents($this->person('X273'))['selected']);
        $parents = $this->reader(new ParentRules(ParentRules::NON_BIOLOGICAL))->parents($this->person('X273'));
        self::assertSame($adoptive, $parents['selected']);
        self::assertFalse($parents['biological']);
        // FAMC lists the birth family first.
        self::assertSame($birth, $this->reader(new ParentRules(ParentRules::SOURCE))
            ->parents($this->person('X273'))['selected']);
        // A step-parent adoption is non-biological for the pair as a whole.
        self::assertSame(['X203', 'X202'], $this->reader(new ParentRules(ParentRules::NON_BIOLOGICAL))
            ->parents($this->person('X204'))['selected']);
    }

    public function testRadaAndSealingFoundAnAncestralFamilyOnlyWhenAllowed(): void
    {
        foreach (['X233' => ['X234', ['X231', 'X232']], 'X243' => ['X244', ['X241', 'X242']]] as $xref => [$family, $pair]) {
            $parents = $this->reader()->parents($this->person($xref));
            self::assertSame(['', ''], $parents['selected']);
            // The link itself stays, so the child is still drawn in that family.
            self::assertSame([[$family, $pair, false]], $parents['relationships']);
            self::assertSame([$pair], $parents['pairs']);
            $allowed = new ParentRules(ParentRules::BIOLOGICAL, $xref === 'X233', $xref === 'X243');
            self::assertSame($pair, $this->reader($allowed)->parents($this->person($xref))['selected']);
        }
    }

    public function testPopupNamesTheKindOfEachParentRelationship(): void
    {
        // Detail links use the core routes.
        $request = (new ServerRequest('GET', 'http://localhost/index.php'))
            ->withAttribute('base_url', 'http://localhost')->withAttribute('client-ip', '127.0.0.1');
        Registry::container()->set(ServerRequestInterface::class, $request);
        Registry::container()->get(LoadRoutes::class)->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        });
        $theme = new WebtreesTheme();
        $theme->setName('webtrees');
        Registry::container()->set(ModuleThemeInterface::class, $theme);
        Registry::container()->get(ModuleService::class)->bootModules($theme);
        $visibility = new VisibilityPolicy($GLOBALS['cft_tree'], $GLOBALS['cft_module']);
        $map = (new TreeReader($visibility))->read('X227', 'X226', 2, 2026);
        $persons = (array) (new ChartDetails($visibility))->read($map)['persons'];
        // The foster child lists its birth family and its foster family; the birth child needs no list.
        $families = $persons['X224']['parents'];
        self::assertSame(['X225', 'X226'], array_column($families, 'xref'));
        self::assertSame([true, false], array_column($families, 'ancestry'));
        self::assertSame(['Birth', 'Birth'], array_column($families[0]['parents'], 'kind'));
        self::assertSame(['Foster', 'Foster'], array_column($families[1]['parents'], 'kind'));
        self::assertSame(['Father', 'Mother'], array_column($families[1]['parents'], 'role'));
        self::assertSame('X227', $families[1]['parents'][0]['person']['xref']);
        self::assertSame([], $persons['X229']['parents']);
    }

    public function testPeopleMapCarriesTheCft110Fields(): void
    {
        $visibility = new VisibilityPolicy($GLOBALS['cft_tree'], $GLOBALS['cft_module']);
        $data = (new PersonReader($visibility, new FamilyReader($visibility)))->read($this->person('X204'));
        self::assertSame([['X205', ['X201', 'X202'], true], ['X206', ['X203', 'X202'], false]],
            $data['parent_relationships']);
        self::assertTrue($data['parent_biological']);
        self::assertSame('X205', $data['parent_family_handle']);
        self::assertArrayNotHasKey('biological_parent_pairs', $data);
        self::assertArrayHasKey('has_descendants', $data);
    }
}
