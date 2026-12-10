<?php namespace Niainteractive\PenCatalog\Components;

use Cms\Classes\ComponentBase;
use Niainteractive\PenCatalog\Models\Item;
use Niainteractive\PenCatalog\Models\Make;
use Niainteractive\PenCatalog\Models\Settings;
use Niainteractive\PenCatalog\Models\TermGroup;
use Niainteractive\PenCatalog\Models\MemberPen;

/**
 * Sortable, filterable table of catalog entries.
 *
 * All links (sort, filter, click-through) are built server-side as plain query
 * strings, so the table works with JavaScript disabled. The login gate reads
 * the plugin setting and is OFF by default.
 */
class CatalogTable extends ComponentBase
{
    /** @var \Illuminate\Pagination\LengthAwarePaginator */
    public $items;

    /** @var array Rows prepared for the template (item + terms bucketed by group) */
    public $rows = [];

    /** @var array Rating filter choices (1-10, half points) */
    public $ratingOptions = [];

    /** @var array Column definitions */
    public $columns = [];

    /** @var array sort key => URL for the next sort direction */
    public $sortLinks = [];

    /** @var array group slug => [term slug => ['name' => ..., 'url' => ..., 'active' => bool]] */
    public $filterLinks = [];

    /** @var bool Rendered message instead of data? */
    public $restricted = false;

    /** @var \Niainteractive\PenCatalog\Models\Make|null */
    public $make;

    public function componentDetails()
    {
        return [
            'name'        => 'Pen catalog table',
            'description' => 'Sortable, filterable table of catalogue entries.',
        ];
    }

    public function defineProperties()
    {
        return [
            'perPage' => [
                'title'   => 'Rows per page',
                'default' => 50,
                'validationPattern' => '^[0-9]+$',
            ],
            'defaultSort' => [
                'title'   => 'Default sort column',
                'default' => 'model',
            ],
            'defaultDirection' => [
                'title'   => 'Default sort direction',
                'default' => 'asc',
            ],
            'baseUrl' => [
                'title'   => 'Base URL for links (leave blank for /pens)',
                'default' => '/pens',
            ],
            'sidebar' => [
                'title'       => 'Filters in a sidebar',
                'description' => 'Leave the filters out of the table block; the theme sidebar renders them.',
                'type'        => 'checkbox',
                'default'     => false,
            ],
        ];
    }

    public function onRun()
    {
        if (Settings::get('require_login', false) && !$this->userIsAllowed()) {
            $this->restricted = true;
            $this->page['catalogRestricted'] = true;
            return;
        }

        $this->loadData();
    }

