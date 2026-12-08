<?php

namespace RefinedDigital\CMS\Modules\Pages\Http\Repositories;

use RefinedDigital\CMS\Modules\Content\Models\Content;
use RefinedDigital\CMS\Modules\Core\Aggregates\AssetAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\ModuleAssetAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\PackageAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\SitemapXMLAggregate;
use RefinedDigital\CMS\Modules\Core\Models\Uri;
use RefinedDigital\CMS\Modules\Core\Http\Repositories\CoreRepository;
use RefinedDigital\CMS\Modules\Pages\Models\Page;
use RefinedDigital\CMS\Modules\Pages\Models\PageContentType;
use RefinedDigital\CMS\Modules\Pages\Models\PageHolder;
use RefinedDigital\CMS\Modules\Pages\Models\Template;
use RefinedDigital\CMS\Modules\Core\Enums\PageContentType as PageContentTypeEnum;
use RefinedDigital\CMS\Modules\Pages\Traits\HasContentBlocks;
use Str;
use Illuminate\Support\Arr;

class PageRepository extends CoreRepository
{
    protected $with = [];

    public function __construct()
    {
        $this->setModel('RefinedDigital\CMS\Modules\Pages\Models\Page');
    }

    // if the leaf has move holder, update the child's holder too
    public function moveChildren($id, $parent)
    {
        $new = (int)$parent['newParent'];

        if ($parent['updated'] && $new < 0) {
            $children = Page::whereParentId($id)->get();

            if ($children && $children->count()) {
                foreach ($children as $child) {
                    $child->page_holder_id = abs($new);
                    $child->save();
                }
            }
        }

    }

    public function find($id)
    {
        $page = Page::with($this->with)->find($id);

        if (isset($page->id)) {
            $page = $this->formatBranch($page, $page->page_holder_id);

            return $page;
        }

        return false;
    }


    public function getTree()
    {
        $data = collect([]);
        $holders = PageHolder::active(1)->orderBy('position', 'asc')->get();

        if ($holders && $holders->count()) {
            foreach ($holders as $pos => $holder) {

                $holder->type = 'holder';
                $holder->children = [];
                $holder->show = $pos == 0; // if we are to show the sub pages
                $holder->on = $pos == 0; // if we are on the active item
                $holder->active = (int)$holder->active;
                $holder->position = (int)$holder->position;

                // check for children
                $children = $this->getBranch($holder->id, 0);
                if ($children->count()) {
                    $holder->children = $children;
                }

                $data->push($holder);
            }
        }

        return $data;
    }


    public function getBranch($holderId = 0, $parentId = 0, $depth = 1)
    {
        $data = collect([]);

        $with = $this->with;
        $with['meta'] = function ($q) {
            $q->select('template_id', 'title', 'description', 'uri');
        };

        $pages = Page::with($with)
            ->wherePageHolderId($holderId)
            ->whereParentId($parentId)
            ->orderBy('position', 'asc')
            ->get();

        if ($pages && $pages->count()) {
            foreach ($pages as $pos => $page) {
                $page = $this->formatBranch($page, $holderId, $depth);

                $data->push($page->toArray());
            }
        }

        return $data;
    }

    public function formatBranch($page, $holderId, $depth = 1)
    {
        $page->type = 'page';
        $page->children = [];
        $page->show = false; // if we are to show the sub pages
        $page->on = false; // if we are on the active item
        $page->hide_from_menu = (int)$page->hide_from_menu;
        $page->active = (int)$page->active;
        $page->parent_holder_id = (int)$page->parent_holder_id;
        $page->page_type = (int)$page->page_type;
        $page->parent_id = (int)$page->parent_id;
        $page->position = (int)$page->position;
        $page->protected = (int)$page->protected;
        $page->depth = (int)$depth;
        $page->settings = $this->formatPageSettings($page->settings);

        // if we have a parent id of 0 we need to update the holder id to be negative
        if ($page->parent_id === 0) {
            $page->true_parent_id = 0;
            $page->parent_id = -$page->page_holder_id;
        }

        // format the meta to streamline for only what we need
        $meta = new \stdClass();
        $meta->template_id = (int)$page->meta->template_id;
        $meta->uri = $page->meta->uri;
        $meta->title = $page->meta->title;
        $meta->description = $page->meta->description;
        unset($page->meta);
        $page->meta = $meta;

        // check for children
        $children = $this->getBranch($holderId, $page->id, $depth + 1);
        if ($children->count()) {
            $page->children = $children;
        }

        return $page;
    }


