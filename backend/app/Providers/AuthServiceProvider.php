<?php

namespace App\Providers;

use App\Models\Book;
use App\Models\Course;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\Lecture;
use App\Models\Quiz;
use App\Models\Summary;
use App\Policies\BookPolicy;
use App\Policies\CoursePolicy;
use App\Policies\FlashcardDeckPolicy;
use App\Policies\FolderPolicy;
use App\Policies\LecturePolicy;
use App\Policies\QuizPolicy;
use App\Policies\SummaryPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        Course::class => CoursePolicy::class,
        Book::class => BookPolicy::class,
        Lecture::class => LecturePolicy::class,
        Summary::class => SummaryPolicy::class,
        Folder::class => FolderPolicy::class,
        FlashcardDeck::class => FlashcardDeckPolicy::class,
        Quiz::class => QuizPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();
    }
}
