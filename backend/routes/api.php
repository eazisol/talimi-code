<?php

use App\Http\Controllers\Api\V1\AdminChatbotController;
use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AdminEducationController;
use App\Http\Controllers\Api\V1\AdminForumController;
use App\Http\Controllers\Api\V1\AdminMentorController;
use App\Http\Controllers\Api\V1\AdminStudentVerificationController;
use App\Http\Controllers\Api\V1\AdminSupportReportController;
use App\Http\Controllers\Api\V1\AskAiController;
use App\Http\Controllers\Api\V1\AssistantController;
use App\Http\Controllers\Api\V1\AssistantPreferenceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BlogController;
use App\Http\Controllers\Api\V1\BookController;
use App\Http\Controllers\Api\V1\CalendarEventController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\CollegeController;
use App\Http\Controllers\Api\V1\CourseController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\FlashcardController;
use App\Http\Controllers\Api\V1\FlashcardDeckController;
use App\Http\Controllers\Api\V1\FolderController;
use App\Http\Controllers\Api\V1\FolderItemController;
use App\Http\Controllers\Api\V1\ForumController;
use App\Http\Controllers\Api\V1\GlossaryController;
use App\Http\Controllers\Api\V1\GoogleAuthController;
use App\Http\Controllers\Api\V1\GoogleCalendarController;
use App\Http\Controllers\Api\V1\GoogleDriveController;
use App\Http\Controllers\Api\V1\ImpersonationController;
use App\Http\Controllers\Api\V1\LectureController;
use App\Http\Controllers\Api\V1\LectureUploadController;
use App\Http\Controllers\Api\V1\MentorController;
use App\Http\Controllers\Api\V1\MentorEarningsController;
use App\Http\Controllers\Api\V1\MentorProfileController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\QuizController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SessionReviewController;
use App\Http\Controllers\Api\V1\StudentAssignmentController;
use App\Http\Controllers\Api\V1\StudentDirectoryController;
use App\Http\Controllers\Api\V1\StudentGoalController;
use App\Http\Controllers\Api\V1\StudentReminderController;
use App\Http\Controllers\Api\V1\StudentVerificationController;
use App\Http\Controllers\Api\V1\StudyController;
use App\Http\Controllers\Api\V1\SummaryController;
use App\Http\Controllers\Api\V1\SupportReportController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Http\Controllers\Api\V1\WeeklyGoalController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public routes
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-forgot');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-reset');

// Google OAuth (login + Drive consent)
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect']);
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback']);
Route::post('/auth/google/exchange', [GoogleAuthController::class, 'exchange']);
Route::get('/auth/google/signup', [GoogleAuthController::class, 'signupPrefill']);
Route::post('/auth/google/signup', [GoogleAuthController::class, 'completeSignup']);

Route::get('/colleges', [CollegeController::class, 'index']);
Route::get('/colleges/{id}/majors', [CollegeController::class, 'majors']);
Route::get('/majors', [CollegeController::class, 'majorsList']);
Route::get('/plans', [PlanController::class, 'index']);
Route::get('/blog', [BlogController::class, 'index']);
Route::get('/blog/{slug}', [BlogController::class, 'show']);

// Mentor marketplace (public)
Route::get('/mentors', [MentorController::class, 'index']);
Route::get('/mentors/filters', [MentorController::class, 'filters']);
Route::get('/mentors/{slug}', [MentorController::class, 'show']);
Route::get('/mentors/{slug}/slots', [MentorController::class, 'slots']);
// --- batch5 b begin ---
Route::get('/mentors/{slug}/reviews', [SessionReviewController::class, 'forMentor']);
// --- batch5 b end ---
Route::get('/public/summaries/{id}', [SummaryController::class, 'publicShow']);
// --- batch4 h begin ---
Route::get('/public/shared/{token}', [SummaryController::class, 'publicShowByToken'])->middleware('throttle:60,1');
// --- batch4 h end ---