    public function getPageTemplates()
    {
        return Template::whereActive(1)
            ->orderBy('position')
            ->get();
    }


    public function getContentTypes()
    {
        $data = PageContentType::whereActive(1)
            ->orderBy('position')
            ->get();

        if ($data && $data->count()) {
            $items = [];
            foreach ($data as $d) {
                $items[] = [
                    'id' => $d->id,
                    'name' => $d->name,
                ];
            }

            return $items;
        }


        return [];
    }


    public function getLeaf()
    {
        $model = new \RefinedDigital\CMS\Modules\Pages\Models\Page();
        $leaf = new \stdClass();

        $attributes = $model->getFillable();
        foreach ($attributes as $value) {
            $leaf->{$value} = null;
        }

        $leaf->newPage = true;
        $leaf->on = false;
        $leaf->show = false;
        $leaf->name = 'New Page';
        $leaf->active = 1;
        $leaf->hide_from_menu = 0;
        $leaf->hide_from_sitemap = 0;
        $leaf->page_type = 1;
        $leaf->protected = 0;
        $leaf->children = [];
        $leaf->content = [];
        $leaf->meta = new \stdClass();
        $leaf->meta->template_id = 1;
        $leaf->meta->uri = '';
        $leaf->meta->title = null;
        $leaf->meta->description = null;

        return $leaf;
    }

    public function getHolder($holder)
    {
        if (is_numeric($holder)) {
            return PageHolder::find($holder);
        } else {
            return PageHolder::whereName($holder)->first();
        }
    }


