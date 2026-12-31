<?php

declare(strict_types=1);

namespace MoonShine\MoonTrail\Pages;

use Illuminate\Http\Request;
use MoonShine\Contracts\Core\DependencyInjection\CoreContract;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Contracts\UI\FieldContract;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\MoonTrail\Enums\ActivityEvent;
use MoonShine\MoonTrail\Support\ActivityLogFilterData;
use MoonShine\MoonTrail\Support\ActivityLogFilterUrlBuilder;
use MoonShine\MoonTrail\Support\ActivityScopeResolver;
use MoonShine\MoonTrail\Support\StylesheetAsset;
use MoonShine\MoonTrail\Support\SvgIcons;
use MoonShine\MoonTrail\Support\WrapsPageComponentsInSpaceElements;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

/**
 * Index page for the Activity Log resource.
 *
 * Extends the default IndexPage to prepend a KPI stats block above the
 * standard table — showing event counts (total / created / updated /
 * deleted / other) for the last 30 days.
 */
final class MoonTrailIndexPage extends IndexPage
{
    use WrapsPageComponentsInSpaceElements;

    public function __construct(
        CoreContract $core,
        private readonly Request $request,
    ) {
        parent::__construct($core);
    }

    /**
     * Fields for the standard MoonShine filter form.
     *
     * MoonShine 5 reads filters from the index page only. MoonShine 4 also
     * uses the page definition when the page has any.
     *
     * @return iterable<int, FieldContract>
     */
    protected function filters(): iterable
    {
        $options = app(ActivityScopeResolver::class)->read();

        return [
            Select::make((string) __('moontrail::ui.field_log'), 'log_name')
                ->options($options->options('log_name'))
                ->nullable(),
            Select::make((string) __('moontrail::ui.field_event'), 'event')
                ->options($options->options('event'))
                ->nullable(),
            Select::make((string) __('moontrail::ui.field_subject_type'), 'subject_type')
                ->options($options->options('subject_type'))
                ->nullable(),
            Text::make((string) __('moontrail::ui.field_subject_id'), 'subject_id'),
            Date::make((string) __('moontrail::ui.filter_date_from'), 'date_from'),
            Date::make((string) __('moontrail::ui.filter_date_until'), 'date_until'),
        ];
    }

    /**
     * @return list<ComponentContract>
     */
    protected function topLayer(): array
    {
        $assetUrl = e($this->resolveStylesheetAssetUrl());

        $blocks = [
            FlexibleRender::make($this->renderKpiBlock()),
            FlexibleRender::make($this->renderInlineFilters()),
        ];

        $chipsHtml = $this->renderActiveFilterChips();

        if ($chipsHtml !== '') {
            $blocks[] = FlexibleRender::make($chipsHtml);
        }

        // Стили не визуальный блок. mb-6 на обёртке сохраняет зазор до кнопок индекса
        // (их LineBreak остаётся снаружи, чтобы не сложить my-4 с space-elements).
        // Заголовок страницы рисует лейаут, не topLayer.
        return [
            FlexibleRender::make("<link rel=\"stylesheet\" href=\"{$assetUrl}\">"),
            ...$this->wrapInSpaceElements($blocks, 'mb-6'),
            ...parent::topLayer(),
        ];
    }

    private function resolveStylesheetAssetUrl(): string
    {
        return StylesheetAsset::url();
    }

    /**
     * Renders inline filters row using a Blade partial.
     */
    private function renderInlineFilters(): string
    {
        $filterData = ActivityLogFilterData::fromRequestStrict($this->request);

        $read = app(ActivityScopeResolver::class)->read();
        $eventOptions = $read->options('event');

        foreach ($eventOptions as $value => $label) {
            $eventOptions[$value] = ActivityEvent::tryFrom((string) $value)?->label() ?? $label;
        }

        return view('moontrail-moonshine::pages.index-filters', [
            'logNameOptions'   => $read->options('log_name'),
            'eventOptions'     => $eventOptions,
            'currentLogName'   => $filterData->logName ?? '',
            'currentEvent'     => $filterData->event ?? '',
            'currentSearch'    => $filterData->search ?? '',
            'currentDateFrom'  => $filterData->dateFrom ?? '',
            'currentDateUntil' => $filterData->dateUntil ?? '',
        ])->render();
    }

