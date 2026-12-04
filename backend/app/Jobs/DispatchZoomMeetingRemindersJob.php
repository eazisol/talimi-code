<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\UserAssistantPreference;
use App\Models\ZoomMeeting;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * In-app reminders for upcoming Zoom meetings (24 hours and 15 minutes before). Registered next to the other reminder jobs in
 * routes/console.php; registering does NOT start the Scheduler (that stays an owner decision). Each reminder is claimed with an
 * atomic update first, so two overlapping runs can never notify twice. Cancelled/failed/requested meetings are never reminded.
 */
class DispatchZoomMeetingRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function handle(NotificationService $notifications): void
    {
        $this->run($notifications, 'reminded_15m_at', now()->addMinutes(15), now()->subMinutes(5), 'in 15 minutes');
        $this->run($notifications, 'reminded_24h_at', now()->addHours(24), now()->addHours(1), 'tomorrow');
        $this->ratingReminders($notifications);
    }

    /** One reminder a day after a held, booked meeting, only to the side that has not rated yet. */
    private function ratingReminders(NotificationService $notifications): void
    {
        ZoomMeeting::query()->where('status', 'completed')->whereNotNull('mentor_session_id')->whereNotNull('rating_prompted_at')->whereNull('rating_reminded_at')
            ->where('ended_at', '<=', now()->subDay())->where('ended_at', '>', now()->subDays(14))->orderBy('id')->limit(200)->get()->each(function (ZoomMeeting $meeting) use ($notifications) {
                if (ZoomMeeting::whereKey($meeting->id)->whereNull('rating_reminded_at')->update(['rating_reminded_at' => now()]) !== 1) {
                    return;
                }
                $sid = $meeting->mentor_session_id;
                $studentRated = \App\Models\SessionReview::where('mentor_session_id', $sid)->exists();
                $providerRated = \App\Models\StudentRating::where('mentor_session_id', $sid)->exists();
                foreach ([[! $studentRated, $meeting->student, '/dashboard', 'Please rate your provider.'], [! $providerRated, $meeting->provider, '/mentor', 'Please rate your student.']] as [$needs, $user, $url, $body]) {
                    if ($needs && $user) {
                        $notifications->create($user, 'meeting.rate_reminder', 'Reminder: rate your video meeting', $body, $url, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id, 'session_id' => $sid]);
                    }
                }
            });
    }

    private function run(NotificationService $notifications, string $column, \Carbon\CarbonInterface $until, \Carbon\CarbonInterface $from, string $when): void
    {
        ZoomMeeting::query()->whereIn('status', ['scheduled', 'ready'])->whereNotNull('zoom_meeting_id')->whereNull($column)
            ->where('kind', 'scheduled')->where('scheduled_at', '<=', $until)->where('scheduled_at', '>', $from)
            ->orderBy('id')->limit(200)->get()->each(function (ZoomMeeting $meeting) use ($notifications, $column, $when) {
                // claim first: only the run whose update changes the row sends
                if (ZoomMeeting::whereKey($meeting->id)->whereNull($column)->update([$column => now()]) !== 1) {
                    return;
                }
                $optedOut = UserAssistantPreference::where('reminders_enabled', false)->pluck('user_id')->all();
                foreach ([$meeting->provider_id, $meeting->student_id] as $userId) {
                    if (in_array($userId, $optedOut, true) || ! ($user = User::find($userId))) {
                        continue;
                    }
                    $url = ($user->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$meeting->conversation_id;
                    $notifications->create($user, 'meeting.reminder', 'Video meeting reminder', 'Your video meeting starts '.$when.'.', $url,
                        ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id, 'scheduled_at' => $meeting->scheduled_at?->toIso8601String()]);
                }
            });
    }
}
