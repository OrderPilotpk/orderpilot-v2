<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use App\Support\MediaSniffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** SEC-001: inbound "media" is untrusted bytes. */
class WhatsAppMediaSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private string $token;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $owner = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Media Test', 'slug' => 'media-test', 'type' => 'restaurant',
            'features' => ['baileys_gateway' => true, 'meta_cloud_api' => true],
        ]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->token = $owner->createToken('o')->plainTextToken;
        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => $this->business->id,
            'status' => 'connected',
            'transport' => 'baileys',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function ingest(string $waId, string $type, string $field, string $bytes, string $mime): Message
    {
        app(GatewayEventProcessor::class)->process([
            'event_id' => 'evt_'.$waId,
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'payload' => [
                'whatsapp_message_id' => $waId,
                'from_jid' => '923001112233@s.whatsapp.net',
                'from_phone' => '+923001112233',
                'content' => 'hi',
                'message_type' => $type,
                $field => base64_encode($bytes),
                'mime_type' => $mime,
            ],
        ]);
        $msg = Message::where('whatsapp_message_id', $waId)->firstOrFail();
        $this->files[] = storage_path('app/private/'.$msg->media_path);

        return $msg;
    }

    private function fetchMedia(Message $msg)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/conversations/{$msg->conversation_id}/messages/{$msg->id}/media");
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    public function test_sniffer_allowlist(): void
    {
        $this->assertSame('image/png', MediaSniffer::detect($this->png())['mime']);
        $this->assertSame('image/jpeg', MediaSniffer::detect("\xFF\xD8\xFF\xE0xxxxxxxx")['mime']);
        $this->assertSame('image/webp', MediaSniffer::detect('RIFF'."\0\0\0\0".'WEBPVP8 ')['mime']);
        $this->assertSame('audio/wav', MediaSniffer::detect('RIFF'."\0\0\0\0".'WAVEfmt ')['mime']);
        $this->assertSame('application/pdf', MediaSniffer::detect('%PDF-1.7 ...')['mime']);
        $this->assertSame('audio/ogg', MediaSniffer::detect('OggS'."\0\x02".str_repeat("\0", 20))['mime']);
        $this->assertSame('audio/mpeg', MediaSniffer::detect("\xFF\xFB\x90\x00xxxx")['mime']);
        $this->assertSame('audio/aac', MediaSniffer::detect("\xFF\xF1\x50\x80xxxx")['mime']);
        $this->assertSame('audio/amr', MediaSniffer::detect("#!AMR\nxxxx")['mime']);
        $this->assertSame('video/3gpp', MediaSniffer::detect("\0\0\0\x18ftyp3gp4xxxx")['mime']);
        $this->assertSame('audio/mp4', MediaSniffer::detect("\0\0\0\x18ftypM4A xxxx")['mime']);
        $this->assertNull(MediaSniffer::detect('<html><script>alert(1)</script></html>'));
        $this->assertNull(MediaSniffer::detect('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>'));
        $this->assertNull(MediaSniffer::detect('ab'));
    }

    public function test_html_sent_as_an_image_is_stored_as_opaque_bin_and_served_as_a_sandboxed_download(): void
    {
        $msg = $this->ingest('WA_XSS_1', 'image', 'image_base64', '<html><script>alert(document.domain)</script></html>', 'image/jpeg');

        $this->assertStringEndsWith('.bin', $msg->media_path);
        $this->assertNotSame('image', $msg->metadata['media_type'] ?? null);

        $res = $this->fetchMedia($msg);
        $res->assertOk();
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame("sandbox; default-src 'none'", $res->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));
    }

    public function test_svg_claimed_as_image_png_is_not_served_as_svg(): void
    {
        $msg = $this->ingest('WA_XSS_2', 'image', 'image_base64', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'image/png');

        $res = $this->fetchMedia($msg);
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));
    }

    public function test_a_real_png_is_still_stored_and_served_inline_as_image_png(): void
    {
        $msg = $this->ingest('WA_PNG_1', 'image', 'image_base64', $this->png(), 'image/jpeg');

        $this->assertStringEndsWith('.png', $msg->media_path, 'extension follows the real type, not the claimed one');
        $this->assertSame('image', $msg->metadata['media_type']);

        $res = $this->fetchMedia($msg);
        $res->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame("sandbox; default-src 'none'", $res->headers->get('Content-Security-Policy'));
    }

    public function test_a_real_ogg_voice_note_is_stored_as_audio_and_served_as_audio_ogg(): void
    {
        $msg = $this->ingest('WA_VOICE_1', 'audio', 'audio_base64', 'OggS'."\0\x02".str_repeat("\0", 40), 'audio/ogg; codecs=opus');

        $this->assertSame('audio', $msg->metadata['media_type']);
        $res = $this->fetchMedia($msg);
        $this->assertSame('audio/ogg', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $res->headers->get('Content-Disposition'));
    }

    public function test_html_sent_as_a_voice_note_is_not_stored_as_audio(): void
    {
        $msg = $this->ingest('WA_VOICE_X', 'audio', 'audio_base64', '<html>x</html>', 'audio/ogg');

        $this->assertStringEndsWith('.bin', $msg->media_path);
        $this->assertArrayNotHasKey('voice_file_path', $msg->metadata);
        $this->assertArrayNotHasKey('audio_base64', $msg->metadata);
    }

    public function test_pdf_document_is_a_download_and_html_document_is_stored_as_bin(): void
    {
        $pdf = $this->ingest('WA_DOC_1', 'document', 'doc_base64', '%PDF-1.4 fake', 'application/pdf');
        $this->assertStringEndsWith('.pdf', $pdf->media_path);
        $res = $this->fetchMedia($pdf);
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));

        $html = $this->ingest('WA_DOC_2', 'document', 'doc_base64', '<html><script>1</script></html>', 'application/pdf');
        $this->assertStringEndsWith('.bin', $html->media_path);
    }

    public function test_an_already_stored_html_file_named_jpg_is_neutralised_at_serving_time(): void
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'C', 'phone' => '+923009990000']);
        $conv = Conversation::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'status' => 'open', 'handling_mode' => 'human', 'channel' => 'whatsapp']);
        $dir = storage_path("app/private/whatsapp_media/{$this->business->id}");
        @mkdir($dir, 0755, true);
        $file = "{$dir}/legacy_evil.jpg";
        file_put_contents($file, '<html><script>alert(1)</script></html>');
        $this->files[] = $file;
        $msg = Message::create([
            'business_id' => $this->business->id, 'conversation_id' => $conv->id, 'direction' => 'inbound', 'sender_type' => 'customer',
            'content' => 'x', 'message_type' => 'image', 'status' => 'received',
            'metadata' => ['media_path' => "whatsapp_media/{$this->business->id}/legacy_evil.jpg", 'media_type' => 'image'],
        ]);

        $res = $this->fetchMedia($msg);
        $res->assertOk();
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame("sandbox; default-src 'none'", $res->headers->get('Content-Security-Policy'));
    }
}