    /**
     * Returns an HTML block of active-filter chips, or '' when no filters are applied.
     */
    private function renderActiveFilterChips(): string
    {
        $filterData = ActivityLogFilterData::fromRequestStrict($this->request);
        $urlBuilder = new ActivityLogFilterUrlBuilder($this->request->url(), $this->request);

        /** @var array<int, array{label: string, value: string, removeUrl: string}> $chips */
        $chips = [];

        foreach ($filterData->activeFilterChips() as $chipData) {
            $chips[] = [
                'label'     => $chipData['label'],
                'value'     => $chipData['value'],
                'removeUrl' => $urlBuilder->removeFilterUrl($chipData['requestKey']),
            ];
        }

        if ($chips === []) {
            return '';
        }

        return view('moontrail-moonshine::pages.filter-chips', [
            'chips'       => $chips,
            'clearAllUrl' => $urlBuilder->clearAllFiltersUrl(ActivityLogFilterData::filterRequestKeys()),
        ])->render();
    }

    private function renderKpiBlock(): string
    {
        $filterData = ActivityLogFilterData::fromRequestStrict($this->request);
        $urlBuilder = new ActivityLogFilterUrlBuilder($this->request->url(), $this->request);

        $read = app(ActivityScopeResolver::class)->read();
        $stats = $read->stats();

        if (! $read->isAvailable()) {
            return '<p>' . e((string) __('moontrail::ui.scope_unavailable')) . '</p>';
        }
        $created = (int) ($stats['created'] ?? 0);
        $updated = (int) ($stats['updated'] ?? 0);
        $deleted = (int) ($stats['deleted'] ?? 0);
        $total = (int) ($stats['total'] ?? 0);
        $other = (int) ($stats['other'] ?? 0);

        $currentEvent = $filterData->event ?? '';

        /** @var array<int, array{label: string, value: string, modifier: string, icon: string, href: ?string, isActive: bool}> $cards */
        $cards = [
            [
                'label'    => (string) __('moontrail::ui.kpi_total'),
                'value'    => (string) $total,
                'modifier' => 'ms-al-kpi-card--total',
                'icon'     => SvgIcons::document('w-5 h-5', 'text-gray-500 dark:text-gray-400'),
                'href'     => $urlBuilder->eventFilterUrl(null),
                'isActive' => $currentEvent === '',
            ],
            [
                'label'    => (string) __('moontrail::ui.kpi_created'),
                'value'    => (string) $created,
                'modifier' => 'ms-al-kpi-card--created',
                'icon'     => SvgIcons::created('w-5 h-5', 'text-emerald-600 dark:text-emerald-400'),
                'href'     => $urlBuilder->eventFilterUrl('created'),
                'isActive' => $currentEvent === 'created',
            ],
            [
                'label'    => (string) __('moontrail::ui.kpi_updated'),
                'value'    => (string) $updated,
                'modifier' => 'ms-al-kpi-card--updated',
                'icon'     => SvgIcons::updated('w-5 h-5', 'text-blue-600 dark:text-blue-400'),
                'href'     => $urlBuilder->eventFilterUrl('updated'),
                'isActive' => $currentEvent === 'updated',
            ],
            [
                'label'    => (string) __('moontrail::ui.kpi_deleted'),
                'value'    => (string) $deleted,
                'modifier' => 'ms-al-kpi-card--deleted',
                'icon'     => SvgIcons::deleted('w-5 h-5', 'text-red-600 dark:text-red-400'),
                'href'     => $urlBuilder->eventFilterUrl('deleted'),
                'isActive' => $currentEvent === 'deleted',
            ],
            [
                'label'    => (string) __('moontrail::ui.kpi_other'),
                'value'    => (string) $other,
                'modifier' => 'ms-al-kpi-card--other',
                'icon'     => SvgIcons::dotsHorizontal('w-5 h-5', 'text-orange-500 dark:text-orange-400'),
                'href'     => null,
                'isActive' => false,
            ],
        ];

        return view('moontrail-moonshine::pages.index-kpi', ['cards' => $cards])->render();
    }
}
