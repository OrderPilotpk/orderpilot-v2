<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmailPreference;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Optional e-mails (today: the onboarding ladder). Required mails (billing, security, verification) have no switch and never look here.
 * The signed link in a mail opens a confirm page (GET) and unsubscribes on POST, which is also what a mail app's one-click button sends.
 * A mail scanner that only opens links therefore cannot unsubscribe anyone by accident.
 */
class EmailPreferenceController extends Controller
{
    /** The signed unsubscribe link (GET: confirm page, POST: do it). */
    public function unsubscribe(Request $request): Response
    {
        $user = User::query()->find((string) $request->query('user'));
        $category = (string) $request->query('category');
        if ($user === null || $category !== EmailPreference::ONBOARDING) {
            return $this->page('This link is not valid', 'Please sign in to OrderPilot and change your email settings there.', 404);
        }
        if ($request->isMethod('post')) {
            EmailPreference::optOut((string) $user->id, $category);

            return $this->page('You are unsubscribed', 'You will not get these getting-started emails any more. Emails about billing, your account and security still come, because they are part of your account. You can switch these back on in OrderPilot settings.');
        }

        return $this->page('Stop the getting-started emails?', 'These emails help new restaurants get their first order. Billing, account and security emails are not affected.', 200, $request->fullUrl());
    }

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(['onboarding' => ! EmailPreference::optedOut((string) $request->user()->id, EmailPreference::ONBOARDING)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['onboarding' => ['required', 'boolean']]);
        $data['onboarding']
            ? EmailPreference::optIn((string) $request->user()->id, EmailPreference::ONBOARDING)
            : EmailPreference::optOut((string) $request->user()->id, EmailPreference::ONBOARDING);

        return $this->show($request);
    }

    private function page(string $title, string $text, int $status = 200, ?string $postTo = null): Response
    {
        $form = $postTo === null ? '' : '<form method="post" action="'.e($postTo).'"><button type="submit" style="background:#15803D;color:#fff;border:0;border-radius:8px;padding:12px 28px;font-size:15px;font-weight:600;cursor:pointer">Unsubscribe</button></form>';
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).'</title></head>'
            .'<body style="margin:0;background:#F3F5F4;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#3f3f46"><div style="max-width:480px;margin:48px auto;background:#fff;border-radius:16px;padding:32px;text-align:center">'
            .'<h1 style="font-size:22px;color:#18181b;margin:0 0 12px">'.e($title).'</h1><p style="font-size:15px;line-height:1.6;margin:0 0 20px">'.e($text).'</p>'.$form.'</div></body></html>';

        return response($html, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
