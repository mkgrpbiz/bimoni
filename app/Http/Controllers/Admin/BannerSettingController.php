<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BannerSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class BannerSettingController extends Controller
{
    public function edit(): View
    {
        $setting = BannerSetting::current();
        return view('admin.banner_settings.edit', compact('setting'));
    }

    private const FIELDS = [
        'campaign_title_banner',
        'referral_program_banner',
        'experience_type_banner',
        'product_type_banner',
        'pr_type_banner',
    ];

    public function update(Request $request): RedirectResponse
    {
        $request->validate(array_fill_keys(self::FIELDS, 'nullable|image|max:5120'));

        $setting = BannerSetting::current();
        $data = [];

        foreach (self::FIELDS as $field) {
            if ($request->hasFile($field)) {
                if ($setting->$field) {
                    Storage::disk('public')->delete($setting->$field);
                }
                $data[$field] = $request->file($field)->store('banners', 'public');
            }
        }

        $setting->update($data);

        return back()->with('success', '更新しました。');
    }
}