    public function findByUri($uri)
    {
        // check if we have a placeholder enabled
        // todo: integrate this into the placeholder module
        $settings = settings()->get('pages');
        if (isset($settings->enable_placeholder) && $settings->enable_placeholder->value) {
            // we want to redirect to home, so if home, load the correct page
            if (!$uri || $uri == '/') {
                $uri = 'placeholder';
            } else {
                // don't skip if the page is a footer page
                $checkUriReference = Uri::whereUri($uri)->first();
                $redirect = true;
                if (isset($checkUriReference->id)) {
                    $checkPageId = $checkUriReference->uriable_id;
                    $checkClass = $checkUriReference->uriable_type;
                    $checkPage = $checkClass::with(['meta', 'meta.template'])->find($checkPageId);
                    $redirect = !(isset($checkPage->page_holder_id) && $checkPage->page_holder_id == 2);
                }

                if ($redirect) {
                    return redirect('/');
                }

            }
        }

        // we only want the final end point uri
        $uriBits = explode('/', $uri);

        if ($uri) {
            $uri = end($uriBits);
        }

        $redirects = config('pages.redirects');
        if (isset($redirects['members'][$uri]) && auth()->check() && auth()->user()->user_level_id > 2) {
            return redirect($redirects['members'][$uri]);
        }

        if (isset($redirects['guests'][$uri]) && !auth()->check()) {
            return redirect($redirects['guests'][$uri]);
        }

        $uriReference = $this->setUriReference($uri);
        $pageId = $uriReference->uriable_id;
        $class = $uriReference->uriable_type;

        // if the class is a tag, we need to find the actual page
        if ($class == 'RefinedDigital\CMS\Modules\Tags\Models\Tag') {
            // tag uris must be page/type/tag, anything shorter has no parent page to render
            if (sizeof($uriBits) < 3) {
                abort(404);
            }

            $size = sizeof($uriBits) - 1;
            $tagReference = $uriReference;
            $tag = new \stdClass();
            $tag->name = $tagReference->name;
            $tag->type = $uriBits[$size - 1];
            $tag->uri = $tag->type . '/' . $tagReference->uri;
            $pageReference = $uriBits[$size - 2];
            $uriReference = Uri::whereUri($pageReference)->first();

            $uri = $tag->uri;

            if (!isset($uriReference->uriable_id)) {
                abort(404);
            }

            $pageId = $uriReference->uriable_id;
            $class = $uriReference->uriable_type;
        }

        // set the base href
        $baseHref = pages()->getBaseHref();

        $page = $class::with(['meta', 'meta.template'])->find($pageId);

        // abort if no page found; find() returns null when the uri row outlives a
        // soft-deleted record, and everything below dereferences the page
        if (!isset($page->id)) {
            abort(404);
        }

        $base = class_basename($page);
        $page->type = $base;
        $page->url = $baseHref . $uri;


        // if the page is a redirect page, set the session and redirect to the home page
        if ($base == 'Page' && isset($page->page_type) && $page->page_type == 2) {
            session()->put('page-redirected-from', $page->id);
            return redirect('/');
        }

        // if the site is a single pager, only render the home page if its on the sitemap holder
        $isSinglePage = (isset($settings->is_single_page) && $settings->is_single_page->value) || env('IS_SINGLE_PAGE');
        if ($isSinglePage && (int)$page->page_holder_id === 1) {
            // force the home page
            $uriReference = $this->setUriReference('/');
            $pageId = $uriReference->uriable_id;
            $class = $uriReference->uriable_type;
            $original = $page;
            $page = $class::with(['meta', 'meta.template'])->find($pageId);

            // same soft-delete case as above; the uri row can outlive the home page
            if (!isset($page->id)) {
                abort(404);
            }

            $page->is_single_page = true;
            $page->original = $original;
        }

        if (isset($tag)) {
            $page->tag = $tag;
            $page->tag->base = $baseHref . $uriReference->uri;
            $page->base = $baseHref . $uriReference->uri;
        }

        // if we are on a blog article, add in the base href for searching
        if ($class == 'RefinedDigital\Blog\Module\Models\Blog') {
            $slug = $uriReference->uri;
            $key = array_search($slug, $uriBits);
            $url = [];
            foreach ($uriBits as $k => $b) {
                if ($k < $key) {
                    $url[] = $b;
                }
            }

            // add it into page
            $page->base = $baseHref . implode('/', $url);
        }

        // is the page active?
        $abort = !$page->active;
        if (auth()->check() && auth()->user()->user_level_id < 3) {
            $abort = false;
        }

        if ($abort) {
            abort(404);
        }

        // a holder is only a menu item, so send its url to the first page under it.
        // temporary, because the first child changes whenever the tree is reordered
        if ($base == 'Page' && isset($page->page_type) && $page->page_type == 0) {
            $firstPage = $this->firstPageUnder($page);

            if (!$firstPage) {
                abort(404);
            }

            $query = request()->getQueryString();

            return redirect('/' . trim($firstPage->page_url, '/') . ($query ? '?' . $query : ''));
        }

        // check if the template exists
        if (!isset($page->meta->template)) {
            abort(404);
        } else {
            // record exists, but does the view exist
            $template = 'templates::' . $page->meta->template->source;
            if (!view()->exists($template)) {
                abort(404);
            }
        }

        $page->assetAggregate = app(AssetAggregate::class);

        // form detection used to render the whole template here, purely to grep it
        // for a form, and the controller then rendered it a second time for the
        // response. the head now carries a placeholder for module assets, so the
        // page is rendered once and PageController resolves it afterwards


        // check if we need to do a listing
        $packages = app(PackageAggregate::class);
        $path = $packages->getPackage($page->meta->template->name);
        if ($path) {
            $page->listing = collect([]);

            $repo = new $path['repository']();
            $repo->setModel($path['model']);

            if (isset($tag->type)) {
                $data = $repo->getForFrontWithTags($tag->name, $tag->type);
            } else {
                $data = $repo->getForFront();
            }
            if ($data && $data->count()) {
                $page->listing = $data;
            }
        }

        // add in some classes
        $classes = [];
        $classes[] = 'page__id--' . $page->id;
        $classes[] = 'page__template--' . Str::slug($page->meta->template->name);
        if (isset($page->has_banner)) {
            $classes[] = $page->has_banner ? 'page__has-banner' : 'page__has-no-banner';
        }

        // set some extra fun stuff to the page
        $head = pages()->getPageHeaders();

        // every page gets a self referencing canonical. page_url is already the
        // canonical path and carries no query string, so alias urls and filtered
        // or paginated requests both resolve back to the one indexable url
        if (isset($page->is_single_page)) {
            $canonical = rtrim($baseHref, '/');
        } elseif (isset($page->page_url)) {
            $canonical = rtrim($baseHref.$page->page_url, '/');
        } else {
            $canonical = rtrim(request()->url(), '/');
        }

        $head[] = '<link rel="canonical" href="'.$canonical.'"/>';
        $head[] = '<meta name="generator" content="Refined Digital">';

        $page->title = (isset($page->meta->title) && $page->meta->title) ? $page->meta->title : $page->name;

        $page->head = implode("\n\t\t", $head);

        // implode the classes into a string
        $page->classes = implode(' ', $classes);

        // add the depth, based on the url slugs
        $page->depth = sizeof($uriBits);

        // format the page settings
        $page->settings = $this->formatPageSettingsForFE($page->settings);

        // add search results, if using the search template
        if (isset($page->meta->template->name) && $page->meta->template->name === 'Search') {
            $page->search = search()->getResults();
        }

        return $page;
    }

