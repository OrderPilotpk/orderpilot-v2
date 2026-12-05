<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Sign-up and password-reset mails leave through the queue worker, never inside the web request (Phase 2a). */
class AuthMailQueueTest extends TestCase
{
    public function test_the_two_auth_mails_are_queued_mailables_with_retries(): void
    {
        $verify = new VerifyEmailMail(new User(['name' => 'A', 'email' => 'a@example.com']), 'https://app.example.com/verify');
        $reset = new ResetPasswordMail('123456', 'A', 'a@example.com');

        foreach ([$verify, $reset] as $mail) {
            $this->assertInstanceOf(ShouldQueue::class, $mail);
            $this->assertSame(3, $mail->tries);
            $this->assertSame([30, 120], $mail->backoff);
            $this->assertTrue($mail->afterCommit, 'never sent before the database commit');
        }
    }

    public function test_sending_one_only_pushes_a_job_and_sends_nothing_in_the_request(): void
    {
        Queue::fake();

        Mail::to('a@example.com')->queue(new ResetPasswordMail('123456', 'A', 'a@example.com'));

        Queue::assertPushed(SendQueuedMailable::class, 1);
    }
}
