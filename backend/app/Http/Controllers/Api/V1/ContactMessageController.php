<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Services\EmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** Public contact form (QA B-44 / LP-07). Always stored; the team is also e-mailed when delivery is configured. */
class ContactMessageController extends Controller
{
    public function store(Request $request, EmailService $email): JsonResponse
    {
        // Hidden field that people never fill in: a filled value means a bot. Answer as if it worked.
        if (filled($request->input('website'))) {
            return response()->json(['message' => 'Thanks, we received your message.'], 201);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'subject' => ['nullable', 'string', 'max:190'],
            'message' => ['required', 'string', 'min:5', 'max:4000'],
            'locale' => ['nullable', 'string', 'max:5'],
        ]);

        $record = ContactMessage::create([
            'name' => trim($data['name']),
            'email' => trim($data['email']),
            'subject' => isset($data['subject']) ? trim($data['subject']) : null,
            'message' => trim($data['message']),
            'locale' => $data['locale'] ?? null,
            'status' => 'new',
            'email_status' => 'skipped',
        ]);

        $to = config('services.talimi_email.contact_to') ?: config('platform.communication.support_email');
        if (filled($to) && $email->isConfigured()) {
            try {
                $body = '<p><strong>'.e($record->name).'</strong> &lt;'.e($record->email).'&gt;</p><p>'.nl2br(e($record->message)).'</p>';
                $sent = $email->sendEmail($body, $to, '[Talimi contact] '.($record->subject ?: 'New message'));
                $record->update(['email_status' => $sent ? 'sent' : 'failed']);
            } catch (\Throwable $e) {
                Log::warning('Contact message e-mail failed', ['id' => $record->id, 'error' => $e->getMessage()]);
                $record->update(['email_status' => 'failed']);
            }
        }

        return response()->json(['message' => 'Thanks, we received your message.'], 201);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');

        $rows = ContactMessage::latest('id')->limit(200)->get()->map(fn (ContactMessage $m) => [
            'id' => $m->id,
            'name' => $m->name,
            'email' => $m->email,
            'subject' => $m->subject,
            'message' => $m->message,
            'status' => $m->status,
            'email_status' => $m->email_status,
            'created_at' => $m->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $rows, 'stats' => ['new' => ContactMessage::where('status', 'new')->count()]]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
        $data = $request->validate(['status' => ['required', Rule::in(ContactMessage::STATUSES)]]);
        $message = ContactMessage::findOrFail($id);
        $message->update($data);

        return response()->json(['data' => ['id' => $message->id, 'status' => $message->status]]);
    }
}
