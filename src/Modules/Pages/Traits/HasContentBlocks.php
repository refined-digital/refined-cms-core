<?php

namespace RefinedDigital\CMS\Modules\Pages\Traits;

use Illuminate\Http\Request;
use RefinedDigital\CMS\Modules\Content\Models\Content;
use RefinedDigital\CMS\Modules\Core\Enums\PageContentType;

trait HasContentBlocks
{
    public static function bootHasContentBlocks(): void
    {
        static::saved(function ($model) {

            // only a save from the content editor carries the blocks. Any other save
            // (an active toggle, a seeder, a script) must leave them alone, not wipe them
            $key = request()->has('page') ? 'page.content' : 'content';
            if (! request()->has($key)) {
                return;
            }

            // first delete all content that matches the class and the id
            Content::whereContentableType($model::class)
                ->whereContentableId($model->id)
                ->delete();

            // the memoised blocks are stale once the rows are rewritten
            $model->contentBlockNames = null;
            $model->renderedContent = null;

            // now loop over the data and create the content
            $content = request()->input($key);

            if (\Str::isJson($content) && gettype($content) === 'string') {
                $content = json_decode($content, true);
            }

            if ($content && is_array($content) && sizeof($content)) {
                foreach ($model->transformAdminContentToRows($content) as $row) {
                    Content::create($row);
                }
            }
        });
    }

    /**
     * Converts the admin editor's content payload into contents-table row arrays.
     * Shared by the save hook and the page builder preview (which builds
     * in-memory Content models from these rows without persisting).
     *
     * @param array $content the admin JSON shape posted as page.content
     * @return array<int, array>
     */
    public function transformAdminContentToRows(array $content): array
    {
        $rows = [];

        foreach ($content as $index => $type) {
            $hasFields = isset($type['fields']) && is_array($type['fields']) && sizeof($type['fields']);

            if ($hasFields) {
                foreach ($type['fields'] as $field) {
                    if (!isset($field['content'])) {
                        continue;
                    }

                    $data = $field['content'];

                    if ((int) $field['page_content_type_id'] === PageContentType::REPEATABLE->value) {
                        if (is_array($data) && sizeof($data)) {
                            $data = array_map(function($item) {
                                $fieldData = new \stdClass();

                                foreach ($item as $key => $value) {
                                    $fieldData->{$key} = $value['content'] ?? null;

                                    if (isset($value['content_colour'])) {
                                        $fieldData->{$key.'_colour'} = $value['content_colour'];
                                    }
                                }

                                return $fieldData;
                            }, $data);
                        } else {
                            $data = [];
                        }
                    }


                    $row = [
                        'position' => $index,
                        'contentable_id' => $this->id,
                        'contentable_type' => static::class,
                        'content_class' => $type['class'],
                        'field' => $field['name'],
                        'data' => [
                            'content' => $data
                        ]
                    ];

                    if (isset($field['content_colour'])) {
                        $row['data']['colour'] = $field['content_colour'];
                    }

                    $rows[] = $row;
                }
            } else {
                // No fields - save a marker record for this content block
                $rows[] = [
                    'position' => $index,
                    'contentable_id' => $this->id,
                    'contentable_type' => static::class,
                    'content_class' => $type['class'],
                    'field' => '_marker',
                    'data' => []
                ];
            }
        }

        return $rows;
    }

    /**
     * Rendered blocks for this request, kept so the template can be rendered
     * more than once without rebuilding them.
     *
     * @var string|array|null
     */
    protected $renderedContent = null;

    /**
     * Block names for this request, read several times per render via the
     * content_blocks and has_banner appends.
     *
     * @var array|null
     */
    protected $contentBlockNames = null;

    protected function initializeHasContentBlocks(): void
    {
        $this->addToAppends([
            'content',
            'content_blocks',
            'has_banner',
        ]);
    }

    public function getHasBannerAttribute(): bool
    {
        return str_contains(strtolower($this->content_blocks[0] ?? ''), 'banner');
    }

    public function getContentBlocksAttribute(): array
    {
        return $this->contentBlockNames ??= Content::select(['content_class'])
            ->whereContentableId($this->id)
            ->whereContentableType(self::class)
            ->get()
            ->map(function ($content) {
                if (!$content->content_class) {
                    return null;
                }
                $class = new $content->content_class();
                return $class->getName();
            })
            ->filter()
            ->unique()
            ->values()
            ->toArray();
    }

