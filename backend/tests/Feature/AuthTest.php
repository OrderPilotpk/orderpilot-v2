<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_signup_and_receives_token_and_workspace(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Ali Raza',
            'email' => 'ali@example.com',
            'password' => 'secretPassword123!',
            'business_name' => 'Ali Burger Lab',
            'business_type' => 'restaurant',
            'phone' => '+923001112233',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'name', 'email', 'phone'],
                    'business' => ['id', 'name', 'type', 'currency', 'timezone'],
                    'token',
                ],
            ]);

        $this->assertDatabaseHas('users', ['email' => 'ali@example.com']);
        $this->assertDatabaseHas('businesses', ['name' => 'Ali Burger Lab', 'type' => 'restaurant']);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Sara Khan',
            'email' => 'sara@example.com',
            'password' => 'Password123!',
            'business_name' => 'Sara Salon',
            'business_type' => 'salon',
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'sara@example.com',
            'password' => 'Password123!',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'email'],
                    'business' => ['id', 'name', 'type'],
                    'token',
                ],
            ]);
    }

    public function test_login_fails_with_invalid_credentials(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'nonexistent@example.com',
            'password' => 'wrong-pass',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_authenticated_user_can_retrieve_profile_and_logout(): void
    {
        $signup = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Bilal Aslam',
            'email' => 'bilal@example.com',
            'password' => 'Password123!',
            'business_name' => 'Bilal Store',
            'business_type' => 'ecommerce',
        ]);

        $token = $signup->json('data.token');

        $meResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('data.user.email', 'bilal@example.com');

        $logoutResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout');

        $logoutResponse->assertStatus(200);
    }

    public function test_user_can_request_forgot_password_and_reset_password(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Tariq Mehmood',
            'email' => 'tariq@example.com',
            'password' => 'OldPassword123!',
            'business_name' => 'Tariq Clinic',
            'business_type' => 'clinic',
        ]);

        $forgotRes = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'tariq@example.com',
        ]);

        $forgotRes->assertStatus(200);

        $resetCode = null;
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ResetPasswordMail::class, function ($mail) use (&$resetCode) {
            $resetCode = $mail->resetCode;
            return $mail->hasTo('tariq@example.com');
        });

        $this->assertNotEmpty($resetCode);

        $resetRes = $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'tariq@example.com',
            'token' => $resetCode,
            'password' => 'NewSecurePassword123!',
        ]);

        $resetRes->assertStatus(200);

        // Verify login with old password fails
        $this->postJson('/api/v1/auth/login', [
            'email' => 'tariq@example.com',
            'password' => 'OldPassword123!',
        ])->assertStatus(401);

        // Verify login with new password succeeds
        $this->postJson('/api/v1/auth/login', [
            'email' => 'tariq@example.com',
            'password' => 'NewSecurePassword123!',
        ])->assertStatus(200);
    }
}

