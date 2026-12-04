<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ThemeSavedSection;
use App\Themes\ThemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saved sections: a store's library of sections the merchant saved from the theme editor, to insert again on
 * any page. The editor inserts them itself (new ids); the normal save cleans them again. Store-scoped.
 */
class ThemeSavedSectionController extends Controller
{
    public function __construct(private ThemeService $themes) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => ThemeSavedSection::orderByDesc('id')->limit(ThemeSavedSection::MAX)->get()->map->toApi()->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'theme' => ['required', 'string', Rule::in(array_keys(config('themes')))],
            'section' => ['required', 'array'],
            'section.type' => ['required', 'string', 'max:40'],
            'section.settings' => ['sometimes', 'nullable', 'array'],
            'section.blocks' => ['sometimes', 'nullable', 'array'],
        ]);
        $name = trim(strip_tags($data['name']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('请填写名称')]);
        }
        if (ThemeSavedSection::count() >= ThemeSavedSection::MAX) {
            throw ValidationException::withMessages(['section' => __('收藏的模块已达上限（100 个），请先删除一些。')]);
        }
        $section = $this->themes->sanitizeSection($data['theme'], $data['section']);   // media, products, collections: this store's only
        if ($section === null) {
            throw ValidationException::withMessages(['section.type' => __('这个模块不能收藏：当前主题没有这种模块，或它是页面固定内容。')]);
        }
        $row = ThemeSavedSection::create([
            'name' => mb_substr($name, 0, 80), 'type' => $section['type'], 'theme' => $data['theme'],
            'section' => $section, 'created_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => $row->toApi()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $row = ThemeSavedSection::findOrFail($id);
        $name = trim(strip_tags((string) $request->validate(['name' => ['required', 'string', 'max:80']])['name']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('请填写名称')]);
        }
        $row->name = mb_substr($name, 0, 80);
        $row->save();

        return response()->json(['data' => $row->toApi()]);
    }

    public function destroy(int $id): JsonResponse
    {
        ThemeSavedSection::findOrFail($id)->delete();

        return response()->json(null, 204);
    }
}
