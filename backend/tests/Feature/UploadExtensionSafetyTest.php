<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuFlyer;
use App\Models\User;
use App\Support\SafeUploadExtension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Validation looks at what a file is, not what it is called, so a real PNG named "shell.php" passes it.
 * The stored name must come from the content, never from the client's file name.
 */
class UploadExtensionSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Upload Safety Restaurant',
            'slug' => 'upload-safety-'.uniqid(),
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
    }

    /** A real 1x1 PNG under any client-supplied name. */
    private function png(string $clientName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        $this->tempFiles[] = $path;
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        return new UploadedFile($path, $clientName, 'image/png', null, true);
    }

    private function phpScript(string $clientName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'php');
        $this->tempFiles[] = $path;
        file_put_contents($path, '<?php echo "test script"; ?>');

        return new UploadedFile($path, $clientName, 'image/png', null, true);
    }

    /**
     * Client names the validator accepts for a real PNG: the stored name must still follow the content.
     *
     * @return array<string, array{0: string}>
     */
    public static function misleadingNames(): array
    {
        return [
            'jpg' => ['photo.jpg'],
            'jpeg' => ['photo.jpeg'],
            'upper case webp' => ['PHOTO.WEBP'],
            'pdf' => ['menu.pdf'],
            'double extension' => ['shell.php.png'],
            'html' => ['page.html'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function phpNames(): array
    {
        return [
            'php' => ['shell.php'],
            'phtml' => ['shell.phtml'],
            'upper case' => ['SHELL.PHP'],
            'phar' => ['x.phar'],
        ];
    }

    /** @dataProvider misleadingNames */
    public function test_logo_is_stored_with_the_detected_extension_not_the_client_one(string $clientName): void
    {
        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/workspace/logo', ['logo' => $this->png($clientName)]);

        $response->assertOk();
        $url = $response->json('data.logo_url');
        $this->assertMatchesRegularExpression('#/storage/business-logos/logo_[0-9a-f-]{36}\.png$#', $url, $clientName);
        $this->assertCount(1, Storage::disk('public')->files('business-logos'));
    }

    /** @dataProvider misleadingNames */
    public function test_flyer_is_stored_with_the_detected_extension_not_the_client_one(string $clientName): void
    {
        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', ['file' => $this->png($clientName)]);

        $response->assertStatus(201);
        $flyer = MenuFlyer::first();
        $this->assertSame('png', $flyer->extension, $clientName);
        $this->assertStringEndsWith('.png', $flyer->file_path);
        $this->assertStringNotContainsString('php', strtolower($flyer->file_path));
        $this->assertSame($clientName, $flyer->original_name, 'The client name is only a label.');
    }

    /**
     * Laravel's own validator already refuses PHP client names; this pins that behaviour so an upgrade
     * or a rule change cannot silently remove the first line of defence.
     *
     * @dataProvider phpNames
     */
    public function test_php_client_names_are_refused_even_for_a_real_image(string $clientName): void
    {
        $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/workspace/logo', ['logo' => $this->png($clientName)])
            ->assertStatus(422);
        $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', ['file' => $this->png($clientName)])
            ->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_php_script_pretending_to_be_an_image_is_not_stored(): void
    {
        $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/workspace/logo', ['logo' => $this->phpScript('logo.png')])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', ['file' => $this->phpScript('menu.png')])
            ->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_helper_refuses_a_type_outside_the_allow_list(): void
    {
        $this->expectException(ValidationException::class);
        SafeUploadExtension::for($this->phpScript('x.png'), 'logo');
    }

    public function test_the_helper_maps_jpeg_to_jpg_and_accepts_pdf_only_when_allowed(): void
    {
        $this->assertSame('png', SafeUploadExtension::for($this->png('a.PNG'), 'logo'));

        $pdf = tempnam(sys_get_temp_dir(), 'pdf');
        $this->tempFiles[] = $pdf;
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $file = new UploadedFile($pdf, 'menu.exe', 'application/pdf', null, true);

        $this->assertSame('pdf', SafeUploadExtension::for($file, 'file', ['png', 'jpg', 'webp', 'pdf']));
        $this->expectException(ValidationException::class);
        SafeUploadExtension::for($file, 'logo');
    }
}
