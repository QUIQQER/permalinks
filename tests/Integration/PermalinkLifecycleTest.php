<?php

declare(strict_types=1);

namespace QUITests\Permalinks\Integration;

use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use QUI;
use QUI\Permalinks\Permalink;
use QUI\Projects\Manager as ProjectManager;
use QUI\Projects\Project;
use QUI\Projects\Site;
use QUI\Utils\Text\XML;

class PermalinkLifecycleTest extends TestCase
{
    private const PROJECT_NAME = 'phpunit_permalinks';
    private const LANGUAGE = 'de';

    private Project&MockObject $Project;
    private Site\Edit&MockObject $RootSite;
    private Site\Edit&MockObject $FirstSite;
    private Site\Edit&MockObject $SecondSite;
    private string $table;
    private string $sitesTable;
    private string $vhostPath = '';

    /** @var array<string, mixed> */
    private array $firstSiteAttributes = [];

    protected function setUp(): void
    {
        $this->Project = $this->createMock(Project::class);
        $this->Project->method('getName')->willReturn(self::PROJECT_NAME);
        $this->Project->method('getLang')->willReturn(self::LANGUAGE);
        $this->Project->method('getVHost')->willReturn('https://permalinks.test');
        $this->Project->method('getHost')->willReturn('permalinks.test');
        $this->Project->method('getVHostPath')->willReturnCallback(fn(): string => $this->vhostPath);
        $this->Project->method('getAttribute')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'name' => self::PROJECT_NAME,
                'lang' => self::LANGUAGE,
                default => ''
            }
        );

        $this->RootSite = $this->createSite(1);
        $this->FirstSite = $this->createSite(2, $this->firstSiteAttributes);
        $this->SecondSite = $this->createSite(3);

        $this->Project->method('firstChild')->willReturn($this->RootSite);
        $this->Project->method('get')->willReturnCallback(
            fn(int $id): Site\Edit => match ($id) {
                1 => $this->RootSite,
                2 => $this->FirstSite,
                3 => $this->SecondSite,
                default => throw new QUI\Exception('Test site not found', 404)
            }
        );

        ProjectManager::$projects[self::PROJECT_NAME][self::LANGUAGE] = $this->Project;

        $this->table = QUI::getDBProjectTableName('permalinks', $this->Project, false);
        // resolved here: the project mock no longer answers in tearDown()
        $this->sitesTable = QUI::getDBProjectTableName('sites', $this->Project);
        $this->createPermalinksTable();
        QUI::getDataBaseConnection()->delete($this->table, []);
        Permalink::clearCache();
    }

    protected function tearDown(): void
    {
        $this->createPermalinksTable();
        QUI::getDataBaseConnection()->delete($this->table, []);

        if (QUI::getSchemaManager()->tablesExist([$this->sitesTable()])) {
            QUI::getSchemaManager()->dropTable($this->sitesTable());
        }

        unset(ProjectManager::$projects[self::PROJECT_NAME]);
        $this->firstSiteAttributes = [];
        $this->vhostPath = '';
        Permalink::clearCache();
    }

    public static function tearDownAfterClass(): void
    {
        $table = QUI_DB_PRFX . self::PROJECT_NAME . '_permalinks';
        $SchemaManager = QUI::getSchemaManager();

        if ($SchemaManager->tablesExist([$table])) {
            $SchemaManager->dropTable($table);
        }

        unset(ProjectManager::$projects[self::PROJECT_NAME]);
    }

    public function testPermalinkCanBeCreatedResolvedAndDeleted(): void
    {
        self::assertTrue(Permalink::setPermalinkForSite($this->FirstSite, 'permalink-target'));
        self::assertSame('permalink-target', Permalink::getPermalinkForSite($this->FirstSite));

        $ResolvedSite = Permalink::getSiteByPermalink($this->Project, 'permalink-target');
        self::assertSame($this->FirstSite, $ResolvedSite);

        Permalink::deletePermalinkForSite($this->FirstSite);

        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(404);
        Permalink::getPermalinkForSite($this->FirstSite);
    }

    public function testFirstProjectSiteCannotReceivePermalink(): void
    {
        $this->expectException(QUI\Exception::class);
        Permalink::setPermalinkForSite($this->RootSite, 'root-link');
    }

    public function testSiteCannotReceiveSecondPermalink(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'first-link');

        try {
            Permalink::setPermalinkForSite($this->FirstSite, 'second-link');
            self::fail('A site with a permalink must reject a second permalink.');
        } catch (QUI\Exception $Exception) {
            self::assertSame(409, $Exception->getCode());
        }

        self::assertSame('first-link', Permalink::getPermalinkForSite($this->FirstSite));
    }

    public function testPermalinkCannotBeAssignedToSecondSite(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'unique-link');

        try {
            Permalink::setPermalinkForSite($this->SecondSite, 'unique-link');
            self::fail('A permalink must not be assigned to two sites.');
        } catch (QUI\Exception $Exception) {
            self::assertSame(409, $Exception->getCode());
        }
    }

    public function testUrlParametersResolvePermalinkWithDefaultSuffix(): void
    {
        $link = 'parameterized-link' . QUI\Rewrite::getDefaultSuffix();

        QUI::getDataBaseConnection()->insert($this->table, [
            'id' => $this->FirstSite->getId(),
            'lang' => $this->Project->getLang(),
            'link' => $link
        ]);

        $ResolvedSite = Permalink::getSiteByPermalink($this->Project, 'parameterized-link_value');
        self::assertSame($this->FirstSite, $ResolvedSite);
    }

    public function testUnknownPermalinkThrowsNotFoundException(): void
    {
        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(404);
        Permalink::getSiteByPermalink($this->Project, 'missing-link');
    }

    public function testSaveEventsNormalizeAndPersistPermalink(): void
    {
        $this->FirstSite->setAttribute('quiqqer.permalinks.site.permalink', 'hello--world._/path');
        Permalink::onSiteSaveBefore($this->FirstSite);

        self::assertSame(
            'hello-world/path',
            $this->FirstSite->getAttribute('quiqqer.permalinks.site.permalink')
        );

        Permalink::onSave($this->FirstSite);
        self::assertSame('hello-world/path', Permalink::getPermalinkForSite($this->FirstSite));

        Permalink::onSave($this->FirstSite);
        self::assertSame('hello-world/path', Permalink::getPermalinkForSite($this->FirstSite));
    }

    public function testSaveEventIgnoresEmptyPermalink(): void
    {
        Permalink::onSave($this->FirstSite);

        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(404);
        Permalink::getPermalinkForSite($this->FirstSite);
    }

    public function testLoadAndRewriteEventsExposeStoredPermalink(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'event-link');

        Permalink::onSiteLoad($this->FirstSite);

        self::assertSame('event-link', $this->FirstSite->getAttribute('quiqqer.permalinks.site.permalink'));
        self::assertSame('event-link', $this->FirstSite->getAttribute('canonical'));

        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);
        self::assertSame($this->permalinkUrl('event-link'), $url);
    }

    public function testMissingPermalinkLeavesLoadAndRewriteValuesUntouched(): void
    {
        Permalink::onSiteLoad($this->FirstSite);

        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);

        self::assertSame([], $this->firstSiteAttributes);
        self::assertFalse($url);
    }

    public function testNotFoundRequestSelectsThePermalinkSiteAndIgnoresIrrelevantUrls(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'request-link');

        $Rewrite = $this->createMock(QUI\Rewrite::class);
        $Rewrite->expects(self::once())->method('getProject')->willReturn($this->Project);
        $Rewrite->expects(self::once())->method('setSite')->with($this->FirstSite);

        Permalink::resolveNotFound($Rewrite, '');
        Permalink::resolveNotFound($Rewrite, 'media/cache/image.jpg');
        Permalink::resolveNotFound($Rewrite, 'request-link');
    }

    public function testUnknownNotFoundRequestDoesNotSelectSite(): void
    {
        $Rewrite = $this->createMock(QUI\Rewrite::class);
        $Rewrite->expects(self::once())->method('getProject')->willReturn($this->Project);
        $Rewrite->expects(self::never())->method('setSite');

        Permalink::resolveNotFound($Rewrite, 'missing-link');
    }

    public function testNotFoundRequestWithoutProjectDoesNotSelectSite(): void
    {
        $Rewrite = $this->createMock(QUI\Rewrite::class);
        $Rewrite->expects(self::once())->method('getProject')->willReturn(null);
        $Rewrite->expects(self::never())->method('setSite');

        Permalink::resolveNotFound($Rewrite, 'request-link');
    }

    public function testTheSetupCreatesThePermalinkTableOfTheStandardProject(): void
    {
        $Standard = QUI::getProjectManager()->getStandard();
        $table = QUI::getDBProjectTableName('permalinks', $Standard, false);

        self::assertTrue(
            QUI::getSchemaManager()->tablesExist([$table]),
            'The package setup did not create ' . $table . ' from database.xml.'
        );
    }

    public function testTheLinkColumnIsIndexed(): void
    {
        $Table = QUI::getSchemaManager()->introspectTableByUnquotedName($this->table);
        $indexed = false;

        foreach ($Table->getIndexes() as $Index) {
            $columns = [];

            foreach ($Index->getIndexedColumns() as $IndexedColumn) {
                $columns[] = $IndexedColumn->getColumnName()->getIdentifier()->getValue();
            }

            if ($columns === ['link']) {
                $indexed = true;
            }
        }

        self::assertTrue($indexed);
    }

    public function testSavingAnotherPermalinkChangesIt(): void
    {
        $this->FirstSite->setAttribute('quiqqer.permalinks.site.permalink', 'old-link');
        Permalink::onSave($this->FirstSite);

        $this->FirstSite->setAttribute('quiqqer.permalinks.site.permalink', 'new-link');
        Permalink::onSave($this->FirstSite);

        self::assertSame('new-link', Permalink::getPermalinkForSite($this->FirstSite));
        self::assertSame($this->FirstSite, Permalink::getSiteByPermalink($this->Project, 'new-link'));
    }

    public function testAPermalinkOfAnotherSiteIsNotTakenOver(): void
    {
        Permalink::setPermalinkForSite($this->SecondSite, 'taken-link');
        Permalink::setPermalinkForSite($this->FirstSite, 'own-link');

        try {
            Permalink::changePermalinkForSite($this->FirstSite, 'taken-link');
            self::fail('A permalink of another site must not be taken over.');
        } catch (QUI\Exception $Exception) {
            self::assertSame(409, $Exception->getCode());
        }

        self::assertSame('own-link', Permalink::getPermalinkForSite($this->FirstSite));
        self::assertSame('taken-link', Permalink::getPermalinkForSite($this->SecondSite));
    }

    public function testTooLongPermalinksAreRejected(): void
    {
        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(400);

        Permalink::setPermalinkForSite($this->FirstSite, str_repeat('a', Permalink::MAX_LENGTH + 1));
    }

    public function testThePermalinkIsRemovedWhenTheSiteIsDestroyed(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'destroyed-link');
        Permalink::setPermalinkForSite($this->SecondSite, 'kept-link');

        Permalink::onSiteDestroy($this->FirstSite);

        self::assertSame('kept-link', Permalink::getPermalinkForSite($this->SecondSite));

        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(404);
        Permalink::getSiteByPermalink($this->Project, 'destroyed-link');
    }

    public function testPermalinksOfMissingSitesAreRemoved(): void
    {
        // a sites table of an aborted run must not break the test
        if (QUI::getSchemaManager()->tablesExist([$this->sitesTable()])) {
            QUI::getSchemaManager()->dropTable($this->sitesTable());
        }

        $Sites = new Table($this->sitesTable());
        $Sites->addColumn('id', 'bigint');
        QUI::getSchemaManager()->createTable($Sites);
        QUI::getDataBaseConnection()->insert($this->sitesTable(), ['id' => 2]);

        $Connection = QUI::getDataBaseConnection();
        $Connection->insert($this->table, ['id' => 2, 'lang' => self::LANGUAGE, 'link' => 'existing-site']);
        $Connection->insert($this->table, ['id' => 3, 'lang' => self::LANGUAGE, 'link' => 'destroyed-site']);
        $Connection->insert($this->table, ['id' => 3, 'lang' => 'en', 'link' => 'other-language']);

        self::assertSame(1, Permalink::removeOrphans($this->Project));

        $links = $Connection->fetchFirstColumn(
            'SELECT link FROM ' . QUI\Utils\Doctrine::quoteIdentifier($this->table) . ' ORDER BY link'
        );

        self::assertSame(['existing-site', 'other-language'], $links);
    }

    public function testASiteStillLoadsWithoutThePermalinkTable(): void
    {
        QUI::getSchemaManager()->dropTable($this->table);

        Permalink::onSiteLoad($this->FirstSite);

        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);

        self::assertSame([], $this->firstSiteAttributes);
        self::assertFalse($url);
    }

    public function testTheResolverReportsWhetherASiteWasSet(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'reported-link');

        $Rewrite = $this->createMock(QUI\Rewrite::class);
        $Rewrite->method('getProject')->willReturn($this->Project);

        self::assertTrue(Permalink::resolveNotFound($Rewrite, 'reported-link'));
        self::assertFalse(Permalink::resolveNotFound($Rewrite, 'unknown-link'));
        self::assertFalse(Permalink::resolveNotFound($Rewrite, ''));
    }

    public function testTheCoreUrlEventReachesThePermalinkHandler(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'core-event-link');

        // register the handlers exactly as declared in events.xml and fire the event
        // with the name and arguments of Site::getUrlRewritten()
        $Events = new QUI\Events\Event();
        $Xml = simplexml_load_file(dirname(__DIR__, 2) . '/events.xml');
        self::assertNotFalse($Xml);

        foreach ($Xml->event as $Event) {
            $Events->addEvent((string)$Event['on'], ltrim((string)$Event['fire'], '\\'));
        }

        $url = false;
        $Events->fireEvent('siteGetUrlRewritten', [$this->FirstSite, &$url, [], []]);

        self::assertSame($this->permalinkUrl('core-event-link'), $url);
    }

    public function testUrlsWithParametersKeepTheRegularUrl(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'paged-link');

        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url, ['page' => 2]);
        self::assertFalse($url);

        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url, [], ['sort' => 'date']);
        self::assertFalse($url);
    }

    public function testAUrlOfAnotherHandlerIsKept(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'second-handler-link');

        $url = '/set-by-another-handler';
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);

        self::assertSame('/set-by-another-handler', $url);
    }

    public function testThePermalinkUrlCarriesTheLanguagePath(): void
    {
        $this->vhostPath = 'en';
        Permalink::setPermalinkForSite($this->FirstSite, 'language-link');

        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);

        self::assertSame($this->permalinkUrl('en/language-link'), $url);
    }

    public function testAChangedPermalinkIsNotServedFromTheCache(): void
    {
        Permalink::setPermalinkForSite($this->FirstSite, 'cached-link');
        self::assertSame('cached-link', Permalink::getPermalinkForSite($this->FirstSite));

        Permalink::changePermalinkForSite($this->FirstSite, 'changed-link');
        self::assertSame('changed-link', Permalink::getPermalinkForSite($this->FirstSite));

        Permalink::deletePermalinkForSite($this->FirstSite);

        $this->expectException(QUI\Exception::class);
        $this->expectExceptionCode(404);
        Permalink::getPermalinkForSite($this->FirstSite);
    }

    public function testASiteWithoutPermalinkIsLookedUpOncePerRequest(): void
    {
        $url = false;
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);

        // a permalink written past the package API is not seen until the cache is cleared
        QUI::getDataBaseConnection()->insert($this->table, [
            'id' => 2,
            'lang' => self::LANGUAGE,
            'link' => 'external-link'
        ]);

        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);
        self::assertFalse($url);

        Permalink::clearCache();
        Permalink::onSiteGetUrlRewritten($this->FirstSite, $url);
        self::assertSame($this->permalinkUrl('external-link'), $url);
    }

    public function testUrlNormalizationKeepsPathSeparators(): void
    {
        self::assertSame('hello-world/path', Permalink::clearPermaLinkUrl('hello--world._/path'));
        self::assertSame(
            'hello-world/path',
            Permalink::clearPermaLinkUrl('hello--world._/path', $this->Project)
        );
    }

    /**
     * @param array<string, mixed>|null $attributes
     */
    private function createSite(int $id, ?array &$attributes = null): Site\Edit&MockObject
    {
        $attributes ??= [];
        $Site = $this->createMock(Site\Edit::class);
        $Site->method('getId')->willReturn($id);
        $Site->method('getProject')->willReturn($this->Project);
        $Site->method('getAttribute')->willReturnCallback(
            static function (string $name) use (&$attributes): mixed {
                return $attributes[$name] ?? false;
            }
        );
        $Site->method('setAttribute')->willReturnCallback(
            static function (string $name, mixed $value) use (&$attributes): void {
                $attributes[$name] = $value;
            }
        );

        return $Site;
    }

    /**
     * Creates the table exactly like the package setup does: from the package database.xml
     * through the core import, so a definition the database rejects fails here as well.
     */
    private function createPermalinksTable(): void
    {
        $SchemaManager = QUI::getSchemaManager();

        if ($SchemaManager->tablesExist([$this->table])) {
            return;
        }

        $definition = XML::getDataBaseFromXml(dirname(__DIR__, 2) . '/database.xml')['projects'][0];

        $Import = new \ReflectionMethod(XML::class, 'importDataBaseTable');
        $Import->invoke(null, $this->table, $definition);
    }

    /**
     * CLI has no request project, so the core and the permalink build absolute URLs
     */
    private function permalinkUrl(string $path): string
    {
        return 'https://permalinks.test' . URL_DIR . $path;
    }

    private function sitesTable(): string
    {
        return $this->sitesTable;
    }
}
