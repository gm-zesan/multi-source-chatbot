<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey(), 60);
            RateLimiter::hit($this->accountThrottleKey(), 60);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->accountThrottleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $ipExceeded = RateLimiter::tooManyAttempts($this->throttleKey(), 5);
        $acctExceeded = RateLimiter::tooManyAttempts($this->accountThrottleKey(), 5);

        if (! $ipExceeded && ! $acctExceeded) {
            return;
        }

        event(new Lockout($this));

        $key = $acctExceeded ? $this->accountThrottleKey() : $this->throttleKey();
        $seconds = max(1, RateLimiter::availableIn($key));
        $message = trans('auth.throttle', [
            'seconds' => $seconds,
            'minutes' => ceil($seconds / 60),
        ]);

        if ($this->expectsJson()) {
            throw ValidationException::withMessages(['email' => $message])->status(429);
        }

        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            response(view('auth.login', ['errors' => (new \Illuminate\Support\ViewErrorBag())->put('default', new \Illuminate\Support\MessageBag(['email' => $message]))]), 429)
                ->header('Retry-After', (string) $seconds)
        );
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }

    /**
     * Account-scoped throttle key so rotating proxy IPs cannot bypass brute-force protection.
     */
    public function accountThrottleKey(): string
    {
        return 'login_account:' . Str::transliterate(Str::lower($this->string('email')));
    }
}