    protected function userIsAllowed()
    {
        if (!$this->page || !$this->page->layout) {
            return false;
        }

        try {
            return (bool) \Niainteractive\PenCatalog\Classes\MemberAuth::user();
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function loadData()
    {
        if (Settings::get('require_login', false) && !$this->userIsAllowed()) {
            abort(403);
        }

        $limits = [
            'q'      => 100,
            'make'   => 100,
            'sort'   => 20,
            'dir'    => 4,
            'rating' => 4,
            'page'   => 6,
        ];

        foreach ($limits as $field => $maxLength) {
            $value = get($field);

            if ($value === null || $value === '') {
                continue;
            }

            if (!is_string($value) || strlen($value) > $maxLength) {
                abort(400, 'Invalid query parameter.');
            }
        }

        $rating = get('rating');

        if ($rating !== null && $rating !== '') {
            if (!is_numeric($rating) || $rating < 0 || $rating > 10) {
                abort(400, 'Invalid rating.');
            }
        }

        $page = get('page');

        if ($page !== null && $page !== '') {
            if (!ctype_digit($page) || (int) $page < 1) {
                abort(400, 'Invalid page number.');
            }
        }


        $this->rows = [];
        $this->filterLinks = [];
        $this->sortLinks = [];

        $base = rtrim((string) $this->property('baseUrl', '/pens'), '/');
        $this->page['filterBaseUrl'] = $base;
        $base = $base === '' ? '/pens' : $base;

        $sortable = ['model', 'brand', 'rating', 'inspiration', 'weight'];

        $sort = (string) get('sort');
        if (!in_array($sort, $sortable, true)) {
            $sort = (string) $this->property('defaultSort', 'model');
        }
        if (!in_array($sort, $sortable, true)) {
            $sort = 'model';
        }

        $dir = strtolower((string) get('dir')) === 'desc' ? 'desc' : 'asc';

        $query = Item::with(['brand', 'terms.group'])->where('is_published', 1);

        if ($sort === 'brand') {
            $query->leftJoin('niainteractive_pencatalog_makes as mk', 'mk.id', '=', 'niainteractive_pencatalog_items.make_id')
                  ->orderBy('mk.name', $dir)
                  ->orderBy('niainteractive_pencatalog_items.model_sort', $dir)
                  ->orderBy('niainteractive_pencatalog_items.model', $dir)
                  ->select('niainteractive_pencatalog_items.*');
        } elseif ($sort === 'model') {
            // Model sorts on the natural-sort key, not the raw string: digit runs
            // compare as numbers, so 231 sits before 1841 and M200 before M1000.
            $query->orderBy('niainteractive_pencatalog_items.model_sort', $dir)
                  ->orderBy('niainteractive_pencatalog_items.model', $dir);
        } else {
            $query->orderBy('niainteractive_pencatalog_items.' . $sort, $dir);
        }

        /* Make filter */
        $makeSlug = (string) get('make');
        if ($makeSlug !== '') {
            $make = Make::where('slug', $makeSlug)->first();
            if ($make) {
                $query->where('make_id', $make->id);
                $this->make = $make;
            } else {
                // unknown make: return nothing rather than silently ignoring the filter
                $query->whereRaw('1 = 0');
            }
        }

        /* Free-text search: make, model or inspiration */
        $q = trim((string) get('q'));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(function ($w) use ($like) {
                $w->where('niainteractive_pencatalog_items.model', 'like', $like)
                  ->orWhere('niainteractive_pencatalog_items.inspiration', 'like', $like)
                  ->orWhereHas('brand', function ($b) use ($like) {
                      $b->where('name', 'like', $like);
                  });
            });
        }

        /* Term filters: ?term[nationality]=japanese */
        $termFilters = get('term', []);

        if (!is_array($termFilters) || count($termFilters) > 50) {
            abort(400, 'Invalid filters.');
        }

        foreach ($termFilters as $groupSlug => $termSlug) {
            if (
                !is_string($groupSlug) ||
                !is_string($termSlug) ||
                strlen($groupSlug) > 100 ||
                strlen($termSlug) > 100
            ) {
                abort(400, 'Invalid filter value.');
            }

            if ($termSlug === '') {
                unset($termFilters[$groupSlug]);
            }
        }

        if (count($termFilters) > 10) {
            abort(400, 'Too many active filters.');
        }

        foreach ($termFilters as $groupSlug => $termSlug) {
            $query->whereHas('terms', function ($q) use ($groupSlug, $termSlug) {
                $q->where('slug', $termSlug)->whereHas('group', function ($g) use ($groupSlug) {
                    $g->where('slug', $groupSlug);
                });
            });
        }

        /* Rating filter */
        $rating = (float) get('rating');
        if ($rating > 0) {
            $query->where('rating', '>=', $rating);
        }

        $perPage = max(
            1,
            min(50, (int) $this->property('perPage', 50))
        );

        $this->items = $query->paginate($perPage);

        /* Prepare rows */
        foreach ($this->items as $item) {
            $byGroup = [];
            foreach ($item->terms as $term) {
                $slug = $term->group ? $term->group->slug : 'other';
                $byGroup[$slug][] = $term;
            }
            $this->rows[] = ['item' => $item, 'terms' => $byGroup];
        }

        /* Rating filter choices: 1-10 in half points, high to low */
        $this->ratingOptions = [];
        for ($r = 10; $r >= 1; $r -= 0.5) {
            $this->ratingOptions[] = $r;
        }

        /* Columns */
        $this->columns = [
            ['key' => 'brand',       'label' => 'Make',        'kind' => 'brand', 'sort' => 'brand'],
            ['key' => 'model',       'label' => 'Model',       'kind' => 'model', 'sort' => 'model'],
            ['key' => 'rating',      'label' => 'Rating',      'kind' => 'field', 'sort' => 'rating', 'suffix' => ' / 10'],
            ['key' => 'nib-type',    'label' => 'Nib Type',    'kind' => 'terms', 'group' => 'nib-type'],
            ['key' => 'ink-system',  'label' => 'Filler',      'kind' => 'terms', 'group' => 'ink-system'],
            ['key' => 'member',      'label' => 'My lists',    'kind' => 'member'],
        ];

        /* Sort links (flip direction on the active column) */
        foreach ($this->columns as $column) {
            $key = isset($column['sort']) ? $column['sort'] : null;
            if (!$key) {
                continue;
            }
            $nextDir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
            $this->sortLinks[$key] = $base . $this->queryString(
                array_merge(request()->query(), [
                    'sort' => $key,
                    'dir'  => $nextDir,
                    'page' => null,
                ])
            );
        }

        /* Filter links: every active group, capped so the page stays sane */
        $groups = TermGroup::with([
            'terms' => function ($query) {
                $query->where('is_active', 1)
                      ->orderBy('sort_order');
            }
        ])
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->get();
        foreach ($groups as $group) {
            $terms = $group->terms;
            if ($terms->isEmpty()) {
                continue;
            }
            foreach ($terms as $term) {
                $active = (isset($termFilters[$group->slug]) && $termFilters[$group->slug] === $term->slug);
                $params = request()->query();
                $params['term'] = $termFilters;
                if ($active) {
                    unset($params['term'][$group->slug]);
                } else {
                    $params['term'][$group->slug] = $term->slug;
                }
                $params['page'] = null;
                $this->filterLinks[$group->slug][$term->slug] = [
                    'name'   => $term->name,
                    'active' => $active,
                    'url'    => $base . $this->queryString($params),
                ];
            }
        }

        $this->page['rows'] = $this->rows;
        $this->page['columns'] = $this->columns;
        $this->page['sortLinks'] = $this->sortLinks;
        $this->page['filterLinks'] = $this->filterLinks;
        $this->page['ratingOptions'] = $this->ratingOptions;
        $this->page['searchQuery'] = trim((string) get('q'));
        $this->page['makeQuery'] = (string) get('make');
        $this->page['ratingQuery'] = (string) get('rating');
        $this->page['items'] = $this->items;
        $this->page['groupLabels'] = $groups->pluck('name', 'slug')->all();
        $this->page['make'] = $this->make;
        $this->page['returnUrl'] = request()->getRequestUri();

        /* Member lists: which pens the signed-in member already wants or owns */
        $this->page['canUseLists'] = (bool) \Niainteractive\PenCatalog\Classes\MemberAuth::user();
        $this->page['memberLists'] = $this->page['canUseLists']
            ? MemberPen::mapForUser(\Niainteractive\PenCatalog\Classes\MemberAuth::user()->id)
            : [];
    }

    public function onAddToList()
    {
        $user = \Niainteractive\PenCatalog\Classes\MemberAuth::user();
        if (!$user) {
            return;
        }
        $userId = $user->id;
        $list = post('list') === 'owned' ? 'owned' : 'wish';
        if ($itemId = (int) post('item_id')) {
            MemberPen::addForUser($userId, $itemId, $list);
        }
    }

    /** AJAX filter/sort refresh (progressive enhancement) */
    public function onFilter()
    {
        /*
         * The sidebar form posts over AJAX while the listing reads the query
         * string, so lift the posted values into the query bag first.
         */
        foreach ((array) post() as $key => $value) {
            request()->query->set($key, $value);
        }

        $this->loadData();

        return [
            '#catalogTable' => $this->renderPartial('@table'),
        ];
    }

    /**
     * Page link that keeps the current filters and sorting.
     */
    public function pageUrl($page)
    {
        $params = (array) get();
        unset($params['page']);
        $params['page'] = (int) $page;

        return rtrim((string) $this->property('baseUrl', '/pens'), '/') . $this->queryString($params);
    }

    protected function queryString($params)
    {
        $allowed = [
            'q',
            'make',
            'rating',
            'term',
            'sort',
            'dir',
            'page',
        ];

        $clean = array_intersect_key(
            (array) $params,
            array_flip($allowed)
        );

        $clean = array_filter($clean, function ($value) {
            return $value !== null && $value !== '';
        });

        if (isset($clean['term'])) {
            if (!is_array($clean['term'])) {
                unset($clean['term']);
            } else {
                $clean['term'] = array_filter(
                    $clean['term'],
                    function ($value) {
                        return is_string($value) && $value !== '';
                    }
                );

                ksort($clean['term']);

                if (empty($clean['term'])) {
                    unset($clean['term']);
                }
            }
        }

        ksort($clean);

        $qs = http_build_query($clean);

        return $qs === '' ? '' : '?' . $qs;
    }
}