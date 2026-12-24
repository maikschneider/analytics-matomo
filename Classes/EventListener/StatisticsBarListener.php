<?php

declare(strict_types=1);

namespace MaikSchneider\AnalyticsMatomo\EventListener;

use MaikSchneider\AnalyticsMatomo\Statistics\PageTarget;
use MaikSchneider\AnalyticsMatomo\Statistics\PageTargetResolver;
use MaikSchneider\AnalyticsMatomo\Statistics\Period;
use MaikSchneider\AnalyticsMatomo\View\StatisticsBarRenderer;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Context\PageContextFactory;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDown\DropDownToggle;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\Components\ModifyButtonBarEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Adds a loading placeholder of the statistics bar on top of the Page module.
 * The numbers are fetched afterwards by JavaScript, so a slow Matomo never
 * delays the module itself. Users switch the bar off in the module's View menu.
 */
final class StatisticsBarListener
{
    public const USER_SETTING = 'statisticsBar';
    public const PARAMETER = 'analyticsMatomoStatisticsBar';

    /**
     * Page of the current Page module request that can show the bar; the doc
     * header buttons are rendered after the module content.
     */
    private ?PageTarget $switchableTarget = null;

    public function __construct(
        private readonly PageTargetResolver $pageTargetResolver,
        private readonly StatisticsBarRenderer $renderer,
        private readonly PageRenderer $pageRenderer,
        private readonly UriBuilder $uriBuilder,
        private readonly IconFactory $iconFactory,
    ) {
    }

    #[AsEventListener('analytics-matomo/statistics-bar')]
    public function addBar(ModifyPageLayoutContentEvent $event): void
    {
        $request = $event->getRequest();
        $languageId = $this->getSelectedLanguageId($request);
        if ($languageId === null) {
            return;
        }
        $target = $this->pageTargetResolver->resolve((int)($request->getQueryParams()['id'] ?? 0), $languageId);
        if ($target === null) {
            return;
        }
        $this->switchableTarget = $target;
        $this->storeRequestedVisibility($request);
        if (!$this->isVisible()) {
            return;
        }

        $this->pageRenderer->addCssFile('EXT:analytics_matomo/Resources/Public/Css/statistics-bar.css');
        $this->pageRenderer->loadJavaScriptModule('@maikschneider/analytics-matomo/statistics-bar.js');

        $event->addHeaderContent($this->renderer->render($request, [
            'loading' => true,
            'url' => (string)$this->uriBuilder->buildUriFromRoute('ajax_analytics_matomo_statistics_bar', [
                'pageId' => $target->pageId,
                'languageId' => $target->languageId,
            ]),
            'days' => Period::DAYS[0],
        ]));
    }

    #[AsEventListener('analytics-matomo/statistics-bar-toggle')]
    public function addToggle(ModifyButtonBarEvent $event): void
    {
        if ($this->switchableTarget === null) {
            return;
        }
        $viewMenu = $this->findViewMenu($event->getButtons());
        if ($viewMenu === null) {
            return;
        }
        $visible = $this->isVisible();
        $viewMenu->addItem(GeneralUtility::makeInstance(DropDownToggle::class)
            ->setLabel($this->getLanguageService()->sL('LLL:EXT:analytics_matomo/Resources/Private/Language/locallang.xlf:bar.toggle'))
            ->setIcon($this->iconFactory->getIcon('module-analytics-matomo', IconSize::SMALL))
            ->setActive($visible)
            ->setHref((string)$this->uriBuilder->buildUriFromRoute('web_layout', [
                'id' => $this->switchableTarget->pageId,
                self::PARAMETER => $visible ? 0 : 1,
                ...$this->getLanguageParameter($this->switchableTarget->languageId),
            ])));
        $this->switchableTarget = null;
    }

    /**
     * @return array<string, int|list<int>>
     */
    private function getLanguageParameter(int $languageId): array
    {
        // TYPO3 v14 reads a list of languages, v13 a single one into the module data
        return class_exists(PageContextFactory::class) ? ['languages' => [$languageId]] : ['language' => $languageId];
    }

    private function storeRequestedVisibility(ServerRequestInterface $request): void
    {
        $requested = $request->getQueryParams()[self::PARAMETER] ?? null;
        if ($requested === null) {
            return;
        }
        $user = $this->getBackendUser();
        $user->uc['analytics_matomo'][self::USER_SETTING] = (bool)$requested;
        $user->writeUC();
    }

    /**
     * Users who may not read content elements have no View menu to switch the
     * bar on again.
     */
    private function isVisible(): bool
    {
        $user = $this->getBackendUser();
        return !$user->check('tables_select', 'tt_content')
            || (bool)($user->uc['analytics_matomo'][self::USER_SETTING] ?? true);
    }

    /**
     * Core's View menu, which holds "Show hidden content elements". Users who
     * may not read content elements have none.
     *
     * @param array<string, array<int, list<mixed>>> $buttons
     */
    private function findViewMenu(array $buttons): ?DropDownButton
    {
        $label = $this->getLanguageService()->sL('LLL:EXT:core/Resources/Private/Language/locallang_core.xlf:labels.view');
        foreach ($buttons as $groups) {
            foreach ($groups as $groupButtons) {
                foreach ($groupButtons as $button) {
                    if ($button instanceof DropDownButton && $button->getLabel() === $label) {
                        return $button;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Returns null when several languages are shown side by side, because the
     * bar is about one page URL.
     */
    private function getSelectedLanguageId(ServerRequestInterface $request): ?int
    {
        // TYPO3 v14
        $pageContext = $request->getAttribute('pageContext');
        if ($pageContext instanceof PageContext) {
            return $pageContext->hasMultipleLanguagesSelected() ? null : $pageContext->getPrimaryLanguageId();
        }

        // TYPO3 v13: "function" 2 is the language comparison view, "language" -1 means all languages
        $moduleData = $request->getAttribute('moduleData');
        if (!$moduleData instanceof ModuleData) {
            return 0;
        }
        if ((int)$moduleData->get('function') === 2) {
            return null;
        }
        return max(0, (int)$moduleData->get('language'));
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