    public function getContentAttribute(): string | array
    {
        // findByUri() renders the whole template once to sniff it for a form, then
        // the controller renders it again for the response. without this the blocks
        // are built twice per request: every block view, every image helper and
        // every query inside them. the result cannot change within a request, so
        // the second read is served from here
        if ($this->renderedContent !== null) {
            return $this->renderedContent;
        }

        $content = Content::select(['content_class', 'field', 'data', 'position'])
            ->whereContentableId($this->id)
            ->whereContentableType(self::class)
            ->orderBy('position')
            ->get();

        $data = $this->groupContentRows($content);

        // the builder preview renders the real front end on a refined.* route. besides the previewed record (served
        // from setRenderedContent), a template can print other records' content there, e.g. a single page site's
        // sections, so those need html too
        $routeName = request()->route()?->getName() ?? '';
        if (\Str::contains($routeName, 'refined.') && !request()->routeIs('refined.*.preview*')) {
            return $this->renderedContent = $this->formatForAdmin($data);
        }

        return $this->renderedContent = $this->formatForFE($data);
    }

    /**
     * Injects pre-rendered block HTML so the content accessor serves it instead
     * of rebuilding. Used by the page builder preview to render a template with
     * draft content on a refined.* route, where the accessor would otherwise
     * return the admin array shape.
     */
    public function setRenderedContent(string $html): void
    {
        $this->renderedContent = $html;
    }

    /**
     * Groups content rows into the [position][content_class][] shape the
     * formatters expect.
     *
     * @param iterable<\RefinedDigital\CMS\Modules\Content\Models\Content> $rows
     */
    public function groupContentRows($rows): array
    {
        $data = [];
        foreach ($rows as $item) {
            $key = $item->position;
            $key2 = $item->content_class;
            if (!isset($data[$key])){
                $data[$key] = [];
            }

            if (!isset($data[$key][$key2])) {
                $data[$key][$key2] = [];
            }

            $data[$key][$key2][] = $item;
        }

        return $data;
    }

    private function formatForAdmin($data): array
    {
        $content = [];

        foreach ($data as $position => $blocks) {
            foreach ($blocks as $type => $fields) {
                $class = new $type();
                $item = $class->getForConfig($type);

                $formattedContent = $this->formatContent($class->getFields(), $fields, true);

                foreach ($item['fields'] as $key => $field) {
                    $item['fields'][$key]['content'] = $formattedContent->{$field['field']} ?? null;
                    $pageContentTypeId = (int) $field['page_content_type_id'];

                    if (!empty($field['colour'])) {
                        $item['fields'][$key]['content_colour'] = $formattedContent->{$field['field'].'_colour'} ?? '';
                    }

                    if (
                        $pageContentTypeId === PageContentType::SELECT->value &&
                        isset($field['options']) &&
                        $field['options'] === 'forms' &&
                        function_exists('forms')
                    ) {
                        $item['fields'][$key]['options'] = forms()->getForSelect('content forms');
                    }

                    if ($pageContentTypeId === PageContentType::REPEATABLE->value) {
                        $lookup = [];
                        foreach ($field['fields'] as $f) {
                            $lookup[$f['field']] = $f;
                        }

                        $item['fields'][$key]['content'] = array_map(function ($item) use ($lookup) {
                            $newContent = $lookup;
                            foreach ($item as $key => $value) {
                                if (isset($newContent[$key])) {
                                    $newContent[$key]['content'] = $value;
                                    continue;
                                }

                                // map saved colours back onto their colour enabled field
                                if (\Str::endsWith($key, '_colour')) {
                                    $baseKey = \Str::beforeLast($key, '_colour');
                                    if (isset($newContent[$baseKey])) {
                                        $newContent[$baseKey]['content_colour'] = $value;
                                    }
                                }
                            }

                            return $newContent;
                        }, $item['fields'][$key]['content']);

                        $item['fields'][$key]['content'] = array_map(function ($item) {
                            foreach ($item as $key => $value) {
                                $item[$key]['show'] =  true;
                                if (!isset($item[$key]['content'])) {
                                    $item[$key]['content'] = '';
                                }
                                if (!empty($item[$key]['colour']) && !isset($item[$key]['content_colour'])) {
                                    $item[$key]['content_colour'] = '';
                                }
                                unset($item[$key]['field']);
                            }
                            return $item;
                        }, $item['fields'][$key]['content']);
                    }
                }

                $content[] = $item;
            }
        }

        return $content;

    }

    private function formatForFE($data): string
    {
        return $this->renderBlockRows($data);
    }