    private function setUriReference($uri)
    {
        // the home page
        if (!$uri || $uri == '/') {
            $homePageId = config('pages.home_page_override');
            $uriReference = Uri::whereUriableId($homePageId ?? 1)
                ->whereUriableType('RefinedDigital\CMS\Modules\Pages\Models\Page')
                ->first();
        } else {
            $uriReference = Uri::whereUri($uri)->first();
        }


        if (!isset($uriReference->uriable_id)) {
            abort(404);
        }

        return $uriReference;
    }

    public function getPagesForMenu($holder, $parent = 0, $maxDepth = 10, $level = 1, $parentUrl = '', $skip = 0, $limit = 0)
    {
        $data = [];
        // only the top-level call receives skip/limit, recursion passes 0 so this is a no-op there
        $pages = self::menuPagesByParent($holder)
            ->get($parent, collect())
            ->slice($skip, $limit ?: null)
            ->values();

        $total = $pages ? $pages->count() : 0;

        if ($total) {
            $i = 0;
            // if we are at top level, parent url needs to start out as empty
            if ($parent == 0) {
                $parentUrl = '';
            }
            // setting the url for the page
            $separator = '/';

            // set the base href
            // rtrim will remove the last / - i am doing this to force the / incase we set the config to have the /
            $base = rtrim(help()->config('app.url'), '/') . '/';

            foreach ($pages as $page) {
                // models are shared via the memoised load, so mutate a copy
                $page = clone $page;
                $i++;
                if ($parent == 0) {
                    $parentUrl = '';
                }

                // if we are at top level, we don't want the starting slash
                if ($parentUrl == '') {
                    $separator = '';
                }

                // grab the url
                $url = isset($page->meta->uri) ? $page->meta->uri : '';
                $page->url = $base . $parentUrl . $separator . $url;
                $page->slug = $url;
                // if we are a holder, just set the path as a '#'
                if ($page->page_type == '0') {
                    $page->url = request()->getUri() . '#';
                }

                // set the depth
                $page->depth = $level;

                $classes = [];
                $classes[] = 'nav__item';
                $classes[] = 'nav__item--id-' . $page->id;
                $classes[] = 'nav__item--' . $i;
                $classes[] = 'nav__item--depth-' . $level;
                if ($i == 1) {
                    $classes[] = 'nav__item--first';
                }
                if ($i == $total) {
                    $classes[] = 'nav__item--last';
                }
                // check if parents are also active
                $bits = explode('/', str_replace($base, '', request()->url()));

                // check if we have an active state
                if (in_array($url, $bits)) {
                    $classes[] = 'nav__item--active';
                }

                // if we are on the home page, we should be active
                $homePageId = config('pages.home_page_override') ?? 1;
                if (request()->url() == rtrim(config('app.url'), '/') && $page->id == $homePageId) {
                    $classes[] = 'nav__item--active';
                }

                if ($level < $maxDepth) {
                    // check if we have children
                    $pUrl = $parentUrl . $separator . $url;
                    $children = $this->getPagesForMenu($holder, $page->id, $maxDepth, $level + 1, $pUrl);
                    // only add children if we have any
                    if (sizeof($children)) {
                        $page->children = $children;
                        $classes[] = 'nav__item--has-children';
                    }
                }

                $page->classes = $classes;

                $data[] = $page;
            }
        }

        return $data;
    }

    /**
     * The first page in the menu under a holder page, looking inside nested holders.
     */
    private function firstPageUnder(Page $holderPage): ?Page
    {
        foreach (self::menuPagesByParent($holderPage->page_holder_id)->get($holderPage->id, []) as $child) {
            $firstPage = $child->page_type == 0 ? $this->firstPageUnder($child) : $child;

            if ($firstPage) {
                return $firstPage;
            }
        }

        return null;
    }

