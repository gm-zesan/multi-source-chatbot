<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee('Remember me');
        $response->assertDontSee('Remember this device for 30 days');
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_login_rate_limits_after_five_failed_attempts_with_429(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email'    => $user->email,
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $locked = $this->post('/login', [
            'email'    => $user->email,
            'password' => 'wrong-password',
        ]);

        $locked->assertStatus(429);
    }

    public function test_users_can_authenticate_with_remember_me_and_persist_login(): void
    {
        $user = User::factory()->create([
            'remember_token' => null,
        ]);

        // Without remember checked, no remember_token or recaller cookie is set
        $noRemember = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $noRemember->assertRedirect(route('dashboard', absolute: false));
        $noRemember->assertCookieMissing(Auth::getRecallerName());
        $this->assertNull($user->fresh()->remember_token);

        $this->post('/logout');
        $this->assertGuest();

        // With remember checked, recaller cookie and remember_token are persisted
        $withRemember = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => '1',
        ]);
        $withRemember->assertRedirect(route('dashboard', absolute: false));
        $withRemember->assertCookie(Auth::getRecallerName());

        $freshUser = $user->fresh();
        $this->assertNotNull($freshUser->remember_token);

        // Simulate new session carrying only the recaller cookie
        $recallerValue = $withRemember->getCookie(Auth::getRecallerName(), false)?->getValue();
        $this->assertNotEmpty($recallerValue);

        Auth::guard('web')->forgetUser();
        $this->app['session']->flush();

        $resumed = $this->withUnencryptedCookie(Auth::getRecallerName(), $recallerValue)
            ->get(route('profile.edit'));
        $resumed->assertOk();
        $this->assertAuthenticatedAs($freshUser);
        $this->assertTrue(Auth::viaRemember());
    }
}
