<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_throttled_after_repeated_failed_attempts(): void
    {
        $username = 'missing-user-'.uniqid();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.random_int(1, 254)]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', [
                'username' => $username,
                'password' => 'wrong-password',
            ])->assertRedirect()->assertSessionHasErrors('username');
        }

        $this->post('/login', [
            'username' => $username,
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_valid_login_still_succeeds(): void
    {
        $user = User::create([
            'name' => 'Staff',
            'username' => 'staff-login',
            'password' => 'correct-password',
            'role' => 'staff_cabang',
        ]);

        $this->post('/login', [
            'username' => $user->username,
            'password' => 'correct-password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }
}
