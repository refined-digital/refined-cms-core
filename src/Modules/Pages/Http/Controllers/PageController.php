<?php

namespace RefinedDigital\CMS\Modules\Pages\Http\Controllers;

use RefinedDigital\CMS\Modules\Core\Http\Controllers\CoreController;
use RefinedDigital\CMS\Modules\Pages\Http\Repositories\PageRepository;
use Illuminate\Http\Request;

class PageController extends CoreController
{
    protected $model = 'RefinedDigital\CMS\Modules\Pages\Models\Page';
    protected $prefix = 'pages::';
    protected $route = 'pages';
    protected $heading = 'Pages';
    protected $button = '';

    protected $pageRepository;


    public function __construct(PageRepository $pageRepository)
    {
        $this->pageRepository = $pageRepository;
        $this->pageRepository->setModel($this->model);

        $this->routes = new \stdClass();
        $this->routes->store = route('refined.'.$this->route.'.store');
        $this->routes->update = 'refined.'.$this->route.'.update';
        $this->routes->sort = route('refined.'.$this->route.'.position');
        $this->routes->index = route('refined.'.$this->route.'.index');
    }


    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {

        $config = $this->getConfig();

        // get the data listing
        $data = $this->pageRepository->getAll();
        $config['data'] = $data;
        $config['showHeader'] = false;


        return parent::loadView('index', $config);
    }

    /**
     * Pages are added in the page tree on the index, the generic create form
     * can't render a page.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function create()
    {
        return redirect()->route('refined.pages.index');
    }

    /**
     * Pages are edited in the page tree on the index, the generic edit form
     * can't render a page.
     *
     * @param  mixed  $item
     * @return \Illuminate\Http\RedirectResponse
     */
    public function edit($item)
    {
        return redirect()->route('refined.pages.index');
    }

    /**
     * Store the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
            $item = $this->pageRepository->store($request->input('page'));
        try {
        } catch (\Exception $e) {
            return response()->json([
                'success' => 0,
                'msg' => $e->getMessage()
            ]);
        }

        return response()->json([
            'success' => 1,
            'leaf' => $this->pageRepository->find($item->id)
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
            $item = $this->pageRepository->update($id, $request->input('page'));
        try {

            if ($request->has('parent')) {
                $this->pageRepository->moveChildren($id, $request->input('parent'));
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => 0,
                'msg' => $e->getMessage()
            ]);
        }

        return response()->json([
            'success' => 1,
            'leaf' => $this->pageRepository->find($id)
        ]);
    }

    /**
     * Updates the parent.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function updateParent(Request $request, $id)
    {
        try {
            $this->pageRepository->update($id, $request->input('page'));
            if ($request->has('parent')) {
                $this->pageRepository->moveChildren($id, $request->input('parent'));
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => 0,
                'msg' => $e->getMessage()
            ]);
        }

        return response()->json([
            'success' => 1,
            'leaf' => $this->pageRepository->find($id)
        ]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if ($this->pageRepository->destroy($id)) {
            return response()->json([
                'success' => 1,
            ]);
        }

        return response()->json([
            'success' => 0,
            'msg'   => 'Failed to delete'
        ]);
    }

    /**
     * Gets the tree
     *
     * @return array
     */
    public function getTree()
    {
        $data = $this->pageRepository->getTree();
        $templates = $this->pageRepository->getPageTemplates();
        $types = $this->pageRepository->getContentTypes();
        $leaf = $this->pageRepository->getLeaf();
        $forms = [];

        if (class_exists('\\RefinedDigital\\FormBuilder\\Module\\Http\\Repositories\\FormBuilderRepository')) {
          $formRepo = new \RefinedDigital\FormBuilder\Module\Http\Repositories\FormBuilderRepository();
          $forms = $formRepo->getForTree();
        }

        return response()->json([
            'tree'      => $data,
            'templates' => $templates,
            'forms'     => $forms,
            'types'     => $types,
            'leaf'      => $leaf,
        ]);
    }

