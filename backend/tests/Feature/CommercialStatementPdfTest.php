<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReadService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\CommercialStatementPdfService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Jobs\GenerateCommercialStatementPdf;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\CommercialStatementDocument;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CommercialStatementPdfTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_toggle_off_finalization_creates_no_document(): void
    {
        Queue::fake();
        $business = $this->createBusiness();
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $finalized->statement_status);
        $this->assertSame(0, CommercialStatementDocument::count());
        $this->assertNull($finalized->weeklyBillDocument);
        Queue::assertNothingPushed();
    }

    public function test_toggle_on_finalization_creates_exactly_one_queued_document_and_dispatches_job(): void
    {
        Queue::fake();
        $this->enablePdfToggle();

        $business = $this->createBusiness();
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $this->assertSame(1, CommercialStatementDocument::count());
        $doc = CommercialStatementDocument::first();
        $this->assertSame($business->id, $doc->business_id);
        $this->assertSame($finalized->id, $doc->business_billing_statement_id);
        $this->assertSame(CommercialStatementDocument::STATUS_QUEUED, $doc->status);
        $this->assertSame(CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF, $doc->document_type);
        $this->assertNotNull($doc->requested_at);
        $this->assertNull($doc->generated_at);

        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($doc): bool {
            return $job->documentId === $doc->id;
        });
    }

    public function test_document_snapshot_immutability(): void
    {
        Queue::fake();
        $this->enablePdfToggle();

        $receivingAccount = app(CommercialReceivingAccountService::class)->create([
            'method' => 'bank_transfer',
            'label' => 'OrderPilot Main Bank',
            'provider_name' => 'Meezan Bank',
            'account_title' => 'OrderPilot Pvt Ltd',
            'account_number' => '1234567890',
            'iban' => 'PK36MEZN0000123456789012',
            'instructions' => 'Include statement number in transfer remarks',
        ], 'Initial receiving account setup');

        $business = $this->createBusiness('Original Restaurant Name');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 20000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $snapshot = $doc->snapshot;

        // Exact match with statement receiving accounts snapshot
        $this->assertSame($finalized->receiving_accounts_snapshot, $snapshot['receiving_accounts']);
        $this->assertSame('Original Restaurant Name', $snapshot['business']['name']);
        $this->assertSame(20000, $snapshot['statement']['eligible_order_value_minor']);
        $this->assertSame(1000, $snapshot['statement']['gross_fee_minor']);
        $this->assertSame(1000, $snapshot['statement']['final_payable_minor']);
        $this->assertSame([500], $snapshot['pricing']['unique_rates_basis_points']);
        $this->assertCount(1, $snapshot['receiving_accounts']);
        $this->assertSame('1234567890', $snapshot['receiving_accounts'][0]['account_number']);

        // Mutate live business name, receiving account, and pricing version
        $business->update(['name' => 'Mutated Restaurant Name']);
        app(CommercialReceivingAccountService::class)->update($receivingAccount, [
            'account_number' => '9999999999',
        ], 'Update account number');
        BusinessBillingPricingVersion::where('business_id', $business->id)->update(['rate_basis_points' => 2500]);

        // Refresh document from DB and assert snapshot is untouched
        $docFresh = $doc->fresh();
        $freshSnapshot = $docFresh->snapshot;

        $this->assertSame('Original Restaurant Name', $freshSnapshot['business']['name']);
        $this->assertSame('1234567890', $freshSnapshot['receiving_accounts'][0]['account_number']);
        $this->assertSame($finalized->fresh()->receiving_accounts_snapshot, $freshSnapshot['receiving_accounts']);
        $this->assertSame([500], $freshSnapshot['pricing']['unique_rates_basis_points']);
        $this->assertSame(1000, $freshSnapshot['statement']['final_payable_minor']);
    }

    public function test_business_local_date_rendering_uses_snapshot_timezone_even_if_business_timezone_mutates(): void
    {
        Queue::fake();
        $this->enablePdfToggle();

        // Business in Asia/Karachi (UTC+5)
        $business = $this->createBusiness('Karachi Grill', 'Asia/Karachi');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));

        // UTC boundaries representing Monday 00:00 to Monday 00:00 in Asia/Karachi
        $start = Carbon::parse('2026-09-27 19:00:00 UTC');
        $end = Carbon::parse('2026-10-04 19:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        Carbon::setTestNow(Carbon::parse('2026-10-04 19:05:00 UTC')); // 2026-10-05 00:05:00 in Karachi
        config()->set('commercial_billing.payment_terms_days', 7);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();

        // Mutate live business timezone to America/New_York
        $business->update(['timezone' => 'America/New_York']);

        $pdfService = app(CommercialStatementPdfService::class);
        $viewData = $pdfService->buildViewData($doc->fresh()->snapshot);

        // Period should render Monday 28 Sep 2026 through Sunday 4 Oct 2026 in Asia/Karachi
        $this->assertSame('28 Sep 2026 – 4 Oct 2026', $viewData['period_label']);
        // Issue date is 5 Oct 2026 in Asia/Karachi (not 4 Oct from UTC)
        $this->assertSame('5 Oct 2026', $viewData['issue_date']);
        // Due date is 12 Oct 2026 in Asia/Karachi
        $this->assertSame('12 Oct 2026', $viewData['due_date']);
    }

    public function test_pricing_rate_truthfulness_single_and_multi_rate(): void
    {
        $pdfService = app(CommercialStatementPdfService::class);

        // 0 rates
        $view0 = $pdfService->buildViewData([
            'statement' => ['currency' => 'PKR'],
            'pricing' => ['unique_rates_basis_points' => []],
        ]);
        $this->assertNull($view0['rate_summary']);

        // 1 rate: 250 basis points = 2.50%
        $view1 = $pdfService->buildViewData([
            'statement' => ['currency' => 'PKR'],
            'pricing' => ['unique_rates_basis_points' => [250]],
        ]);
        $this->assertSame('Fee Rate: 2.50%', $view1['rate_summary']);

        // Multi rates: [200, 350]
        $viewMulti = $pdfService->buildViewData([
            'statement' => ['currency' => 'PKR'],
            'pricing' => ['unique_rates_basis_points' => [200, 350]],
        ]);
        $this->assertSame('Fee Rates Applied: 2.00%, 3.50% (applied per order)', $viewMulti['rate_summary']);
    }

    public function test_idempotency_repeated_finalize_does_not_duplicate_document(): void
    {
        Queue::fake();
        $this->enablePdfToggle();

        $business = $this->createBusiness();
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $service = app(CommercialStatementService::class);
        $statement = $service->generateDraft($business->id, $start, $end);

        $final1 = $service->finalize($statement);
        $final2 = $service->finalize($final1);

        $this->assertSame($final1->id, $final2->id);
        $this->assertSame(1, CommercialStatementDocument::where('business_billing_statement_id', $final1->id)->count());
    }

    public function test_pdf_generation_flow_creates_valid_pdf_and_updates_status_to_ready(): void
    {
        Queue::fake();
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();

        $business = $this->createBusiness('Lahore Delights');
        $this->createPricing($business, 300, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 15000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $this->assertSame(CommercialStatementDocument::STATUS_QUEUED, $doc->status);

        $pdfService = app(CommercialStatementPdfService::class);
        $generatedDoc = $pdfService->generate($doc->id);

        $this->assertSame(CommercialStatementDocument::STATUS_READY, $generatedDoc->status);
        $this->assertSame('local', $generatedDoc->storage_disk);
        $expectedPath = "commercial-statements/{$business->id}/{$finalized->id}.pdf";
        $this->assertSame($expectedPath, $generatedDoc->storage_path);
        $this->assertNotNull($generatedDoc->generated_at);
        $this->assertNull($generatedDoc->last_error);
        $this->assertSame(64, strlen($generatedDoc->content_sha256));

        // Verify file exists on disk and is a valid PDF
        $this->assertTrue(Storage::disk('local')->exists($expectedPath));
        $bytes = Storage::disk('local')->get($expectedPath);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(hash('sha256', $bytes), $generatedDoc->content_sha256);

        // Repeated generation when ready and file exists is an idempotent no-op
        $repeatDoc = $pdfService->generate($generatedDoc->id);
        $this->assertSame($generatedDoc->generated_at->toIso8601String(), $repeatDoc->generated_at->toIso8601String());

        // If file is deleted from disk, generate regenerates it
        Storage::disk('local')->delete($expectedPath);
        $regeneratedDoc = $pdfService->generate($generatedDoc->id);
        $this->assertTrue(Storage::disk('local')->exists($expectedPath));
        $this->assertSame(CommercialStatementDocument::STATUS_READY, $regeneratedDoc->status);
    }

    public function test_recent_generating_document_is_not_reclaimed_by_concurrent_worker(): void
    {
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();
        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        Queue::fake();
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $doc->update([
            'status' => CommercialStatementDocument::STATUS_GENERATING,
            'updated_at' => now()->subMinutes(1),
        ]);

        $pdfService = app(CommercialStatementPdfService::class);
        $result = $pdfService->generate($doc->id);

        // Must no-op and remain GENERATING
        $this->assertSame(CommercialStatementDocument::STATUS_GENERATING, $result->status);
        $this->assertFalse(Storage::disk('local')->exists($pdfService->storagePath($business->id, $finalized->id)));
    }

    public function test_stale_generating_document_can_be_reclaimed_after_timeout(): void
    {
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();
        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        Queue::fake();
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        CommercialStatementDocument::where('id', $doc->id)->update([
            'status' => CommercialStatementDocument::STATUS_GENERATING,
            'updated_at' => now()->subMinutes(10),
        ]);

        $pdfService = app(CommercialStatementPdfService::class);
        $result = $pdfService->generate($doc->id);

        $this->assertSame(CommercialStatementDocument::STATUS_READY, $result->status);
        $this->assertTrue(Storage::disk('local')->exists($pdfService->storagePath($business->id, $finalized->id)));
    }

    public function test_failed_document_can_be_atomically_reclaimed_for_retry(): void
    {
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();
        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        Queue::fake();
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $doc->update([
            'status' => CommercialStatementDocument::STATUS_FAILED,
            'failed_at' => now()->subMinutes(1),
            'last_error' => 'Temporary network or disk error',
        ]);

        $pdfService = app(CommercialStatementPdfService::class);
        $result = $pdfService->generate($doc->id);

        $this->assertSame(CommercialStatementDocument::STATUS_READY, $result->status);
        $this->assertNull($result->failed_at);
        $this->assertNull($result->last_error);
    }

    public function test_ready_with_missing_file_regenerates(): void
    {
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();
        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        Queue::fake();
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $pdfService = app(CommercialStatementPdfService::class);
        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $initial = $pdfService->generate($doc->id);
        $this->assertSame(CommercialStatementDocument::STATUS_READY, $initial->status);

        $path = $pdfService->storagePath($business->id, $finalized->id);
        $this->assertTrue(Storage::disk('local')->exists($path));

        // Delete the file to simulate missing file
        Storage::disk('local')->delete($path);
        $this->assertFalse(Storage::disk('local')->exists($path));

        // Generate again should self-heal and recreate the file
        $regenerated = $pdfService->generate($doc->id);
        $this->assertSame(CommercialStatementDocument::STATUS_READY, $regenerated->status);
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    public function test_failure_handling_and_recovery_flow(): void
    {
        Queue::fake();
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();

        $business = $this->createBusiness();
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();

        // Corrupt snapshot temporarily to trigger rendering/generation failure
        $originalSnapshot = $doc->snapshot;
        $doc->update(['snapshot' => []]);

        $pdfService = app(CommercialStatementPdfService::class);
        $threw = false;
        try {
            $pdfService->generate($doc->id);
        } catch (\Throwable $e) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $failedDoc = $doc->fresh();
        $this->assertSame(CommercialStatementDocument::STATUS_FAILED, $failedDoc->status);
        $this->assertNotNull($failedDoc->failed_at);
        $this->assertNotNull($failedDoc->last_error);

        // Statement remains finalized despite document generation failure
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $finalized->fresh()->statement_status);

        // Recovery: restore valid snapshot and retry generate
        $failedDoc->update(['snapshot' => $originalSnapshot]);
        $recoveredDoc = $pdfService->generate($failedDoc->id);

        $this->assertSame(CommercialStatementDocument::STATUS_READY, $recoveredDoc->status);
        $this->assertNull($recoveredDoc->last_error);
    }

    public function test_private_disk_enforcement_rejects_public_disk(): void
    {
        config()->set('commercial_billing.statement_pdf_disk', 'public');

        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);

        $doc = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_QUEUED,
            'snapshot' => ['statement' => []],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('COMMERCIAL_STATEMENT_PDF_PUBLIC_DISK_FORBIDDEN');

        app(CommercialStatementPdfService::class)->generate($doc->id);
    }

    public function test_enabling_toggle_does_not_create_documents_for_previously_finalized_statements(): void
    {
        // Toggle is OFF by default
        $business = $this->createBusiness();
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $this->assertSame(0, CommercialStatementDocument::count());

        // Now enable toggle
        $this->enablePdfToggle();

        // Previously finalized statement still has 0 documents
        $this->assertSame(0, CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->count());
        $this->assertNull($finalized->fresh()->weeklyBillDocument);
    }

    public function test_statement_read_metadata_exposes_safe_pdf_status_only(): void
    {
        Queue::fake();
        Storage::fake('local');
        config()->set('commercial_billing.statement_pdf_disk', 'local');

        $this->enablePdfToggle();

        $business = $this->createBusiness();
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $readService = app(CommercialReadService::class);

        // Before generation (queued state)
        $detailQueued = $readService->statement($business, $finalized->id);
        $this->assertArrayHasKey('pdf', $detailQueued);
        $this->assertSame([
            'status' => 'queued',
            'generated_at' => null,
            'available' => false,
        ], $detailQueued['pdf']);

        // Generate PDF
        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        app(CommercialStatementPdfService::class)->generate($doc->id);

        // After generation (ready state)
        $detailReady = $readService->statement($business, $finalized->id);
        $this->assertSame('ready', $detailReady['pdf']['status']);
        $this->assertNotNull($detailReady['pdf']['generated_at']);
        $this->assertTrue($detailReady['pdf']['available']);

        // Storage path, disk, and error must NEVER be exposed
        $this->assertArrayNotHasKey('storage_disk', $detailReady['pdf']);
        $this->assertArrayNotHasKey('storage_path', $detailReady['pdf']);
        $this->assertArrayNotHasKey('last_error', $detailReady['pdf']);
    }

    public function test_multi_rate_orders_are_stored_truthfully_in_document_snapshot(): void
    {
        Queue::fake();
        $this->enablePdfToggle();

        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $midWeek = $start->copy()->addDays(2);

        $this->createPricing($business, 500, Carbon::parse('2026-09-01'), $midWeek);
        $this->createPricing($business, 800, $midWeek, null);

        $e1 = $this->createChargedOrder($business, $start->copy()->addHour(), 10000);
        $e2 = $this->createChargedOrder($business, $start->copy()->addDays(3), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $doc = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();
        $snapshot = $doc->snapshot;

        $this->assertSame([500, 800], $snapshot['pricing']['unique_rates_basis_points']);

        $viewData = app(CommercialStatementPdfService::class)->buildViewData($snapshot);
        $this->assertSame('Fee Rates Applied: 5.00%, 8.00% (applied per order)', $viewData['rate_summary']);
    }

    public function test_recovery_command_dispatches_old_queued_and_stale_generating_documents(): void
    {
        Queue::fake();

        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $statement1 = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $statement2 = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeek(), $end->copy()->addWeek());
        $statement3 = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeeks(2), $end->copy()->addWeeks(2));
        $statement4 = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeeks(3), $end->copy()->addWeeks(3));
        $statement5 = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeeks(4), $end->copy()->addWeeks(4));

        // 1. Old QUEUED document (requested 10m ago) -> should dispatch
        $docQueuedOld = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement1->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_QUEUED,
            'snapshot' => ['statement' => []],
            'requested_at' => now()->subMinutes(10),
        ]);

        // 2. Recent QUEUED document (requested 1m ago, threshold is 5m) -> should NOT dispatch
        $docQueuedRecent = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement2->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_QUEUED,
            'snapshot' => ['statement' => []],
            'requested_at' => now()->subMinute(),
        ]);

        // 3. Stale GENERATING document (updated 10m ago, > 300s timeout) -> should dispatch
        $docGeneratingStale = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement3->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_GENERATING,
            'snapshot' => ['statement' => []],
            'requested_at' => now()->subMinutes(15),
        ]);
        CommercialStatementDocument::where('id', $docGeneratingStale->id)->update([
            'updated_at' => now()->subMinutes(10),
        ]);

        // 4. Recent GENERATING document (updated 1m ago, <= 300s timeout) -> should NOT dispatch
        $docGeneratingRecent = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement4->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_GENERATING,
            'snapshot' => ['statement' => []],
            'requested_at' => now()->subMinutes(2),
        ]);
        CommercialStatementDocument::where('id', $docGeneratingRecent->id)->update([
            'updated_at' => now()->subMinute(),
        ]);

        // 5. FAILED document -> recovery command should NOT automatically dispatch
        $docFailed = CommercialStatementDocument::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $statement5->id,
            'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
            'status' => CommercialStatementDocument::STATUS_FAILED,
            'snapshot' => ['statement' => []],
            'requested_at' => now()->subMinutes(20),
            'failed_at' => now()->subMinutes(15),
            'last_error' => 'Storage error',
        ]);
        CommercialStatementDocument::where('id', $docFailed->id)->update([
            'updated_at' => now()->subMinutes(15),
        ]);

        $exitCode = Artisan::call('commercial:recover-statement-pdfs', [
            '--threshold-minutes' => 5,
        ]);

        $this->assertSame(0, $exitCode);

        // Dispatched: docQueuedOld and docGeneratingStale
        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($docQueuedOld): bool {
            return $job->documentId === $docQueuedOld->id;
        });
        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($docGeneratingStale): bool {
            return $job->documentId === $docGeneratingStale->id;
        });

        // NOT Dispatched: docQueuedRecent, docGeneratingRecent, docFailed
        Queue::assertNotPushed(GenerateCommercialStatementPdf::class, function ($job) use ($docQueuedRecent): bool {
            return $job->documentId === $docQueuedRecent->id;
        });
        Queue::assertNotPushed(GenerateCommercialStatementPdf::class, function ($job) use ($docGeneratingRecent): bool {
            return $job->documentId === $docGeneratingRecent->id;
        });
        Queue::assertNotPushed(GenerateCommercialStatementPdf::class, function ($job) use ($docFailed): bool {
            return $job->documentId === $docFailed->id;
        });
    }

    public function test_recovery_command_enforces_batch_limit_across_queued_and_stale_generating(): void
    {
        Queue::fake();

        $business = $this->createBusiness();
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');

        for ($i = 0; $i < 3; $i++) {
            $stmt = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeeks($i), $end->copy()->addWeeks($i));
            CommercialStatementDocument::create([
                'business_id' => $business->id,
                'business_billing_statement_id' => $stmt->id,
                'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
                'status' => CommercialStatementDocument::STATUS_QUEUED,
                'snapshot' => ['statement' => []],
                'requested_at' => now()->subMinutes(20 + $i),
            ]);
        }

        for ($i = 3; $i < 6; $i++) {
            $stmt = app(CommercialStatementService::class)->generateDraft($business->id, $start->copy()->addWeeks($i), $end->copy()->addWeeks($i));
            $doc = CommercialStatementDocument::create([
                'business_id' => $business->id,
                'business_billing_statement_id' => $stmt->id,
                'document_type' => CommercialStatementDocument::TYPE_WEEKLY_BILL_PDF,
                'status' => CommercialStatementDocument::STATUS_GENERATING,
                'snapshot' => ['statement' => []],
                'requested_at' => now()->subMinutes(20 + $i),
            ]);
            CommercialStatementDocument::where('id', $doc->id)->update([
                'updated_at' => now()->subMinutes(10),
            ]);
        }

        $exitCode = Artisan::call('commercial:recover-statement-pdfs', [
            '--threshold-minutes' => 2,
            '--limit' => 3,
        ]);

        $this->assertSame(0, $exitCode);
        Queue::assertPushed(GenerateCommercialStatementPdf::class, 3);
    }

    public function test_recovery_command_does_not_create_documents_for_historical_statements(): void
    {
        Queue::fake();

        // Historical statement finalized with toggle OFF
        $business = $this->createBusiness();
        $this->createPricing($business, 500, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $this->assertSame(0, CommercialStatementDocument::count());

        $exitCode = Artisan::call('commercial:recover-statement-pdfs');
        $this->assertSame(0, $exitCode);

        // Still zero documents
        $this->assertSame(0, CommercialStatementDocument::count());
        Queue::assertNothingPushed();
    }

    private function enablePdfToggle(): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(
            ['id' => CommercialBillingPlatformSetting::SINGLETON_ID],
            ['pdf_generation_enabled' => true]
        );
    }

    private function createBusiness(string $name = 'Test Restaurant', string $timezone = 'Asia/Karachi'): Business
    {
        $business = Business::create([
            'name' => $name,
            'slug' => 'test-restaurant-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => $timezone,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        return $business;
    }

    private function createPricing(Business $business, int $rateBps, Carbon $effectiveFrom, ?Carbon $effectiveUntil = null): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => $rateBps,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
        ]);
    }

    private function createChargedOrder(Business $business, Carbon $completedAt, int $totalMinor): OrderBillingEntry
    {
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Weekly Customer',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);
        $totalDecimal = number_format($totalMinor / 100, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => $totalDecimal,
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => $totalDecimal,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subHour(),
            'completed_at' => $completedAt,
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Meal',
            'unit_price' => $totalDecimal,
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => $totalDecimal,
        ]);

        return app(CommercialOrderBillingService::class)->process($order->id);
    }
}