    /**
     * Load every active, non-hidden page for a holder once per request, grouped by parent id.
     *
     * Static so once() memoises per holder rather than per repository instance.
     *
     * @param int $holder
     * @return \Illuminate\Support\Collection
     */
    private static function menuPagesByParent($holder)
    {
        return once(function () use ($holder) {
            return Page::with(['meta', 'meta.template'])
                ->whereActive(1)
                ->whereHideFromMenu(0)
                ->wherePageHolderId($holder)
                ->order()
                ->get()
                ->groupBy('parent_id');
        });
    }

    public function setAsPage($type)
    {
        $settings = settings()->get('site-settings');
        $baseHref = pages()->getBaseHref();

        $page = new \stdClass();
        $page->type = $type;
        $page->url = $baseHref . request()->path();
        $page->name = $type;

        $classes = [];
        $classes[] = 'page__id--' . Str::slug($type);
        $classes[] = 'page__template--' . Str::slug($type);

        // set some extra fun stuff to the page
        $head = pages()->getPageHeaders();

        $page->title = $type;

        $page->head = implode("\n\t\t", $head);

        // implode the classes into a string
        $page->classes = implode(' ', $classes);

        // add in the settings
        $page->settings = $settings;

        // add the depth, based on the url slugs
        $page->depth = 1;

        return $page;

    }

    public function getForXmlSitemap()
    {
        $data = [];
        $holders = PageHolder::whereActive(1)
            // exclude hidden pages, we do this as they are orphan pages and not good for seo
            ->where('id', '!=', 3)
            ->orderby('position', 'asc')
            ->get();

        if (sizeof($holders)) {
            foreach ($holders as $h) {
                $pages = $this->getPagesForXmlSitemap($h->id, 0);
                foreach ($pages as $p) {
                    $data[] = $p;
                }
            }
        }

        // check for any services that need xml
        $modules = app(SitemapXMLAggregate::class)->get();
        if (sizeof($modules)) {
            $baseUrl = rtrim(config('app.url'), '/');
            foreach ($modules as $module) {
                $pages = $module['model']::with('meta')->whereActive(1)->get();
                $parentUrl = $module['baseUrl'];

                foreach ($pages as $d) {
                    $url = $d->meta->uri;
                    $urls = [$baseUrl, str_replace('/', '', $parentUrl), str_replace('/', '', $url)];
                    $urls = array_filter($urls);
                    $page = new \stdClass();
                    $page->url = implode('/', $urls);
                    $page->date = $d->updated_at->toAtomString();
                    $s = sizeof($urls);
                    $page->priority = $d->meta->uri === '/' ? '1.0' : $this->getXmlSitemapPriority($s);

                    $data[] = $page;
                }
            }
        }

        return $data;
    }

    public function getPagesForXmlSitemap($holderId, $parentId, $parentUrl = '/')
    {
        $data = Page::with('meta')
            ->whereActive(1)
            ->whereHideFromSitemap(0)
            ->wherePageHolderId($holderId)
            ->whereParentId($parentId)
            ->get();

        $pages = [];
        $baseUrl = rtrim(config('app.url'), '/');
        foreach ($data as $d) {
            $url = $d->meta->uri;
            $urls = [$baseUrl, str_replace('/', '', $parentUrl), str_replace('/', '', $url)];

            if (in_array('sitemap.xml', $urls)) {
                $index = array_search('sitemap.xml', $urls);
                unset($urls[$index]);
            }
            $urls = array_filter($urls);

            $page = new \stdClass();
            $page->url = implode('/', $urls);
            $page->date = $d->updated_at->toAtomString();
            $page->page_type = $d->page_type;
            $s = sizeof($urls);
            $page->priority = $d->meta->uri === '/' ? '1.0' : $this->getXmlSitemapPriority($s);

            $children = $this->getPagesForXmlSitemap($holderId, $d->id, $url);

            $page->children = $children;
            $pages[] = $page;
        }

        return $pages;
    }

    public function getXmlSitemapPriority($depth)
    {
        $depth -= 1;
        $depths = [
            1 => '0.8',
            2 => '0.7',
            3 => '0.6',
            4 => '0.5',
            5 => '0.4',
            6 => '0.3',
            7 => '0.2',
            8 => '0.1',
        ];

        return $depths[$depth] ?? '0.01';

    }

    public function getForSelect($order = false, $orderDir = 'asc')
    {
        $data = $this->model::whereActive(1);

        if ($order) {
            $data->orderBy($order, $orderDir);
        } else {
            $data->order();
        }

        $data = $data->get();


        if (!$data->count()) {
            return [];
        }

        $items = [0 => 'Please Select'];
        foreach ($data as $item) {
            $items[$item->id] = $item->name;
        }

        return $items;
    }