    /**
     * Renders grouped content rows to HTML, one block blade at a time. The
     * optional wrapper lets the page builder preview wrap each block's output
     * (e.g. with comment markers) without affecting front end rendering.
     *
     * @param array $grouped rows grouped via groupContentRows()
     * @param callable(string $html, int $index): string|null $wrap
     */
    public function renderBlockRows(array $grouped, ?callable $wrap = null): string
    {
        $html = '';
        $index = 0;
        foreach ($grouped as $position => $blocks) {
            foreach ($blocks as $type => $fields) {
                $class = new $type();
                $content = $this->formatContent($class->getFields(), $fields);
                $colours = $this->extractColours($fields);
                $colourStyles = $this->buildColourStyles($colours);
                $template = $class->getTemplate();

                if (view()->exists($template)) {
                    $classes = [
                        'page__block',
                        'page__block--'.\Str::kebab($class->getName()),
                    ];
                    $blockHtml = view()
                        ->make($template)
                        ->with(compact('index'))
                        ->with(compact('classes'))
                        ->with('page', $this)
                        ->with('content', $content)
                        ->with('colours', $colours)
                        ->with('colourStyles', $colourStyles)
                        ->render();
                } else {
                    $blockHtml = '<p style="color:#f00">Template "'.$template.'" does not exist</p>';
                }

                $html .= $wrap ? $wrap($blockHtml, $index) : $blockHtml;

                $index ++;

            }

        }

        return $html;
    }

    /**
     * Builds the colour map passed to front end block views.
     *
     * @param iterable<\RefinedDigital\CMS\Modules\Content\Models\Content> $content
     * @return array<string, string> e.g. ['heading_colour' => 'var(--grey-dark)']
     */
    private function extractColours($content): array
    {
        $colours = [];

        foreach ($content as $field) {
            $colour = $field->data['colour'] ?? null;

            if ($colour) {
                $key = \Str::snake($field->field);
                $colours[$key.'_colour'] = 'var(--'.$colour.')';
            }
        }

        return $colours;
    }

    /**
     * Converts the colour map into a CSS custom property declaration string
     * suitable for injecting into a <style> tag.
     *
     * @param array<string, string> $colours e.g. ['heading_colour' => 'var(--grey-dark)']
     * @return string e.g. '--heading-colour: var(--grey-dark); --title-colour: var(--grey-light);'
     */
    private function buildColourStyles(array $colours): string
    {
        $declarations = [];

        foreach ($colours as $key => $value) {
            $declarations[] = '--'.str_replace('_', '-', \Str::kebab($key)).': '.$value.';';
        }

        return implode(' ', $declarations);
    }

    private function formatContent($fields, $content, $admin = false): object
    {
        $data = new \stdClass();

        foreach ($content as $field) {
            $key = \Str::snake($field->field);
            $data->{$key} = $field->data['content'] ?? null;

            // colours are kept out of the front end content and passed to the view separately
            if ($admin && isset($field->data['colour'])) {
                $data->{$key.'_colour'} = $field->data['colour'];
            }
        }

        foreach ($fields as $field) {
            $key = \Str::snake($field['field']);

            if (!isset($data->{$key})) {
                $data->{$key} = null;
            }

            $pageContentTypeId = (int) $field['page_content_type_id'];

            if ($pageContentTypeId === PageContentType::IMAGE->value && !$admin) {
                $value = new \stdClass();
                $value->width = $field['width'] ?? null;
                $value->height = $field['height'] ?? null;
                $value->id = $data->{$key};
                $data->{$key} = $value;
            }

            if ($pageContentTypeId === PageContentType::REPEATABLE->value && !$admin) {
                $value = $data->{$key};
                $lookup = [];

                foreach ($field['fields'] as $fd) {
                    $lookup[$fd['field']] = $fd;
                }

                if (is_array($value) && sizeof($value)) {
                    foreach ($value as $index => $valueFields) {
                        foreach ($valueFields as $k => $v) {
                            if (!isset($lookup[$k])) {
                                // saved colours don't have a field definition, convert them for the front end
                                if (\Str::endsWith($k, '_colour') && $v) {
                                    $value[$index][$k] = 'var(--'.$v.')';
                                }
                                continue;
                            }
                            $lookupField = $lookup[$k];
                            if ((int) $lookupField['page_content_type_id'] === PageContentType::IMAGE->value) {
                                $itemValue = new \stdClass();
                                $itemValue->id = $v;
                                $itemValue->width = $lookupField['width'] ?? null;
                                $itemValue->height = $lookupField['height'] ?? null;
                                $value[$index][$k] = $itemValue;
                            }
                        }
                    }

                    $data->{$key} = array_map(fn ($item) => (object) $item, $value);
                }
            }
        }

        return $data;
    }

}
