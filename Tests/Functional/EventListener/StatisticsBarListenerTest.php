<?php

declare(strict_types=1);

namespace MaikSchneider\AnalyticsMatomo\Tests\Functional\EventListener;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContextFactory;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDown\DropDownToggle;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class StatisticsBarListenerTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'dashboard',
    ];

    protected array $testExtensionsToLoad = [
        'maikschneider/analytics-matomo',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/analytics_matomo/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Database.csv');
        $backendUser = $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    #[Test]
    public function addsLoadingBarWithAjaxUrlOfTheSelectedLanguage(): void
    {
        $html = $this->dispatch(2, [1]);

        self::assertStringContainsString('tx-analytics-matomo--loading', $html);
        self::assertMatchesRegularExpression('#data-url="/typo3/ajax/analytics-matomo/statistics-bar\?token=\w+&pageId=2&languageId=1"#', html_entity_decode($html));
    }

    #[Test]
    public function addsNothingForPagesWithoutUrl(): void
    {
        self::assertSame('', $this->dispatch(4, [0]));
    }

    #[Test]
    public function addsNothingWithoutPageStatisticsPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(4);

        self::assertSame('', $this->dispatch(2, [0]));
    }

    #[Test]
    public function addsBarForEditorsWithPageStatisticsPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(3);

        self::assertStringContainsString('tx-analytics-matomo--loading', $this->dispatch(2, [0]));
    }

    #[Test]
    public function addsNothingInLanguageComparison(): void
    {
        self::assertSame('', $this->dispatch(2, [0, 1]));
    }

    #[Test]
    public function addsStylesheetAndJavaScriptModule(): void
    {
        $this->dispatch(2, [0]);

        $state = $this->get(PageRenderer::class)->getState();
        // TYPO3 v14 stores EXT: paths as PKG: paths
        self::assertMatchesRegularExpression(
            '#(EXT:analytics_matomo/|PKG:maikschneider/analytics-matomo:)Resources/Public/Css/statistics-bar\.css#',
            implode(',', array_keys($state['cssFiles']))
        );
        self::assertStringContainsString('@maikschneider/analytics-matomo/statistics-bar.js', (string)json_encode($state['javaScriptRenderer'], JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function addsNothingWhenSwitchedOff(): void
    {
        $GLOBALS['BE_USER']->uc['analytics_matomo']['statisticsBar'] = false;

        self::assertSame('', $this->dispatch(2, [0]));
        $state = $this->get(PageRenderer::class)->getState();
        self::assertStringNotContainsString('statistics-bar', implode(',', array_keys($state['cssFiles'])));
        self::assertStringNotContainsString('statistics-bar', (string)json_encode($state['javaScriptRenderer'], JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function keepsTheChoiceOfTheViewMenuPerUser(): void
    {
        self::assertSame('', $this->dispatch(2, [0], ['analyticsMatomoStatisticsBar' => '0']));

        $this->setUpBackendUser(1);
        self::assertSame('', $this->dispatch(2, [0]));

        $this->setUpBackendUser(3)->groupData['tables_select'] .= ',tt_content';
        self::assertStringContainsString('tx-analytics-matomo--loading', $this->dispatch(2, [0]));

        $this->setUpBackendUser(1);
        self::assertStringContainsString('tx-analytics-matomo--loading', $this->dispatch(2, [0], ['analyticsMatomoStatisticsBar' => '1']));
    }

    #[Test]
    public function showsTheBarToUsersWithoutViewMenuEvenWhenSwitchedOff(): void
    {
        $GLOBALS['BE_USER'] = $this->setUpBackendUser(3);
        $GLOBALS['BE_USER']->uc['analytics_matomo']['statisticsBar'] = false;

        self::assertStringContainsString('tx-analytics-matomo--loading', $this->dispatch(2, [0]));

        $GLOBALS['BE_USER']->groupData['tables_select'] .= ',tt_content';
        self::assertSame('', $this->dispatch(2, [0]));
    }

    #[Test]
    public function keepsTheShownLanguageInTheToggle(): void
    {
        $this->dispatch(2, [1]);
        $toggle = $this->findToggle();

        self::assertNotNull($toggle);
        $query = [];
        parse_str((string)parse_url((string)$toggle->getHref(), PHP_URL_QUERY), $query);
        // TYPO3 v14 reads the "languages" list, v13 the module data "language"
        if (class_exists(PageContextFactory::class)) {
            self::assertSame(['1'], $query['languages'] ?? null);
        } else {
            self::assertSame('1', $query['language'] ?? null);
        }
    }

    #[Test]
    public function addsActiveToggleToTheViewMenu(): void
    {
        $this->dispatch(2, [0]);
        $toggle = $this->findToggle();

        self::assertNotNull($toggle);
        self::assertTrue($toggle->isActive());
        self::assertSame('Show Matomo statistics', $toggle->getLabel());
        self::assertStringContainsString('id=2&analyticsMatomoStatisticsBar=0', (string)$toggle->getHref());
    }

    #[Test]
    public function addsInactiveToggleWhenSwitchedOff(): void
    {
        $GLOBALS['BE_USER']->uc['analytics_matomo']['statisticsBar'] = false;
        $this->dispatch(2, [0]);
        $toggle = $this->findToggle();

        self::assertNotNull($toggle);
        self::assertFalse($toggle->isActive());
        self::assertStringContainsString('id=2&analyticsMatomoStatisticsBar=1', (string)$toggle->getHref());
    }

    #[Test]
    public function addsNoToggleForPagesWithoutBar(): void
    {
        $this->dispatch(4, [0]);

        self::assertNull($this->findToggle());
    }

    /**
     * Renders a doc header with core's View menu, as the Page module does after its content
     */
    private function findToggle(): ?DropDownToggle
    {
        $request = $this->createRequest(2, [0]);
        $languageService = $GLOBALS['LANG'];
        $viewMenu = GeneralUtility::makeInstance(DropDownButton::class)
            ->setLabel($languageService->sL('LLL:EXT:core/Resources/Private/Language/locallang_core.xlf:labels.view'))
            ->setShowLabelText(true)
            ->addItem(GeneralUtility::makeInstance(DropDownToggle::class)->setLabel('Show hidden content elements')->setHref('#'));
        $buttonBar = $this->get(ModuleTemplateFactory::class)->create($request)->getDocHeaderComponent()->getButtonBar();
        $buttonBar->addButton($viewMenu, ButtonBar::BUTTON_POSITION_RIGHT);

        // TYPO3 v13 takes no request
        foreach ($buttonBar->getButtons($request)[ButtonBar::BUTTON_POSITION_RIGHT][1] as $button) {
            if ($button instanceof DropDownButton) {
                foreach ($button->getItems() as $item) {
                    if ($item instanceof DropDownToggle && str_contains((string)$item->getHref(), 'analyticsMatomoStatisticsBar')) {
                        return $item;
                    }
                }
            }
        }
        return null;
    }

    /**
     * @param list<int> $languageIds
     * @param array<string, string> $queryParams
     */
    private function dispatch(int $pageId, array $languageIds, array $queryParams = []): string
    {
        $request = $this->createRequest($pageId, $languageIds, $queryParams);
        // The page context is a constructor argument since TYPO3 14.3.12, older versions ignore it
        $pageContext = array_filter([$request->getAttribute('pageContext')]);
        // @phpstan-ignore arguments.count (count of the unpacked list depends on the TYPO3 version)
        $event = new ModifyPageLayoutContentEvent($request, $this->get(ModuleTemplateFactory::class)->create($request), ...$pageContext);
        $this->get(EventDispatcherInterface::class)->dispatch($event);

        return $event->getHeaderContent();
    }

    /**
     * Builds the request the Page module hands to the event. TYPO3 v13 keeps the
     * selected language and view in the module data, v14 in the page context.
     *
     * @param list<int> $languageIds
     * @param array<string, string> $queryParams
     */
    private function createRequest(int $pageId, array $languageIds, array $queryParams = []): ServerRequestInterface
    {
        $module = $this->get(ModuleProvider::class)->getModule('web_layout');
        self::assertNotNull($module);
        $request = (new ServerRequest('https://example.com/typo3/module/web/layout?id=' . $pageId))
            ->withQueryParams(['id' => (string)$pageId] + $queryParams)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams(['HTTP_HOST' => 'example.com', 'HTTPS' => 'on']))
            ->withAttribute('route', new Route('/module/web/layout', ['packageName' => 'typo3/cms-backend']))
            ->withAttribute('module', $module)
            ->withAttribute('site', $this->get(SiteFinder::class)->getSiteByPageId($pageId))
            ->withAttribute('moduleData', new ModuleData('web_layout', [
                'function' => count($languageIds) > 1 ? 2 : 1,
                'language' => $languageIds[0],
            ]));
        if (class_exists(PageContextFactory::class)) {
            $request = $request->withAttribute('pageContext', $this->get(PageContextFactory::class)->createWithLanguages($request, $pageId, $languageIds, $GLOBALS['BE_USER']));
        }
        return $request;
    }
}