// Signed file download for books (no auth header needed; link is signed & expires)
Route::get('/books/{id}/file', [BookController::class, 'file'])
    ->name('books.file')
    ->middleware('signed');

// Public webhook (no auth)
Route::post('/public/webhooks/payments', [WebhookController::class, 'payments']);

// Protected routes
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('/broadcasting/auth', fn (Request $request) => Broadcast::auth($request));

    // Google Drive (+ Batch9 drive import; confirm-link CSRF flow unchanged)
    Route::post('/auth/google/drive-url', [GoogleAuthController::class, 'driveUrl']);
    Route::post('/auth/google/confirm-link', [GoogleAuthController::class, 'confirmLink']);
    Route::get('/drive/status', [GoogleDriveController::class, 'status']);
    Route::get('/drive/files', [GoogleDriveController::class, 'files']);
    // Batch9 drive
    Route::post('/drive/import', [GoogleDriveController::class, 'import']);
    Route::delete('/drive/disconnect', [GoogleDriveController::class, 'disconnect']);

    // Google Calendar (two-way sync)
    Route::post('/auth/google/calendar-url', [GoogleAuthController::class, 'calendarUrl']);
    Route::get('/calendar/status', [GoogleCalendarController::class, 'status']);
    Route::get('/calendar/items', [GoogleCalendarController::class, 'items']);
    Route::post('/calendar/sync', [GoogleCalendarController::class, 'sync']);
    Route::delete('/calendar/disconnect', [GoogleCalendarController::class, 'disconnect']);

    // The student's own calendar entries, mirrored onto Google when connected.
    Route::post('/calendar/events', [CalendarEventController::class, 'store']);
    Route::put('/calendar/events/{id}', [CalendarEventController::class, 'update']);
    Route::delete('/calendar/events/{id}', [CalendarEventController::class, 'destroy']);

    // Auth
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/onboarding', [AuthController::class, 'onboarding']);

    // Student verification (proof of enrolment → student pricing)
    Route::get('/student/verification', [StudentVerificationController::class, 'show']);
    Route::post('/student/verification', [StudentVerificationController::class, 'store'])->middleware('throttle:student-verification');

    // Profile
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::get('/profile/avatar', [ProfileController::class, 'avatar'])->name('profile.avatar');
    Route::get('/profile/export', [ProfileController::class, 'export'])->middleware('throttle:data-export');
    // Never reachable while an admin is impersonating — see BlockDuringImpersonation.
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware(['not-impersonating', 'throttle:password-change']);
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('not-impersonating');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::put('/me/weekly-goal', [WeeklyGoalController::class, 'update']);

    // Global search across the user's own content
    Route::get('/search', [SearchController::class, 'index']);

    // Problem reports from the in-app assistant
    Route::post('/support/reports', [SupportReportController::class, 'store'])->middleware('throttle:support-reports');

    // Courses
    Route::get('/courses', [CourseController::class, 'index']);
    Route::post('/courses', [CourseController::class, 'store']);
    Route::get('/courses/{id}', [CourseController::class, 'show']);
    Route::put('/courses/{id}', [CourseController::class, 'update']);
    Route::delete('/courses/{id}', [CourseController::class, 'destroy']);

    // Books
    Route::get('/books', [BookController::class, 'index']);
    Route::post('/books', [BookController::class, 'store']);
    Route::get('/books/{id}', [BookController::class, 'show']);
    Route::patch('/books/{id}', [BookController::class, 'update']);
    Route::get('/books/{id}/summaries', [BookController::class, 'summaries']);
    Route::get('/books/{id}/download', [BookController::class, 'download']);
    Route::delete('/books/{id}', [BookController::class, 'destroy']);

    // Lectures - with stricter rate limit for uploads
    Route::middleware('throttle:lecture-uploads')->group(function () {
        Route::post('/lectures', [LectureController::class, 'store']);
        Route::post('/lectures/uploads', [LectureUploadController::class, 'store']);
        Route::post('/lectures/uploads/{uploadId}/complete', [LectureUploadController::class, 'complete']);
    });

    // One large lecture is dozens of chunk requests. They get their own budget and are
    // kept out of the general API allowance, which a single upload would otherwise use up.
    Route::post('/lectures/uploads/{uploadId}/chunks', [LectureUploadController::class, 'storeChunk'])
        ->middleware('throttle:lecture-chunks')
        ->withoutMiddleware('throttle:60,1');
    Route::get('/lectures/uploads/{uploadId}', [LectureUploadController::class, 'show']);
    Route::delete('/lectures/uploads/{uploadId}', [LectureUploadController::class, 'destroy']);
    Route::get('/lectures', [LectureController::class, 'index']);
    Route::get('/lectures/{id}', [LectureController::class, 'show']);
    Route::delete('/lectures/{id}', [LectureController::class, 'destroy']);
    // Continue processing a lecture that never produced a summary.
    Route::post('/lectures/{id}/retry', [LectureController::class, 'retry']);

    // Summaries
    Route::get('/summaries', [SummaryController::class, 'index']);
    Route::get('/summaries/{id}', [SummaryController::class, 'show']);
    Route::put('/summaries/{id}', [SummaryController::class, 'update']);
    Route::delete('/summaries/{id}', [SummaryController::class, 'destroy']);
    Route::post('/summaries/{id}/move', [SummaryController::class, 'move']);
    Route::post('/summaries/{id}/share', [SummaryController::class, 'share']);
    // --- batch4 h begin ---
    Route::delete('/summaries/{id}/share', [SummaryController::class, 'revokeShare']);
    // --- batch4 h end ---
    Route::get('/summaries/{id}/pdf', [SummaryController::class, 'pdf']);
    // Saved "Ask AI" exchanges on a summary
    Route::get('/summaries/{id}/ai-history', [AskAiController::class, 'history']);
    Route::delete('/summaries/{id}/ai-history/{questionId}', [AskAiController::class, 'forget']);

    // Folders
    Route::get('/folders', [FolderController::class, 'index']);
    Route::post('/folders', [FolderController::class, 'store']);
    Route::get('/folders/{id}', [FolderController::class, 'show']);
    Route::put('/folders/{id}', [FolderController::class, 'update']);
    Route::delete('/folders/{id}', [FolderController::class, 'destroy']);

    // Folder items
    Route::get('/folders/{id}/items', [FolderItemController::class, 'index']);
    Route::post('/folders/{id}/items', [FolderItemController::class, 'store']);
    Route::delete('/folder-items/{id}', [FolderItemController::class, 'destroy']);

    // Flashcard Decks
    Route::get('/decks', [FlashcardDeckController::class, 'index']);
    Route::post('/decks', [FlashcardDeckController::class, 'store']);
    Route::get('/decks/{id}', [FlashcardDeckController::class, 'show']);
    Route::put('/decks/{id}', [FlashcardDeckController::class, 'update']);
    Route::delete('/decks/{id}', [FlashcardDeckController::class, 'destroy']);
    Route::post('/decks/{id}/cards', [FlashcardController::class, 'store']);
    Route::put('/cards/{id}', [FlashcardController::class, 'update']);
    Route::delete('/cards/{id}', [FlashcardController::class, 'destroy']);

    // Quizzes - generation is an AI call, so it gets the stricter upload limit
    Route::middleware('throttle:ai-interactive')->group(function () {
        Route::post('/quizzes', [QuizController::class, 'store']);
    });
    Route::get('/quizzes', [QuizController::class, 'index']);
    Route::get('/quizzes/{id}', [QuizController::class, 'show']);
    Route::post('/quizzes/{id}/attempts', [QuizController::class, 'attempt']);

    // Glossary
    Route::get('/glossary', [GlossaryController::class, 'index']);
    Route::post('/glossary', [GlossaryController::class, 'store']);
    Route::put('/glossary/{id}', [GlossaryController::class, 'update']);
    Route::delete('/glossary/{id}', [GlossaryController::class, 'destroy']);
    Route::middleware('throttle:ai-interactive')->group(function () {
        Route::post('/glossary/generate', [GlossaryController::class, 'generate']);
        Route::post('/ask', [AskAiController::class, 'ask']);
        Route::post('/assistant/chat', [AssistantController::class, 'chat']);
    });

    // Saved assistant chats (reading and deleting are cheap; only chat is throttled)
    Route::get('/assistant/conversations', [AssistantController::class, 'conversations']);
    Route::get('/assistant/conversations/{id}', [AssistantController::class, 'conversation']);
    Route::delete('/assistant/conversations/{id}', [AssistantController::class, 'destroy']);

    // Batch9 assistant — G5 planner CRUD + G6 consent scaffold (owner-scoped)
    Route::get('/assistant/assignments', [StudentAssignmentController::class, 'index']);
    Route::post('/assistant/assignments', [StudentAssignmentController::class, 'store']);
    Route::get('/assistant/assignments/{id}', [StudentAssignmentController::class, 'show']);
    Route::put('/assistant/assignments/{id}', [StudentAssignmentController::class, 'update']);
    Route::delete('/assistant/assignments/{id}', [StudentAssignmentController::class, 'destroy']);

    Route::get('/assistant/goals', [StudentGoalController::class, 'index']);
    Route::post('/assistant/goals', [StudentGoalController::class, 'store']);
    Route::get('/assistant/goals/{id}', [StudentGoalController::class, 'show']);
    Route::put('/assistant/goals/{id}', [StudentGoalController::class, 'update']);
    Route::delete('/assistant/goals/{id}', [StudentGoalController::class, 'destroy']);

    Route::get('/assistant/reminders', [StudentReminderController::class, 'index']);
    Route::post('/assistant/reminders', [StudentReminderController::class, 'store']);
    Route::get('/assistant/reminders/{id}', [StudentReminderController::class, 'show']);
    Route::put('/assistant/reminders/{id}', [StudentReminderController::class, 'update']);
    Route::delete('/assistant/reminders/{id}', [StudentReminderController::class, 'destroy']);

    Route::get('/assistant/preferences', [AssistantPreferenceController::class, 'show']);
    Route::put('/assistant/preferences', [AssistantPreferenceController::class, 'update']);
    Route::post('/assistant/preferences/wellbeing-consent', [AssistantPreferenceController::class, 'consentWellbeing']);

    // Forum
    Route::get('/forum/threads', [ForumController::class, 'index']);
    Route::post('/forum/threads', [ForumController::class, 'store']);
    Route::get('/forum/threads/{id}', [ForumController::class, 'show']);
    Route::delete('/forum/threads/{id}', [ForumController::class, 'destroy']);
    Route::post('/forum/threads/{id}/replies', [ForumController::class, 'storeReply']);
    Route::delete('/forum/replies/{id}', [ForumController::class, 'destroyReply']);
    Route::post('/forum/threads/{id}/reactions', [ForumController::class, 'react']);
    // --- batch4 e begin ---
    Route::put('/forum/threads/{id}', [ForumController::class, 'update']);
    Route::post('/forum/reports', [ForumController::class, 'report'])->middleware('throttle:10,1,forum_reports');
    // --- batch4 e end ---

    // Admin — forum moderation
    Route::middleware('admin')->group(function () {
        Route::get('/admin/forum/stats', [AdminForumController::class, 'stats']);
        Route::get('/admin/forum/threads', [AdminForumController::class, 'threads']);
        Route::put('/admin/forum/threads/{id}', [AdminForumController::class, 'updateThread']);
        Route::delete('/admin/forum/threads/{id}', [AdminForumController::class, 'destroyThread']);
        Route::delete('/admin/forum/replies/{id}', [AdminForumController::class, 'destroyReply']);
        Route::get('/admin/forum/reports', [AdminForumController::class, 'reports']);
        Route::put('/admin/forum/reports/{id}', [AdminForumController::class, 'updateReport']);
    });

    // Mentor's own profile & availability
    Route::get('/mentor/profile', [MentorProfileController::class, 'show']);
    Route::put('/mentor/profile', [MentorProfileController::class, 'update']);
    Route::post('/mentor/profile/certificate', [MentorProfileController::class, 'uploadCertificate']);
    Route::get('/mentor/availability', [MentorProfileController::class, 'availability']);
    Route::put('/mentor/availability', [MentorProfileController::class, 'saveAvailability']);
    Route::post('/mentor/availability/exceptions', [MentorProfileController::class, 'storeException']);
    Route::delete('/mentor/availability/exceptions/{id}', [MentorProfileController::class, 'destroyException']);

    // Admin — mentor verification
    Route::middleware('admin')->group(function () {
        Route::get('/admin/mentors', [AdminMentorController::class, 'index']);
        Route::post('/admin/mentors/{id}/approve', [AdminMentorController::class, 'approve']);
        Route::post('/admin/mentors/{id}/reject', [AdminMentorController::class, 'reject']);
        Route::get('/admin/mentors/{id}/certificate', [AdminMentorController::class, 'certificate']);
    });

    // Admin — student verification (proof of enrolment)
    Route::middleware('admin')->group(function () {
        Route::get('/admin/student-verifications', [AdminStudentVerificationController::class, 'index']);
        Route::post('/admin/student-verifications/{id}/approve', [AdminStudentVerificationController::class, 'approve']);
        Route::post('/admin/student-verifications/{id}/reject', [AdminStudentVerificationController::class, 'reject']);
        Route::get('/admin/student-verifications/{id}/proof', [AdminStudentVerificationController::class, 'proof']);
    });

    // Admin — platform management
    Route::middleware('admin')->group(function () {
        Route::get('/admin/stats', [AdminController::class, 'stats']);
        Route::get('/admin/users', [AdminController::class, 'users']);
        Route::post('/admin/users', [AdminController::class, 'storeUser']);
        Route::put('/admin/users/{id}', [AdminController::class, 'updateUser']);
        Route::delete('/admin/users/{id}', [AdminController::class, 'destroyUser']);
        Route::post('/admin/users/{id}/reset-usage', [AdminController::class, 'resetUserUsage']);
    });

    // Impersonation: start is admin-only; stop runs with the impersonated token.
    Route::middleware('admin')->group(function () {
        Route::post('/admin/users/{id}/impersonate', [ImpersonationController::class, 'start']);
        Route::get('/admin/impersonation-logs', [ImpersonationController::class, 'index']);
    });
    Route::post('/auth/stop-impersonating', [ImpersonationController::class, 'stop']);
    Route::middleware('admin')->group(function () {
        Route::get('/admin/orders', [AdminController::class, 'orders']);
        Route::get('/admin/lectures/unprocessed', [AdminController::class, 'unprocessedLectures']);
        Route::get('/admin/summaries', [AdminController::class, 'summaries']);
        Route::get('/admin/summaries/{id}', [AdminController::class, 'summary']);
        Route::delete('/admin/summaries/{id}', [AdminController::class, 'destroySummary']);
        Route::get('/admin/feedbacks', [AdminController::class, 'feedbacks']);
        Route::get('/admin/support-reports', [AdminSupportReportController::class, 'index']);
        Route::put('/admin/support-reports/{id}', [AdminSupportReportController::class, 'update']);
        Route::get('/admin/support-reports/{id}/screenshot', [AdminSupportReportController::class, 'screenshot']);
        Route::get('/admin/reviews', [AdminController::class, 'reviews']);
        Route::put('/admin/reviews/{id}', [AdminController::class, 'updateReview']);
        Route::delete('/admin/reviews/{id}', [AdminController::class, 'destroyReview']);
    });

    // Admin — education reference data
    Route::middleware('admin')->group(function () {
        Route::get('/admin/colleges', [AdminEducationController::class, 'colleges']);
        Route::post('/admin/colleges', [AdminEducationController::class, 'storeCollege']);
        Route::put('/admin/colleges/{id}', [AdminEducationController::class, 'updateCollege']);
        Route::delete('/admin/colleges/{id}', [AdminEducationController::class, 'destroyCollege']);
        Route::get('/admin/majors', [AdminEducationController::class, 'majors']);
        Route::post('/admin/majors', [AdminEducationController::class, 'storeMajor']);
        Route::put('/admin/majors/{id}', [AdminEducationController::class, 'updateMajor']);
        Route::delete('/admin/majors/{id}', [AdminEducationController::class, 'destroyMajor']);
    });

    // Assistant bot option tree (role + locale aware)
    Route::get('/chatbot/options', [ChatbotController::class, 'index']);

    // Admin — assistant bot option tree
    Route::middleware('admin')->group(function () {
        Route::get('/admin/chatbot/options', [AdminChatbotController::class, 'index']);
        Route::post('/admin/chatbot/options', [AdminChatbotController::class, 'store']);
        Route::put('/admin/chatbot/options/{id}', [AdminChatbotController::class, 'update']);
        Route::delete('/admin/chatbot/options/{id}', [AdminChatbotController::class, 'destroy']);
        Route::post('/admin/chatbot/options/reorder', [AdminChatbotController::class, 'reorder']);
        Route::put('/admin/chatbot/greetings/{role}', [AdminChatbotController::class, 'updateGreeting']);
    });

    // Admin — blog
    Route::middleware('admin')->group(function () {
        Route::get('/admin/blog', [BlogController::class, 'adminIndex']);
        Route::post('/admin/blog', [BlogController::class, 'store']);
        Route::put('/admin/blog/{id}', [BlogController::class, 'update']);
        Route::delete('/admin/blog/{id}', [BlogController::class, 'destroy']);
    });

    // Mentor earnings
    Route::get('/mentor/earnings', [MentorEarningsController::class, 'index']);
    Route::get('/mentor/earnings/summary', [MentorEarningsController::class, 'summary']);

    // Student directory (community)
    Route::get('/students', [StudentDirectoryController::class, 'index']);

    // Sessions & bookings
    Route::get('/sessions', [SessionController::class, 'index']);
    Route::post('/sessions', [SessionController::class, 'store']);
    Route::get('/sessions/{id}', [SessionController::class, 'show']);
    Route::post('/sessions/{id}', [SessionController::class, 'update']);
    Route::post('/sessions/{id}/share-link', [SessionController::class, 'shareLink']);
    Route::get('/mentor/students', [SessionController::class, 'students']);

    // Reviews
    Route::get('/reviews', [SessionReviewController::class, 'index']);
    Route::post('/sessions/{id}/review', [SessionReviewController::class, 'store']);
    Route::put('/reviews/{id}', [SessionReviewController::class, 'update']);

    // Messaging
    Route::get('/conversations', [MessageController::class, 'index']);
    Route::post('/conversations', [MessageController::class, 'store']);
    Route::get('/conversations/{id}', [MessageController::class, 'show']);
    Route::get('/conversations/{id}/poll', [MessageController::class, 'poll']);
    Route::post('/conversations/{id}/messages', [MessageController::class, 'send'])->middleware('throttle:messages-send');

    // Study depth (spaced repetition)
    Route::get('/study/due', [StudyController::class, 'due']);
    Route::get('/study/stats', [StudyController::class, 'stats']);
    Route::post('/study/cards/{id}/review', [StudyController::class, 'review']);

    // Checkout
    Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('not-impersonating');
    Route::post('/checkout/{id}/confirm', [CheckoutController::class, 'confirm'])->middleware('not-impersonating');
});
