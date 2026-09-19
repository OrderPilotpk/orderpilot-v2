<?php

namespace App\Services;

use App\Exceptions\BusinessSuspendedException;
use App\Mail\ResetPasswordMail;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthService
{
    public function signup(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
            ]);

            // Create default business for user
            $businessName = $data['business_name'] ?? ($data['name'] . "'s Business");
            $businessType = $data['business_type'] ?? 'restaurant';

            $defaultPlan = app(PlatformSettingsService::class)->getDefaultPlan();

            $business = Business::create([
                'name' => $businessName,
                'slug' => Str::slug($businessName) . '-' . Str::random(5),
                'type' => $businessType,
                'phone' => $data['phone'] ?? null,
                'currency' => $data['currency'] ?? 'PKR',
                'timezone' => $data['timezone'] ?? 'Asia/Karachi',
                'plan' => $defaultPlan,
            ]);

            // Assign user as owner
            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            // Only create business hours if explicitly provided by user
            if (!empty($data['hours']) && is_array($data['hours'])) {
                foreach ($data['hours'] as $hourData) {
                    BusinessHour::create([
                        'business_id' => $business->id,
                        'day_of_week' => $hourData['day_of_week'],
                        'open_time' => $hourData['open_time'],
                        'close_time' => $hourData['close_time'],
                        'is_closed' => (bool) ($hourData['is_closed'] ?? false),
                    ]);
                }
            }

            // Seed initial starter operational data
            if ($businessType === 'restaurant') {
                app(\App\Services\SampleDataSeederService::class)->seedRestaurantBusiness($business);
            }

            $token = $user->createToken('auth-token')->plainTextToken;

            return [
                'user' => $user,
                'business' => $business,
                'token' => $token,
            ];
        });
    }

    public function login(string $email, string $password): ?array
    {
        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($password, $user->password)) {
            return null;
        }

        // Superadmins can always authenticate into the platform
        if ($user->isSuperAdmin()) {
            $business = $user->businesses()->first();
            $token = $user->createToken('auth-token')->plainTextToken;

            return [
                'user' => $user,
                'business' => $business,
                'token' => $token,
            ];
        }

        // For regular users, find an active business workspace
        $activeBusiness = $user->businesses()
            ->wherePivot('is_active', true)
            ->where('businesses.is_active', true)
            ->first();

        if (!$activeBusiness) {
            $suspendedBusiness = $user->businesses()
                ->where('businesses.is_active', false)
                ->first();

            if ($suspendedBusiness) {
                throw new BusinessSuspendedException(
                    "Your business '{$suspendedBusiness->name}' has been suspended by administration. Please contact support for assistance."
                );
            }

            throw new BusinessSuspendedException(
                'Your account does not have access to any active business workspaces.'
            );
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return [
            'user' => $user,
            'business' => $activeBusiness,
            'token' => $token,
        ];
    }

    public function forgotPassword(string $email): array
    {
        $user = User::where('email', $email)->first();

        if (!$user) {
            // Return neutral response to prevent user enumeration
            return [
                'success' => true,
                'message' => 'If your email is registered, you will receive password reset instructions.',
            ];
        }

        // Generate 6-digit reset code
        $resetCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($resetCode),
                'created_at' => now(),
            ]
        );

        // Send reset code via production email
        try {
            Mail::to($email)->send(new ResetPasswordMail($resetCode, $user->name));
        } catch (\Throwable $e) {
            Log::error("Failed to send password reset email to {$email}: " . $e->getMessage());
        }

        return [
            'success' => true,
            'message' => 'If your email is registered, you will receive password reset instructions.',
        ];
    }

    public function resetPassword(string $email, string $token, string $newPassword): bool
    {
        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (!$record) {
            return false;
        }

        // Token expiry after 60 minutes
        if (now()->diffInMinutes($record->created_at) > 60) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            return false;
        }

        // Verify token match (either direct or hashed match)
        $isValidToken = $token === $record->token || Hash::check($token, $record->token);

        if (!$isValidToken) {
            return false;
        }

        $user = User::where('email', $email)->first();
        if (!$user) {
            return false;
        }

        // Update password and revoke all existing tokens
        $user->password = Hash::make($newPassword);
        $user->save();
        $user->tokens()->delete();

        // Delete reset token
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return true;
    }
}

