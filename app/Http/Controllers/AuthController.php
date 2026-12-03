<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\OtpChallenge;
use App\Models\Role;
use App\Models\User;
use App\Services\OtpService;
use App\Services\PasswordRules;
use App\Services\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function show(Request $request, string $mode = 'login'): Response
    {
        abort_unless(in_array($mode, ['login', 'register', 'forgot-password']), 404);
        $flow = $request->session()->get('verification');

        return Inertia::render('Auth', ['mode' => $mode, 'step' => $flow && $flow['mode'] === $mode ? ($flow['verified_until'] > now()->timestamp ? 'password' : 'code') : 'phone', 'phone' => $flow && $flow['mode'] === $mode ? $flow['phone'] : null]);
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => 'required|string|max:30', 'password' => PasswordRules::input()]);
        $phone = Phone::normalize($data['phone']);
        $key = 'login:'.$phone.':'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['phone' => 'تلاش‌های ورود زیاد است. چند دقیقه دیگر تلاش کنید.']);
        }
        RateLimiter::hit($key, 300);
        if (! Auth::attempt(['phone' => $phone, 'password' => $data['password'], 'is_active' => true])) {
            throw ValidationException::withMessages(['phone' => 'شماره موبایل یا رمز عبور درست نیست.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended(route('panel'));
    }

    public function send(Request $request, OtpService $otp): RedirectResponse
    {
        $data = $request->validate(['phone' => 'required|string|max:30', 'mode' => 'required|in:register,forgot-password']);
        $phone = Phone::normalize($data['phone']);
        $mode = $data['mode'];
        $key = 'otp:'.$phone;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw ValidationException::withMessages(['phone' => 'برای ارسال دوباره یک دقیقه صبر کنید.']);
        }
        if (RateLimiter::tooManyAttempts('otp-day:'.$phone, 10)) {
            throw ValidationException::withMessages(['phone' => 'سقف ارسال روزانه پر شده است.']);
        }
        $exists = User::where('phone', $phone)->exists();
        if ($mode === 'register' && $exists) {
            throw ValidationException::withMessages(['phone' => 'این شماره حساب دارد. وارد شوید یا رمز را بازیابی کنید.']);
        }
        RateLimiter::hit($key, 60);
        RateLimiter::hit('otp-day:'.$phone, 86400);
        $challenge = ($mode === 'register' || $exists) ? $otp->issue($phone, $mode) : null;
        $request->session()->put('verification', ['phone' => $phone, 'mode' => $mode, 'id' => $challenge?->id, 'verified_until' => 0]);

        return redirect()->route($mode)->with('success', 'اگر شماره واجد شرایط باشد، کد ورود ارسال می‌شود.');
    }

    public function verify(Request $request, OtpService $otp): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|digits:5']);
        $flow = $request->session()->get('verification');
        if (! $flow || ! $flow['id'] || ! $otp->consume($flow['id'], $flow['phone'], $flow['mode'], $data['code'])) {
            throw ValidationException::withMessages(['code' => 'کد نادرست یا منقضی است. دوباره تلاش کنید.']);
        }
        $flow['verified_until'] = OtpChallenge::findOrFail($flow['id'])->verified_at->addMinutes(10)->timestamp;
        $request->session()->put('verification', $flow);

        return redirect()->route($flow['mode']);
    }

    public function complete(Request $request): RedirectResponse
    {
        $flow = $request->session()->get('verification');
        if (! is_array($flow) || ! is_int($flow['id'] ?? null) || ! is_string($flow['phone'] ?? null)
            || ! in_array($flow['mode'] ?? null, ['register', 'forgot-password'], true)
            || ! is_int($flow['verified_until'] ?? null) || $flow['verified_until'] <= now()->timestamp) {
            throw ValidationException::withMessages(['phone' => 'تأیید شماره منقضی شده است. دوباره شروع کنید.']);
        }
        $data = $request->validate(['name' => ($flow['mode'] === 'register' ? 'required' : 'nullable').'|string|max:100', 'password' => PasswordRules::replacement()]);
        $user = DB::transaction(function () use ($flow, $data) {
            $challenge = OtpChallenge::whereKey($flow['id'])->lockForUpdate()->first();
            if (! $challenge || $challenge->phone !== $flow['phone'] || $challenge->purpose !== $flow['mode']
                || ! $challenge->consumed_at || ! $challenge->verified_at || $challenge->completed_at
                || ! $challenge->verified_at->copy()->addMinutes(10)->isFuture() || $flow['verified_until'] <= now()->timestamp) {
                throw ValidationException::withMessages(['phone' => 'تأیید شماره منقضی شده است. دوباره شروع کنید.']);
            }
            if ($flow['mode'] === 'register') {
                $user = User::firstOrCreate(['phone' => $flow['phone']], ['name' => $data['name'], 'password' => $data['password'], 'phone_verified_at' => now()]);
                if (! $user->wasRecentlyCreated) {
                    throw ValidationException::withMessages(['phone' => 'این شماره قبلاً ثبت شده است.']);
                }
                $user->roles()->attach(Role::where('key', 'student')->value('id'));
            } else {
                $user = User::where('phone', $flow['phone'])->where('is_active', true)->lockForUpdate()->first();
                if (! $user) {
                    throw ValidationException::withMessages(['phone' => 'تأیید شماره معتبر نیست. دوباره شروع کنید.']);
                }
                $user->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            $challenge->update(['completed_at' => now()]);
            AuditEvent::create(['actor_id' => $user->id, 'action' => $flow['mode'] === 'register' ? 'account.registered' : 'password.reset']);

            return $user;
        });
        $request->session()->forget('verification');
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('panel'));
    }

    public function restart(Request $request): RedirectResponse
    {
        $mode = $request->session()->get('verification.mode', 'register');
        $request->session()->forget('verification');

        return redirect()->route($mode);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
