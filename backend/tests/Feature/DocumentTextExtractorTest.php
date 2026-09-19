<?php

namespace Tests\Feature;

use App\Domain\Knowledge\Services\DocumentTextExtractor;
use Tests\TestCase;

class DocumentTextExtractorTest extends TestCase
{
    private DocumentTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = app(DocumentTextExtractor::class);
    }

    public function test_extracts_real_textual_pdf_fixture_with_exact_meaningful_content(): void
    {
        $path = base_path('tests/Fixtures/PDF/real_text.pdf');
        $this->assertFileExists($path);

        $result = $this->extractor->extractText($path, 'pdf');

        $this->assertNull($result['error']);
        $this->assertEquals(1, $result['pages_count']);
        $this->assertNotNull($result['text']);
        $this->assertStringContainsString('OrderPilot Restaurant Management and Kitchen Operations Manual 2026', $result['text']);
        $this->assertStringContainsString('Standard kitchen procedures and order policies', $result['text']);
    }

    public function test_extracts_multipage_pdf_fixture_with_all_pages_text(): void
    {
        $path = base_path('tests/Fixtures/PDF/multipage.pdf');
        $this->assertFileExists($path);

        $result = $this->extractor->extractText($path, 'pdf');

        $this->assertNull($result['error']);
        $this->assertEquals(2, $result['pages_count']);
        $this->assertNotNull($result['text']);
        $this->assertStringContainsString('Page 1: OrderPilot Menu Specifications and Pricing Details', $result['text']);
        $this->assertStringContainsString('Page 2: Standard Kitchen Food Safety and Storage Policies', $result['text']);
    }

    public function test_extracts_compressed_flatedecode_pdf_fixture(): void
    {
        $path = base_path('tests/Fixtures/PDF/compressed.pdf');
        $this->assertFileExists($path);

        $result = $this->extractor->extractText($path, 'pdf');

        $this->assertNull($result['error']);
        $this->assertNotNull($result['text']);
        $this->assertStringContainsString('OrderPilot FlateDecode Compressed Content Stream', $result['text']);
    }

    public function test_extracts_unicode_pdf_fixture(): void
    {
        $path = base_path('tests/Fixtures/PDF/unicode.pdf');
        $this->assertFileExists($path);

        $result = $this->extractor->extractText($path, 'pdf');

        $this->assertNull($result['error']);
        $this->assertNotNull($result['text']);
        $this->assertStringContainsString('OrderPilot International Cafe', $result['text']);
        $this->assertStringContainsString('Gourmet Desserts', $result['text']);
    }

    public function test_scanned_image_only_pdf_returns_empty_or_scanned_error(): void
    {
        $path = base_path('tests/Fixtures/PDF/scanned_image_only.pdf');
        $this->assertFileExists($path);

        $result = $this->extractor->extractText($path, 'pdf');

        $this->assertNull($result['text']);
        $this->assertEquals('EMPTY_OR_SCANNED_PDF', $result['error']);
    }
}
