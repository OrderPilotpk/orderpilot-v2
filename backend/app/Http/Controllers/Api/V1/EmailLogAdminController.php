<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SuperAdmin only: the e-mail log (which mail went to which address, sent or failed). Read only; never a body, link or code. */
class EmailLogAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:sent,failed,problem'],
            'email' => ['nullable', 'string', 'max:255'],
            'mailable' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = EmailLog::query()->orderByDesc('created_at')->orderByDesc('id');
        if (($data['status'] ?? null) === 'problem') {
            $query->where('status', '!=', 'sent');   // failed, bounced, blocked, spam, unsubscribed, invalid
        } elseif (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['email'])) {
            $query->where('to_email', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], strtolower($data['email'])).'%');
        }
        if (! empty($data['mailable'])) {
            $query->where('mailable', $data['mailable']);
        }
        $page = $query->paginate(50);

        return ApiResponse::success([
            'items' => collect($page->items())->map(fn (EmailLog $l) => [
                'id' => $l->id, 'mailable' => $l->mailable, 'to_email' => $l->to_email, 'subject' => $l->subject,
                'status' => $l->status, 'error' => $l->error, 'created_at' => $l->created_at?->toIso8601String(),
            ])->all(),
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            'retention_days' => EmailLog::RETENTION_DAYS,
        ]);
    }
}
