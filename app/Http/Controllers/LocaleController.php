<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in(['en', 'ar'])],
        ]);

        $locale = $data['locale'];
        $request->session()->put('preferred_locale', $locale);
        app()->setLocale($locale);

        $user = $request->user();
        if ($user instanceof User) {
            $user->update([
                'preferred_locale' => $locale,
                'locale_updated_at' => now(),
            ]);
        }

        return back()->with('locale_status', $locale === 'ar'
            ? 'تم تغيير لغة التطبيق إلى العربية.'
            : 'The application language was changed to English.');
    }
}