    public static function dot($array, $prepend = '')
    {
        $results = [];

        foreach ($array as $key => $value) {
            if (is_array($value) && !empty($value)) {
                $results = array_merge($results, static::dot($value, $prepend . $key . '.'));
            } else {
                $results[$prepend . $key] = $value;
            }
        }

        return $results;
    }

    public function formatPageSettings($settings)
    {
        $settingConfig = config('pages.page_settings');

        if (!$settingConfig || $settingConfig && sizeof($settingConfig) < 1) {
            return [];
        }

        $keyedSettings = $this->formatPageSettingsForFE($settings);

        $config = [];
        foreach ($settingConfig as $setting) {
            $key = Str::slug($setting['name'], '_');
            $newSetting = $setting;
            $newSetting['content'] = $keyedSettings[$key] ?? null;

            // 'type' is the modern alias for page_content_type_id - accepts the
            // enum case, its int value, or the case name as a string ('select')
            if (!isset($newSetting['page_content_type_id']) && isset($newSetting['type'])) {
                $newSetting['page_content_type_id'] = PageContentTypeEnum::resolveId($newSetting['type']);
            }
            unset($newSetting['type']);

            if (isset($newSetting['options']) && $newSetting['options'] === 'forms' && function_exists('forms')) {
                $newSetting['options'] = forms()->getForSelect('content forms');
            }

            $config[] = $newSetting;
        }

        return $config;
    }

    public function store($request, $extra = [])
    {
        $request = $this->formatPageSettingsForSave($request);
        return parent::store($request, $extra);
    }

    public function update($id, $request, $extra = [])
    {
        $request = $this->formatPageSettingsForSave($request);
        return parent::update($id, $request, $extra);
    }

    private function formatPageSettingsForSave($request)
    {
        if(is_array($request)) {
            $data = $request;
        } else {
            $data = $request->all();
        }

        if (!isset($data['settings'])) {
            return $data;
        }

        $data['settings'] = is_array($data['settings'])
            ? array_map(function($item) {
                return [
                    'key' => Str::slug($item['name'], '_'),
                    'value' => $item['content']
                ];
            }, $data['settings'])
            : null
        ;

        return $data;
    }

    public function formatPageSettingsForFE($settings)
    {
        $keyedSettings = [];
        if (is_array($settings) && sizeof($settings)) {
            foreach ($settings as $item) {
                $keyedSettings[$item->key] = $item->value;
            }
        }

        return $keyedSettings;
    }

    public function duplicate($id)
    {
        $original = Page::find($id);

        if (!$original) {
            throw new \Exception('Page not found');
        }

        // Get original meta data before replicating
        $originalMeta = Uri::where('uriable_id', $id)
            ->where('uriable_type', 'RefinedDigital\CMS\Modules\Pages\Models\Page')
            ->first();

        // Create new page with duplicated attributes
        $duplicate = $original->replicate();
        $duplicate->name = $original->name . ' - Duplicate';
        $duplicate->active = $original->active;

        // Unset the meta relationship to prevent the IsPage trait from updating the original URI
        unset($duplicate->meta);

        $duplicate->save();

        // the IsPage saved() hook already created the uri row (and Spatie's HasSlug
        // made the slug unique), so only carry over what the hook can't derive from
        // the model itself. creating a second Uri here left every duplicated page
        // reachable on two urls, with renames only updating one of them
        $newMeta = Uri::whereUriableId($duplicate->id)
            ->whereUriableType('RefinedDigital\CMS\Modules\Pages\Models\Page')
            ->first();

        if ($originalMeta && $newMeta) {
            $newMeta->description = $originalMeta->description;
            $newMeta->template_id = $originalMeta->template_id;
            $newMeta->save();
        }

        // Duplicate content blocks
        $content = Content::where('contentable_id', $original->id)
            ->where('contentable_type', $original->getMorphClass())
            ->get();
        if ($content && $content->count()) {
            foreach ($content as $contentBlock) {
                Content::create([
                    'contentable_id' => $duplicate->id,
                    'contentable_type' => $contentBlock->contentable_type,
                    'content_class' => $contentBlock->content_class,
                    'position' => $contentBlock->position,
                    'data' => $contentBlock->data,
                    'field' => $contentBlock->field,
                ]);
            }
        }

        return $duplicate;
    }
}
