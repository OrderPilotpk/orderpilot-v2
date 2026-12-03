<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessSlugGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessSlugGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_business_uses_clean_name_slug_without_random_suffix(): void
    {
        $slug = BusinessSlugGenerator::generate('Turkish Hub');

        $this->assertSame('turkish-hub', $slug);
    }

    public function test_duplicate_business_name_falls_back_to_city_then_numeric_suffix(): void
    {
        Business::create([
            'name' => 'Turkish Hub',
            'slug' => 'turkish-hub',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $withCity = BusinessSlugGenerator::generate('Turkish Hub', 'Hyderabad');
        $this->assertSame('turkish-hub-hyderabad', $withCity);

        $numbered = BusinessSlugGenerator::generate('Turkish Hub');
        $this->assertSame('turkish-hub-2', $numbered);
    }

    public function test_reserved_subdomains_and_soft_deleted_slugs_are_not_reused(): void
    {
        $this->assertSame('app-2', BusinessSlugGenerator::generate('App'));
        $this->assertSame('api-2', BusinessSlugGenerator::generate('API'));

        $deleted = Business::create([
            'name' => 'Karachi Grill',
            'slug' => 'karachi-grill',
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        $deleted->delete();

        $this->assertSame('karachi-grill-2', BusinessSlugGenerator::generate('Karachi Grill'));
    }

    public function test_self_registration_assigns_clean_storefront_slug(): void
    {
        $res = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner Name',
            'email' => 'owner@turkishhub.test',
            'password' => 'StrongPass123!',
            'business_name' => 'Turkish Hub',
            'business_type' => 'restaurant',
            'address' => 'Plot 10, Saddar, Hyderabad',
            'phone' => '+923001112299',
        ]);

        $res->assertStatus(201);
        $this->assertDatabaseHas('businesses', [
            'name' => 'Turkish Hub',
            'slug' => 'turkish-hub',
        ]);
    }
}
