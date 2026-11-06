<?php

namespace Database\Seeders;

use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local / test demo data for the community forum. NOT part of DatabaseSeeder and it
 * refuses to run in production:  php artisan db:seed --class=ForumDemoSeeder
 * Idempotent: demo users are found by e-mail and threads by title.
 */
class ForumDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('ForumDemoSeeder must not run in production.');
        }

        $student = $this->user('forum-demo-student@example.test', 'Demo Student');
        $other = $this->user('forum-demo-student2@example.test', 'Demo Classmate');
        $mentor = $this->user('forum-demo-mentor@example.test', 'Demo Mentor', 'mentor');
        MentorProfile::firstOrCreate(['user_id' => $mentor->id], [
            'slug' => MentorProfile::uniqueSlug($mentor->name),
            'profession' => 'Tutor',
            'field' => 'Biology',
            'verification_status' => 'approved',
        ]);

        $threads = [
            [$student, 'study-tips', 'How do you plan exam week?', 'I split topics per day and review flashcards every evening.'],
            [$other, 'qa', 'Difference between mitosis and meiosis?', 'Can someone explain it simply?'],
            [$mentor, 'resources', 'Free past papers for first-year biology', 'Sharing a curated list in the replies.'],
            [$student, 'off-topic', 'Best study playlists', null],
        ];
        foreach ($threads as [$author, $category, $title, $body]) {
            $thread = ForumThread::firstOrCreate(['title' => $title], [
                'user_id' => $author->id,
                'category' => $category,
                'body' => $body,
            ]);
            if ($thread->wasRecentlyCreated && $author->id !== $mentor->id) {
                ForumReply::create(['thread_id' => $thread->id, 'user_id' => $mentor->id, 'body' => 'Happy to help, ask away.']);
            }
        }
    }

    private function user(string $email, string $name, string $role = 'student'): User
    {
        return User::firstOrCreate(['email' => $email], [
            'name' => $name,
            'password' => 'password',
            'role' => $role,
        ]);
    }
}