    public function getTreeBasic()
    {
        $data = $this->pageRepository->getTree();


        if (class_exists('\\RefinedDigital\\FormBuilder\\Module\\Http\\Repositories\\FormBuilderRepository')) {
            $formRepo = new \RefinedDigital\FormBuilder\Module\Http\Repositories\FormBuilderRepository();
            $forms = $formRepo->getForTree();
            array_shift($forms);

            if (sizeof($forms)) {
                $children = [];
                foreach ($forms as $form) {
                    $child = new \stdClass();
                    $child->id = $form['id'];
                    $child->name = $form['name'];
                    $child->meta = new \stdClass();
                    $child->meta->uri = '[forms:'.\Str::slug($form['name']).']';
                    $child->hide_from_menu = false;
                    $child->on = false;
                    $child->active = true;
                    $child->children = [];
                    $child->depth = 1;
                    $child->page_holder_id = 9999;
                    $children[] = $child;
                }
                $formData = new \stdClass();
                $formData->id = 9999;
                $formData->active = true;
                $formData->position = sizeof($data);
                $formData->name = 'Forms';
                $formData->type = 'holder';
                $formData->on = false;
                $formData->show = false;
                $formData->children = $children;
                $data[] = $formData;
            }
        }

        // add in the page settings, but only for file types
        $settings = json_decode(json_encode(settings()->get('pages')), true);
        if (is_array($settings) && sizeof($settings)) {
            $filtered = array_filter($settings, function($item) {
                return $item['type'] === 'File';
            });

            if (sizeof($filtered)) {
                $children = [];
                foreach ($filtered as $index => $item) {
                    $child = new \stdClass();
                    $child->id = (int) ('9998'.$index);
                    $child->name = $item['name'];
                    $child->meta = new \stdClass();
                    $child->meta->uri = '[settings:pages:'.\Str::slug($item['name']).']';
                    $child->hide_from_menu = false;
                    $child->on = false;
                    $child->active = true;
                    $child->children = [];
                    $child->depth = 1;
                    $child->page_holder_id = 9998;
                    $children[] = $child;
                }
                $formData = new \stdClass();
                $formData->id = 9998;
                $formData->active = true;
                $formData->position = sizeof($data);
                $formData->name = 'Settings';
                $formData->type = 'holder';
                $formData->on = false;
                $formData->show = false;
                $formData->children = $children;
                $data[] = $formData;
            }
        }



        return response()->json($data);
    }



    /**
     * Renders the page based on the uri
     *
     * @return array
     */
    public function render($uri = false)
    {
        if (env('PUBLIC_URL') && env('SHOPIFY_ACCESS_TOKEN')) {
            return redirect('/refined/pages');
        }

        if (isset($_SERVER['REQUEST_URI']) && $_SERVER['REQUEST_URI'] == '//') {
            return redirect('/');
        }

        // the rendering of the page stuff
        $page = $this->pageRepository->findByUri($uri);

        if (class_basename($page) == 'RedirectResponse') {
            return $page;
        }

        // the uri lookup only uses the last segment, so any prefix, case or
        // slash variant of a page url resolves — an unbounded crawlable url
        // space. collapse every variant onto the canonical path with one
        // permanent redirect. this lives here, not in findByUri, because the
        // builder preview and the api resolve pages through findByUri from
        // urls that are never the page's own. tags and single-page sites
        // legitimately serve a page under a non-canonical url
        if (!isset($page->tag) && !isset($page->is_single_page) && isset($page->page_url)) {
            $canonicalPath = '/' . trim($page->page_url, '/');
            // raw REQUEST_URI, because request()->path() strips the leading
            // slashes and case this exists to catch
            $requestPath = strtok(request()->server('REQUEST_URI') ?: '/', '?') ?: '/';

            if ($requestPath !== $canonicalPath) {
                $query = request()->getQueryString();

                return redirect($canonicalPath . ($query ? '?' . $query : ''), 301);
            }
        }

        // the first block heading of this render claims the h1
        format()->resetHeadingTag();

        $view = view('templates::'.$page->meta->template->source)
                    ->with(compact('page'))->render();

        // the form builder loads its own css and js inline, deduped through the
        // container, so the cms does not queue those. recaptcha is the exception:
        // nothing else emits it, and it is only needed when a rendered form asked
        // for it, which cannot be known until the page is built
        if (isset($page->assetAggregate) && \Str::contains($view, '_captcha')) {
            $page->assetAggregate->addModuleScript(
                'recaptcha',
                'https://www.google.com/recaptcha/api.js?render='.e(config('form-builder.recaptcha_site_key')),
                ['async', 'defer']
            );
        }

        // modules can register assets at any point while the body renders. the
        // head carries a placeholder for them, resolved here now the page exists,
        // which is what lets the page be rendered once instead of twice
        return $page->assetAggregate->resolvePlaceholders($view);
    }

    /**
     * Attempts to generate the xml sitemap
     *
     * @return array
     */
    public function xmlSitemap()
    {
        $data = $this->pageRepository->getForXmlSitemap();

        $content = view()
                ->make('pages::xml-sitemap.index')
                ->with(compact('data'))
        ;

        return response($content)
                ->header('Content-type','text/xml')
        ;

    }

    /**
     * Duplicate the specified resource
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function duplicate($id)
    {
        try {
            $duplicate = $this->pageRepository->duplicate($id);
            $leaf = $this->pageRepository->find($duplicate->id);

            return response()->json([
                'success' => 1,
                'leaf' => $leaf,
                'message' => 'Page duplicated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => 0,
                'msg' => $e->getMessage()
            ]);
        }
    }
}
