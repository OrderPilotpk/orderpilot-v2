<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

            $business = Business::create([
                'name' => $businessName,
                'slug' => Str::slug($businessName) . '-' . Str::random(5),
                'type' => $businessType,
                'phone' => $data['phone'] ?? null,
                'currency' => $data['currency'] ?? 'PKR',
                'timezone' => $data['timezone'] ?? 'Asia/Karachi',
            ]);

            // Assign user as owner
            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            // Create default business hours (7 days)
            for ($day = 0; $day <= 6; $day++) {
                BusinessHour::create([
                    'business_id' => $business->id,
                    'day_of_week' => $day,
                    'open_time' => '09:00:00',
                    'close_time' => '22:00:00',
                    'is_closed' => false,
                ]);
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

        $business = $user->businesses()->wherePivot('is_active', true)->first();
        $token = $user->createToken('auth-token')->plainTextToken;

        return [
            'user' => $user,
            'business' => $business,
            'token' => $token,
        ];
    }
}
