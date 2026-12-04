<?php

namespace RefinedDigital\CMS\Modules\Core\Helpers;

use Illuminate\Http\Response;
use RefinedDigital\CMS\Modules\Core\Aggregates\AssetAggregate;
use RefinedDigital\CMS\Modules\Core\Traits\HasSettings;
use RefinedDigital\CMS\Modules\Pages\Aggregates\PageAggregate;
use RefinedDigital\CMS\Modules\Pages\Models\Page;
use RefinedDigital\CMS\Modules\Pages\Http\Repositories\PageRepository;

// templates written for a Page model read it like an array, e.g. $page['content_blocks']
class Page404 implements \ArrayAccess {

    use HasSettings;

    public $id = 0;
    public $title = 'Error';
    public $content = '';
    public $classes = '';
    public $settings = [];
    public $head = '';

    public function __construct($title, $statusCode = 404)
    {
        $head = pages()->getPageHeaders();

        $this->title = $title;
        $this->head = implode("\n\t\t", $head);
        $this->classes = 'page__error--'.$statusCode;
        $this->settings = settings()->get('pages');
        $this->assetAggregate = app(AssetAggregate::class);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->{$offset});
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->{$offset} ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->{$offset} = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->{$offset});
    }
}
