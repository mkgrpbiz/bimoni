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

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'campaign_title_banner'   => 'nullable|image|max:5120',
            'referral_program_banner' => 'nullable|image|max:5120',
        ]);

        $setting = BannerSetting::current();
        $data = [];

        if ($request->hasFile('campaign_title_banner')) {
            if ($setting->campaign_title_banner) {
                Storage::disk('public')->delete($setting->campaign_title_banner);
            }
            $data['campaign_title_banner'] = $request->file('campaign_title_banner')->store('banners', 'public');
        }

        if ($request->hasFile('referral_program_banner')) {
            if ($setting->referral_program_banner) {
                Storage::disk('public')->delete($setting->referral_program_banner);
            }
            $data['referral_program_banner'] = $request->file('referral_program_banner')->store('banners', 'public');
        }

        $setting->update($data);

        return back()->with('success', '更新しました。');
    }
}
