<?php

namespace RefinedDigital\CMS\Modules\Settings\Http\Repositories;

use RefinedDigital\CMS\Modules\Core\Http\Repositories\CoreRepository;
use RefinedDigital\CMS\Modules\Media\Http\Repositories\MediaRepository;
use RefinedDigital\CMS\Modules\Pages\Models\PageContentType;
use RefinedDigital\CMS\Modules\Core\Enums\PageContentType as PageContentTypeEnum;
use Str;

class SettingRepository extends CoreRepository
{
    protected $settingModel = null;

    public function __construct()
    {
        $this->setModel('RefinedDigital\CMS\Modules\Settings\Models\Setting');
    }

    public function getAll()
    {
        // get all the data based on the model
        if ($this->settingModel) {

            $items = $this->model::whereModel($this->settingModel)
                ->orderBy('position')
                ->get();

            $data = collect();

            if ($items && $items->count()) {
                foreach ($items as $item) {
                    $data->push([
                        'id'                    => (int) $item->id,
                        'name'                  => $item->name,
                        'required'              => (int) $item->required,
                        'page_content_type_id'  => (int) $item->value->page_content_type_id,
                        'note'                  => $item->value->note,
                        'content'               => $item->value->content,
                        'options'               => $item->value->options ?? [],
                        'position'              => (int) $item->position,
                    ]);
                }
            }

            return $data;
        }

        return [];
    }

    public function get($model)
    {
        // decode per call so a caller mutating the result can't leak into the memoised copy
        return json_decode(self::getSettingsJson($this->model, $model));
    }

    /**
     * Build the settings for a model as JSON, memoised for the current request
     *
     * static so once() keys on class + used vars, as settings() makes a new instance each call
     *
     * @param string $settingClass
     * @param string $model
     * @return string
     */
    private static function getSettingsJson($settingClass, $model)
    {
        return once(function () use ($settingClass, $model) {
            $items = $settingClass::whereModel($model)
                ->orderBy('position', 'asc')
                ->get();

            $types = self::getContentTypeNames();

            $data = [];

            $media = [];
            $mediaKeys = [];

            if ($items && $items->count()) {
                foreach ($items as $item) {
                    $type = $types[$item->value->page_content_type_id] ?? null;
                    $key = Str::slug($item->name, '_');

                    if (($item->value->page_content_type_id == PageContentTypeEnum::IMAGE->value || $item->value->page_content_type_id == PageContentTypeEnum::FILE->value)){
                        $media[] = $item->value->content;
                        $mediaKeys[] = $key;
                    }

                    $d = new \stdClass();
                    $d->name = $item->name;
                    $d->position = (int) $item->position;
                    $d->note = $item->value->note;
                    $d->value = $item->value->content;
                    $d->options = $item->value->options ?? [];
                    $d->type = $type;

                    $data[$key] = $d;
                }
            }

            return json_encode(self::attachMedia($data, $media, $mediaKeys));
        });
    }

    /**
     * Get the page content type names keyed by id, memoised for the current request
     *
     * @return array
     */
    private static function getContentTypeNames()
    {
        return once(fn () => PageContentType::pluck('name', 'id')->all());
    }

    public function getKeyValue($model)
    {
        $data = $this->get($model);
        $newData = [];

        foreach ($data as $key => $item) {
            $value = $item->value;
            if (is_object($item->value) && $item->type === 'Image') {
                $value = new \stdClass();
                $value->id = $item->value->external_id ?? $item->value->id;
                $value->url = $item->value->external_url ?? $item->value->link->original;
            }
            $newData[$key] = $value;
        }


        return $newData;
    }


    public function updateSettings($request, $model)
    {
        // first delete the settings for the model
        $this->model::whereModel($model)
            ->delete();

        // now add in the content
        $data = $request->all();
        if (is_array($data) && sizeof($data)) {
            foreach ($data as $d) {
                $createData = [
                    'position'  => $d['position'],
                    'required'  => $d['required'],
                    'name'      => $d['name'],
                    'model'     => $model,
                    'value'     => [
                        'note'                  => $d['note'],
                        'content'               => $d['content'],
                        'page_content_type_id'  => $d['page_content_type_id'],
                    ]
                ];

                if (isset($d['options'])) {
                    $createData['value']['options'] = $d['options'];
                }

                $this->store($createData);
            }
        }

        // drop memoised settings so a later get() in this request sees the new values
        \Illuminate\Support\Once::flush();
    }


    public function setSettingModel($model)
    {
        $this->settingModel = $model;
    }

    public function getSettingModel()
    {
        return $this->settingModel;
    }

    public function getByKeyCode($code, $attachMedia = false)
    {
        $name = $this->getNameFromKey($code);

        return $this->getValueByNameAndModel($name[0], $name[1], $attachMedia);
    }

    public function getByKeyCodes($codes, $attachMedia = false)
    {
        $names = array_map(function($code) {
            return $this->getNameFromKey($code);
        }, $codes);

        $data = [];
        foreach ($names as $name) {
            $content = $this->getValueByNameAndModel($name[0], $name[1], $attachMedia);
            $data[$name[2]] = $content;
        }

        return $data;
    }

    public function getNameFromKey($key)
    {
        $name = str_replace('_', ' ', $key);
        $bits = explode(':', trim($name, '[]'));
        array_shift($bits);
        return [...$bits, $key];
    }

    private function getValueByNameAndModel($model, $name, $attachMedia = false)
    {
        $data = $this->model
            ::whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->whereModel($model)
            ->first();


        if (!$data) {
            return null;
        }

        if (isset($data->value->content) && $data->value->content) {
            if ($attachMedia) {
                $key = Str::slug($data->name, '_');
                $media = [];
                $mediaKeys = [];
                if (($data->value->page_content_type_id == PageContentTypeEnum::IMAGE->value || $data->value->page_content_type_id == PageContentTypeEnum::FILE->value)){
                    $media[] = $data->value->content;
                    $mediaKeys[] = $key;
                }

                $withMedia = $this->attachMedia([$key => clone $data], $media, $mediaKeys);
                if (isset($withMedia[$key]->value)) {
                    return $withMedia[$key]->value;
                }
            }


            return $data->value->content;
        }

        return null;
    }

    private static function attachMedia($data, $media, $mediaKeys)
    {
        if (sizeof($media)) {
            // grab all the media by the ids, this is to add back into the data
            $mediaRepo = new MediaRepository();
            $mediaFiles = $mediaRepo->getByIds($media);
            if ($mediaFiles && $mediaFiles->count()) {
                $mediaFileLookup = [];

                foreach ($mediaFiles as $file) {
                    $mediaFileLookup[$file->id] = (object) $file->toArray();
                }

                foreach ($mediaKeys as $index => $mediaKey) {
                    if (isset($media[$index], $mediaFileLookup[$media[$index]]) && $data[$mediaKey]) {
                        $data[$mediaKey]->true_value = $data[$mediaKey]->value;
                        $data[$mediaKey]->value = $mediaFileLookup[$media[$index]];
                    }
                }
            }
        }

        return $data;
    }
}
