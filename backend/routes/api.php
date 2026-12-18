<?php

use App\Http\Controllers\Api\V1\AdminChatbotController;
use App\Http\Controllers\Api\V1\AdminIntegrationController;
use App\Http\Controllers\Api\V1\AdminWhatsAppController;
use App\Http\Controllers\Api\V1\StudentWhatsAppController;
use App\Http\Controllers\Api\V1\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AdminEducationController;
use App\Http\Controllers\Api\V1\AdminForumController;
use App\Http\Controllers\Api\V1\AdminMentorController;
use App\Http\Controllers\Api\V1\AdminStudentVerificationController;
use App\Http\Controllers\Api\V1\AdminSupportReportController;
use App\Http\Controllers\Api\V1\AskAiController;
use App\Http\Controllers\Api\V1\AssistantController;
use App\Http\Controllers\Api\V1\AdminCommissionController;
use App\Http\Controllers\Api\V1\AssistantInsightsController;
use App\Http\Controllers\Api\V1\AssistantRecommendationPreferenceController;
use App\Http\Controllers\Api\V1\AssistantPreferenceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BlogController;
use App\Http\Controllers\Api\V1\BookController;
use App\Http\Controllers\Api\V1\CalendarEventController;
use App\Http\Controllers\Api\V1\DocumentUploadController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\ChatOfferController;
use App\Http\Controllers\Api\V1\WhatsAppMatchingController;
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
use App\Http\Controllers\Api\V1\PlatformFeedbackController;
use App\Http\Controllers\Api\V1\StudentRatingController;
use App\Http\Controllers\Api\V1\StudentAssignmentController;
use App\Http\Controllers\Api\V1\StudentExamController;
use App\Http\Controllers\Api\V1\StudentGoalController;
use App\Http\Controllers\Api\V1\StudentMilestoneController;
use App\Http\Controllers\Api\V1\StudentProgressController;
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
Route::post('/contact', [\App\Http\Controllers\Api\V1\ContactMessageController::class, 'store'])->middleware('throttle:contact-form');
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
Route::get('/onboarding/fields', [\App\Http\Controllers\Api\V1\OnboardingFormController::class, 'fields']);
Route::get('/professions', [\App\Http\Controllers\Api\V1\OnboardingFormController::class, 'professions']);
Route::get('/public-settings', [\App\Http\Controllers\Api\V1\OnboardingFormController::class, 'publicSettings']);
Route::get('/colleges/{id}/majors', [CollegeController::class, 'majors']);
Route::get('/majors', [CollegeController::class, 'majorsList']);
Route::get('/subjects', [\App\Http\Controllers\Api\V1\SubjectController::class, 'index']);
Route::get('/plans', [PlanController::class, 'index']);
Route::get('/billing/quote', [\App\Http\Controllers\Api\V1\BillingController::class, 'quote'])->middleware('throttle:60,1');
Route::get('/billing/options', [\App\Http\Controllers\Api\V1\BillingController::class, 'options'])->middleware('throttle:60,1');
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

// Stored summary images: private disk, served only through the signed, expiring URLs the API issues with the HTML
Route::get('/summary-images/{summary}/{file}', [SummaryController::class, 'image'])
    ->name('summary-images.show')
    ->where(['summary' => '[0-9]+', 'file' => '[A-Za-z0-9\-]+\.(png|jpe?g|gif|webp)'])
    ->middleware(['signed', 'throttle:240,1']);

// Lecture recording for timestamp seeking: owner-issued signed URL (30 min), Range supported by the file response.
Route::get('/lecture-audio/{lecture}', [LectureController::class, 'audio'])
    ->name('lecture.audio')
    ->where('lecture', '[0-9]+')
    ->middleware(['signed', 'throttle:240,1']);

// Public webhook (no auth)
Route::post('/public/webhooks/payments', [WebhookController::class, 'payments']);

// Protected routes
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('/broadcasting/auth', fn (Request $request) => Broadcast::auth($request));

    // Google Drive (+ Batch9 drive import; confirm-link CSRF flow unchanged)
    Route::post('/auth/google/drive-url', [GoogleAuthController::class, 'driveUrl'])->middleware('student');
    Route::post('/auth/google/confirm-link', [GoogleAuthController::class, 'confirmLink']);
    Route::get('/drive/status', [GoogleDriveController::class, 'status'])->middleware('student');
    Route::get('/drive/files', [GoogleDriveController::class, 'files'])->middleware('student');
    // Batch9 drive
    Route::post('/drive/import', [GoogleDriveController::class, 'import'])->middleware('student');
    Route::delete('/drive/disconnect', [GoogleDriveController::class, 'disconnect'])->middleware('student');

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
    Route::get('/onboarding/answers', [\App\Http\Controllers\Api\V1\OnboardingFormController::class, 'answers']);
    Route::put('/onboarding/answers', [\App\Http\Controllers\Api\V1\OnboardingFormController::class, 'saveAnswers']);

    // Student verification (proof of enrolment → student pricing)
    Route::get('/student/verification', [StudentVerificationController::class, 'show'])->middleware('student');
    Route::post('/student/verification', [StudentVerificationController::class, 'store'])->middleware('throttle:student-verification')->middleware('student');

    // Profile
    Route::put('/profile', [ProfileController::class, 'update']);
    // STUDENT-M-4: student-to-student message requests (provider chats stay on /conversations).
    Route::middleware('student')->group(function () {
        $p = \App\Http\Controllers\Api\V1\PeerMessageController::class;
        Route::get('/peer/conversations', [$p, 'index']);
        Route::post('/peer/conversations', [$p, 'store'])->middleware('throttle:20,1');
        Route::get('/peer/conversations/{id}', [$p, 'show']);
        Route::post('/peer/conversations/{id}/messages', [$p, 'send'])->middleware('throttle:messages-send');
        Route::post('/peer/conversations/{id}/accept', [$p, 'accept']);
        Route::post('/peer/conversations/{id}/decline', [$p, 'decline']);
        Route::post('/peer/conversations/{id}/block', [$p, 'block']);
        Route::post('/peer/conversations/{id}/report', [$p, 'report'])->middleware('throttle:10,1');
        Route::post('/peer/conversations/{id}/reveal', [$p, 'reveal']);
        $sh = \App\Http\Controllers\Api\V1\MaterialShareController::class;
        Route::post('/shares', [$sh, 'store'])->middleware('throttle:20,1');
        Route::get('/shares/received', [$sh, 'received']);
        Route::get('/shares/received/{id}', [$sh, 'showReceived']);
        Route::get('/shares/sent', [$sh, 'sent']);
        Route::delete('/shares/{id}', [$sh, 'revoke']);
        Route::get('/peer/blocks', [$p, 'blocks']);
        Route::delete('/peer/blocks/{userId}', [$p, 'unblock']);
    });
    Route::get('/username/check', [\App\Http\Controllers\Api\V1\UsernameController::class, 'check'])->middleware('throttle:60,1');
    Route::get('/username/suggest', [\App\Http\Controllers\Api\V1\UsernameController::class, 'suggest'])->middleware('throttle:30,1');
    Route::put('/username', [\App\Http\Controllers\Api\V1\UsernameController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/users/by-username/{username}', [\App\Http\Controllers\Api\V1\UsernameController::class, 'lookup'])->middleware('throttle:30,1');
    Route::get('/profile/avatar', [ProfileController::class, 'avatar'])->name('profile.avatar');
    Route::get('/profile/security-log', [\App\Http\Controllers\Api\V1\SecurityLogController::class, 'index']);
    Route::get('/profile/export', [ProfileController::class, 'export'])->middleware('throttle:data-export');
    // Never reachable while an admin is impersonating — see BlockDuringImpersonation.
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware(['not-impersonating', 'throttle:password-change']);
    Route::post('/profile/deactivate', [ProfileController::class, 'deactivate'])->middleware(['not-impersonating', 'throttle:password-change']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('student');
    Route::put('/me/weekly-goal', [WeeklyGoalController::class, 'update'])->middleware('student');

    // Global search across the user's own content
    Route::get('/search', [SearchController::class, 'index']);

    // Problem reports from the in-app assistant
    Route::post('/support/reports', [SupportReportController::class, 'store'])->middleware('throttle:support-reports');

    // Courses
    Route::get('/courses', [CourseController::class, 'index'])->middleware('student');
    Route::post('/courses', [CourseController::class, 'store'])->middleware('student');
    Route::get('/courses/{id}', [CourseController::class, 'show'])->middleware('student');
    Route::put('/courses/{id}', [CourseController::class, 'update'])->middleware('student');
    Route::delete('/courses/{id}', [CourseController::class, 'destroy'])->middleware('student');

    // Books
    Route::get('/books', [BookController::class, 'index'])->middleware('student');
    Route::post('/books', [BookController::class, 'store'])->middleware('student');
    Route::get('/books/{id}', [BookController::class, 'show'])->middleware('student');
    Route::patch('/books/{id}', [BookController::class, 'update'])->middleware('student');
    Route::get('/books/{id}/summaries', [BookController::class, 'summaries'])->middleware('student');
    Route::get('/books/{id}/download', [BookController::class, 'download'])->middleware('student');
    Route::delete('/books/{id}', [BookController::class, 'destroy'])->middleware('student');

    // Lectures - with stricter rate limit for uploads
    Route::middleware('throttle:lecture-uploads')->group(function () {
        Route::post('/lectures', [LectureController::class, 'store'])->middleware('student');
        Route::post('/lectures/uploads', [LectureUploadController::class, 'store'])->middleware('student');
        Route::post('/lectures/uploads/{uploadId}/complete', [LectureUploadController::class, 'complete'])->middleware('student');
    });

    // One large lecture is dozens of chunk requests. They get their own budget and are
    // kept out of the general API allowance, which a single upload would otherwise use up.
    Route::post('/lectures/uploads/{uploadId}/chunks', [LectureUploadController::class, 'storeChunk'])->middleware('student')
        ->middleware('throttle:lecture-chunks')
        ->withoutMiddleware('throttle:60,1');
    Route::get('/lectures/uploads/{uploadId}', [LectureUploadController::class, 'show'])->middleware('student');
    Route::delete('/lectures/uploads/{uploadId}', [LectureUploadController::class, 'destroy'])->middleware('student');
    Route::get('/lectures', [LectureController::class, 'index'])->middleware('student');
    Route::get('/lectures/{id}', [LectureController::class, 'show'])->middleware('student');
    Route::get('/lectures/{id}/audio-link', [LectureController::class, 'audioLink'])->middleware('student');
    Route::delete('/lectures/{id}', [LectureController::class, 'destroy'])->middleware('student');
    // Continue processing a lecture that never produced a summary.
    Route::post('/lectures/{id}/retry', [LectureController::class, 'retry']);

    // Summaries
    Route::get('/summaries', [SummaryController::class, 'index'])->middleware('student');
    Route::get('/summaries/{id}', [SummaryController::class, 'show'])->middleware('student');
    Route::put('/summaries/{id}', [SummaryController::class, 'update'])->middleware('student');
    Route::delete('/summaries/{id}', [SummaryController::class, 'destroy'])->middleware('student');
    Route::post('/summaries/{id}/move', [SummaryController::class, 'move'])->middleware('student');
    Route::post('/summaries/{id}/share', [SummaryController::class, 'share'])->middleware('student');
    // --- batch4 h begin ---
    Route::delete('/summaries/{id}/share', [SummaryController::class, 'revokeShare'])->middleware('student');
    // --- batch4 h end ---
    Route::get('/summaries/{id}/pdf', [SummaryController::class, 'pdf'])->middleware('student');
    // Saved "Ask AI" exchanges on a summary
    Route::get('/summaries/{id}/ai-history', [AskAiController::class, 'history'])->middleware('student');
    Route::delete('/summaries/{id}/ai-history/{questionId}', [AskAiController::class, 'forget'])->middleware('student');
    Route::post('/summaries/{id}/ai-history/{questionId}/undo', [AskAiController::class, 'undoEdit'])->middleware('student');
    // --- CM-B4: Secure image upload for the rich-text summary editor ---
    Route::post('/summaries/{id}/images', [SummaryController::class, 'storeImage'])->middleware('student')
        ->middleware('throttle:30,1');

    // --- CM-B5: Document-based summary generation (PDF, text, manual notes) ---
    Route::post('/documents', [DocumentUploadController::class, 'store'])->middleware('student')
        ->middleware('throttle:lecture-uploads');
    Route::get('/documents/{id}', [DocumentUploadController::class, 'show'])->middleware('student');

    // Folders
    Route::get('/folders', [FolderController::class, 'index'])->middleware('student');
    Route::post('/folders', [FolderController::class, 'store'])->middleware('student');
    Route::get('/folders/{id}', [FolderController::class, 'show'])->middleware('student');
    Route::put('/folders/{id}', [FolderController::class, 'update'])->middleware('student');
    Route::delete('/folders/{id}', [FolderController::class, 'destroy'])->middleware('student');

    // Folder items
    Route::get('/folders/{id}/items', [FolderItemController::class, 'index'])->middleware('student');
    Route::post('/folders/{id}/items', [FolderItemController::class, 'store'])->middleware('student');
    Route::delete('/folder-items/{id}', [FolderItemController::class, 'destroy'])->middleware('student');

    // Flashcard Decks
    Route::get('/decks', [FlashcardDeckController::class, 'index'])->middleware('student');
    Route::post('/decks', [FlashcardDeckController::class, 'store'])->middleware('student');
    Route::get('/decks/{id}', [FlashcardDeckController::class, 'show'])->middleware('student');
    Route::put('/decks/{id}', [FlashcardDeckController::class, 'update'])->middleware('student');
    Route::delete('/decks/{id}', [FlashcardDeckController::class, 'destroy'])->middleware('student');
    Route::post('/decks/{id}/cards', [FlashcardController::class, 'store'])->middleware('student');
    Route::put('/cards/{id}', [FlashcardController::class, 'update'])->middleware('student');
    Route::delete('/cards/{id}', [FlashcardController::class, 'destroy'])->middleware('student');

    // Quizzes - generation is an AI call, so it gets the stricter upload limit
    Route::middleware('throttle:ai-interactive')->group(function () {
        Route::post('/quizzes', [QuizController::class, 'store'])->middleware('student');
    });
    Route::get('/quizzes', [QuizController::class, 'index'])->middleware('student');
    Route::get('/quizzes/{id}', [QuizController::class, 'show'])->middleware('student');
    Route::post('/quizzes/{id}/attempts', [QuizController::class, 'attempt'])->middleware('student');

    // Glossary
    Route::get('/glossary', [GlossaryController::class, 'index'])->middleware('student');
    Route::post('/glossary', [GlossaryController::class, 'store'])->middleware('student');
    Route::put('/glossary/{id}', [GlossaryController::class, 'update'])->middleware('student');
    Route::delete('/glossary/{id}', [GlossaryController::class, 'destroy'])->middleware('student');
    Route::middleware('throttle:ai-interactive')->group(function () {
        Route::post('/glossary/generate', [GlossaryController::class, 'generate'])->middleware('student');
        Route::post('/ask', [AskAiController::class, 'ask'])->middleware('student');
        Route::post('/assistant/chat', [AssistantController::class, 'chat']);
    });

    // Saved assistant chats (reading and deleting are cheap; only chat is throttled)
    Route::get('/assistant/insights', [AssistantInsightsController::class, 'show'])->middleware('student');
    Route::get('/assistant/recommendation-preferences', [AssistantRecommendationPreferenceController::class, 'show'])->middleware('student');
    Route::put('/assistant/recommendation-preferences', [AssistantRecommendationPreferenceController::class, 'update'])->middleware('student');
    Route::delete('/assistant/recommendation-preferences', [AssistantRecommendationPreferenceController::class, 'destroy'])->middleware('student');
    Route::post('/assistant/suggestions/feedback', [AssistantInsightsController::class, 'feedback'])->middleware('student');
    Route::get('/assistant/conversations', [AssistantController::class, 'conversations']);
    Route::get('/assistant/conversations/{id}', [AssistantController::class, 'conversation']);
    Route::delete('/assistant/conversations/{id}', [AssistantController::class, 'destroy']);

    // Batch9 assistant — G5 planner CRUD + G6 consent scaffold (owner-scoped)
    Route::get('/assistant/assignments', [StudentAssignmentController::class, 'index'])->middleware('student');
    Route::post('/assistant/assignments', [StudentAssignmentController::class, 'store'])->middleware('student');
    Route::get('/assistant/assignments/{id}', [StudentAssignmentController::class, 'show'])->middleware('student');
    Route::put('/assistant/assignments/{id}', [StudentAssignmentController::class, 'update'])->middleware('student');
    Route::delete('/assistant/assignments/{id}', [StudentAssignmentController::class, 'destroy'])->middleware('student');

    Route::get('/assistant/goals', [StudentGoalController::class, 'index'])->middleware('student');
    Route::post('/assistant/goals', [StudentGoalController::class, 'store'])->middleware('student');
    Route::get('/assistant/goals/{id}', [StudentGoalController::class, 'show'])->middleware('student');
    Route::put('/assistant/goals/{id}', [StudentGoalController::class, 'update'])->middleware('student');
    Route::delete('/assistant/goals/{id}', [StudentGoalController::class, 'destroy'])->middleware('student');

    Route::get('/assistant/reminders', [StudentReminderController::class, 'index'])->middleware('student');
    Route::post('/assistant/reminders', [StudentReminderController::class, 'store'])->middleware('student');
    Route::get('/assistant/reminders/{id}', [StudentReminderController::class, 'show'])->middleware('student');
    Route::put('/assistant/reminders/{id}', [StudentReminderController::class, 'update'])->middleware('student');
    Route::delete('/assistant/reminders/{id}', [StudentReminderController::class, 'destroy'])->middleware('student');

    // Batch 7 — Exams, Milestones, Progress panel (CM-B7-10, CM-B7-11, CM-B7-12)
    Route::get('/assistant/exams', [StudentExamController::class, 'index'])->middleware('student');
    Route::post('/assistant/exams', [StudentExamController::class, 'store'])->middleware('student');
    Route::get('/assistant/exams/{id}', [StudentExamController::class, 'show'])->middleware('student');
    Route::put('/assistant/exams/{id}', [StudentExamController::class, 'update'])->middleware('student');
    Route::delete('/assistant/exams/{id}', [StudentExamController::class, 'destroy'])->middleware('student');

    Route::get('/assistant/milestones', [StudentMilestoneController::class, 'index'])->middleware('student');
    Route::post('/assistant/milestones', [StudentMilestoneController::class, 'store'])->middleware('student');
    Route::delete('/assistant/milestones/{id}', [StudentMilestoneController::class, 'destroy'])->middleware('student');

    Route::get('/assistant/progress', [StudentProgressController::class, 'show'])->middleware('student');

    Route::get('/assistant/preferences', [AssistantPreferenceController::class, 'show'])->middleware('student');
    Route::put('/assistant/preferences', [AssistantPreferenceController::class, 'update'])->middleware('student');
    Route::post('/assistant/preferences/wellbeing-consent', [AssistantPreferenceController::class, 'consentWellbeing'])->middleware('student');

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

    // Admin — Integration Management (authorization is enforced again inside the controller)
    Route::middleware('admin')->prefix('admin/integrations')->group(function () {
        Route::get('/', [AdminIntegrationController::class, 'index']);
        Route::get('/overview', [AdminIntegrationController::class, 'overview']);
        Route::get('/audit', [AdminIntegrationController::class, 'audit']);
        Route::post('/reauth', [AdminIntegrationController::class, 'reauth']);
        Route::get('/{key}', [AdminIntegrationController::class, 'show']);
        Route::get('/{key}/versions', [AdminIntegrationController::class, 'versions']);
        Route::get('/{key}/errors', [AdminIntegrationController::class, 'errors']);
        Route::get('/{key}/tests', [AdminIntegrationController::class, 'tests']);
        Route::put('/{key}/pending', [AdminIntegrationController::class, 'savePending']);
        Route::post('/{key}/secrets/{field}/reveal', [AdminIntegrationController::class, 'revealSecret']);
        Route::post('/{key}/secrets/{field}/generate', [AdminIntegrationController::class, 'generateSecret']);
        Route::post('/reverb/browser/start', [\App\Http\Controllers\Api\V1\IntegrationBrowserTestController::class, 'reverbStart']);
        Route::post('/reverb/browser/report', [\App\Http\Controllers\Api\V1\IntegrationBrowserTestController::class, 'reverbReport']);
        Route::post('/google_oauth/browser/start', [\App\Http\Controllers\Api\V1\IntegrationBrowserTestController::class, 'googleStart']);
        Route::get('/google_oauth/browser/result', [\App\Http\Controllers\Api\V1\IntegrationBrowserTestController::class, 'googleResult']);
        Route::post('/{key}/test', [AdminIntegrationController::class, 'test']);
        Route::post('/{key}/functional/{test}', [AdminIntegrationController::class, 'functional']);
        Route::post('/{key}/activate', [AdminIntegrationController::class, 'activate']);
        Route::post('/{key}/enable', [AdminIntegrationController::class, 'enable']);
        Route::post('/{key}/disable', [AdminIntegrationController::class, 'disable']);
        Route::post('/{key}/rollback', [AdminIntegrationController::class, 'rollback']);
        Route::post('/{key}/revoke', [AdminIntegrationController::class, 'revoke']);
    });

    // Admin — Platform Settings (central business configuration; admin only, audited, versioned)
    Route::middleware('admin')->prefix('admin/settings')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'index']);
        Route::post('/refund-preview', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'refundPreview']);
        Route::put('/{key}', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'update'])->where('key', '[a-z0-9_.]+');
        Route::post('/{key}/reset', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'reset'])->where('key', '[a-z0-9_.]+');
        Route::post('/{key}/rollback', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'rollback'])->where('key', '[a-z0-9_.]+');
        Route::get('/{key}/history', [\App\Http\Controllers\Api\V1\AdminPlatformSettingsController::class, 'history'])->where('key', '[a-z0-9_.]+');
    });

    // Admin — Plans (create, edit, duplicate, enable, disable, archive; never rewrites existing subscriptions)
    Route::middleware('admin')->prefix('admin/plans')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\AdminPlanController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\V1\AdminPlanController::class, 'store']);
        Route::put('/{id}', [\App\Http\Controllers\Api\V1\AdminPlanController::class, 'update']);
        Route::post('/{id}/duplicate', [\App\Http\Controllers\Api\V1\AdminPlanController::class, 'duplicate']);
        Route::post('/{id}/status', [\App\Http\Controllers\Api\V1\AdminPlanController::class, 'setStatus']);
    });

    // Admin — onboarding forms and provider professions
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('/onboarding-fields', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'fields']);
        Route::post('/onboarding-fields', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'store']);
        Route::post('/onboarding-fields/reorder', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'reorder']);
        Route::put('/onboarding-fields/{id}', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'update']);
        Route::delete('/onboarding-fields/{id}', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'destroy']);
        Route::get('/professions', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'professions']);
        Route::post('/professions', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'storeProfession']);
        Route::put('/professions/{id}', [\App\Http\Controllers\Api\V1\AdminOnboardingController::class, 'updateProfession']);
    });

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
    Route::get('/mentor/profile', [MentorProfileController::class, 'show'])->middleware('mentor');
    Route::put('/mentor/profile', [MentorProfileController::class, 'update'])->middleware('mentor');
    Route::get('/mentor/profile/privacy', [MentorProfileController::class, 'privacyShow'])->middleware('mentor');
    Route::get('/mentor/subjects', [\App\Http\Controllers\Api\V1\SubjectController::class, 'mine'])->middleware('mentor');
    Route::put('/mentor/subjects', [\App\Http\Controllers\Api\V1\SubjectController::class, 'syncMine'])->middleware('mentor');
    Route::post('/mentor/subject-requests', [\App\Http\Controllers\Api\V1\SubjectController::class, 'storeRequest'])->middleware('mentor');
    Route::post('/mentor/profile/certificate', [MentorProfileController::class, 'uploadCertificate'])->middleware('mentor');
    Route::get('/mentor/availability', [MentorProfileController::class, 'availability'])->middleware('mentor');
    Route::put('/mentor/availability', [MentorProfileController::class, 'saveAvailability'])->middleware('mentor');
    Route::post('/mentor/availability/exceptions', [MentorProfileController::class, 'storeException'])->middleware('mentor');
    Route::delete('/mentor/availability/exceptions/{id}', [MentorProfileController::class, 'destroyException'])->middleware('mentor');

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
        Route::get('/admin/orders/{id}', [\App\Http\Controllers\Api\V1\AdminPaymentsController::class, 'show'])->whereNumber('id');
        Route::post('/admin/orders/{id}/refund', [\App\Http\Controllers\Api\V1\AdminPaymentsController::class, 'refund'])->whereNumber('id')->middleware('throttle:20,1');
        Route::get('/admin/payments/report', [\App\Http\Controllers\Api\V1\AdminPaymentsController::class, 'report']);
        Route::get('/admin/payments/export', [\App\Http\Controllers\Api\V1\AdminPaymentsController::class, 'export'])->middleware('throttle:10,1');
        Route::get('/admin/payments/payouts', [\App\Http\Controllers\Api\V1\AdminPaymentsController::class, 'payouts']);
        Route::get('/admin/lectures/unprocessed', [AdminController::class, 'unprocessedLectures']);
        Route::get('/admin/summaries', [AdminController::class, 'summaries']);
        Route::get('/admin/summaries/{id}', [AdminController::class, 'summary']);
        Route::delete('/admin/summaries/{id}', [AdminController::class, 'destroySummary']);
        Route::get('/admin/feedbacks', [AdminController::class, 'feedbacks']);
        Route::get('/admin/contact-messages', [\App\Http\Controllers\Api\V1\ContactMessageController::class, 'index']);
        Route::put('/admin/contact-messages/{id}', [\App\Http\Controllers\Api\V1\ContactMessageController::class, 'update']);
        Route::get('/admin/support-reports', [AdminSupportReportController::class, 'index']);
        Route::put('/admin/support-reports/{id}', [AdminSupportReportController::class, 'update']);
        Route::get('/admin/support-reports/{id}/screenshot', [AdminSupportReportController::class, 'screenshot']);
        Route::get('/admin/reviews', [AdminController::class, 'reviews']);
        Route::put('/admin/reviews/{id}', [AdminController::class, 'updateReview']);
        Route::delete('/admin/reviews/{id}', [AdminController::class, 'destroyReview']);
        Route::get('/admin/commission', [AdminCommissionController::class, 'show']);
        Route::put('/admin/commission', [AdminCommissionController::class, 'update']);
        Route::get('/admin/platform-feedback', [PlatformFeedbackController::class, 'index']);
        Route::put('/admin/platform-feedback/{id}', [PlatformFeedbackController::class, 'update']);
        Route::get('/admin/complaints/summary', [PlatformFeedbackController::class, 'complaintSummary']);
        Route::get('/admin/student-ratings', [PlatformFeedbackController::class, 'studentRatings']);
        Route::put('/admin/student-ratings/{id}', [PlatformFeedbackController::class, 'updateStudentRating']);
    });

    // Admin — education reference data
    Route::middleware('admin')->group(function () {
        Route::get('/admin/subjects', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'index']);
        Route::post('/admin/subjects', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'storeSubject']);
        Route::put('/admin/subjects/{id}', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'updateSubject']);
        Route::put('/admin/subject-categories/{id}', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'updateCategory']);
        Route::get('/admin/subject-requests', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'requests']);
        Route::post('/admin/subject-requests/{id}/decide', [\App\Http\Controllers\Api\V1\AdminSubjectController::class, 'decide']);
        Route::get('/admin/expenses/summary', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'summary']);
        Route::get('/admin/expenses/records', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'records']);
        Route::get('/admin/expenses/export', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'export']);
        Route::get('/admin/expenses/rates', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'rates']);
        Route::post('/admin/expenses/rates', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'storeRate']);
        Route::post('/admin/expenses/infrastructure', [\App\Http\Controllers\Api\V1\AdminExpensesController::class, 'storeInfrastructure']);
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
    Route::get('/mentor/earnings', [MentorEarningsController::class, 'index'])->middleware('mentor');
    Route::get('/mentor/earnings/summary', [MentorEarningsController::class, 'summary'])->middleware('mentor');

    // The community student directory was removed on purpose (privacy, client feedback C-1): no endpoint lists students.

    // Sessions & bookings
    Route::get('/sessions', [SessionController::class, 'index']);
    Route::post('/sessions', [SessionController::class, 'store']);
    Route::get('/sessions/{id}', [SessionController::class, 'show']);
    Route::post('/sessions/{id}', [SessionController::class, 'update']);
    Route::post('/sessions/{id}/share-link', [SessionController::class, 'shareLink']);
    Route::get('/sessions/{id}/materials', [\App\Http\Controllers\Api\V1\SessionMaterialController::class, 'index']);
    Route::put('/sessions/{id}/materials/{kind}', [\App\Http\Controllers\Api\V1\SessionMaterialController::class, 'save']);
    Route::post('/sessions/{id}/materials/{kind}/share', [\App\Http\Controllers\Api\V1\SessionMaterialController::class, 'share']);
    Route::post('/sessions/{id}/materials/{kind}/revoke', [\App\Http\Controllers\Api\V1\SessionMaterialController::class, 'revoke']);
    Route::get('/mentor/students', [SessionController::class, 'students'])->middleware('mentor');

    // Reviews
    Route::get('/ratings/pending', [\App\Http\Controllers\Api\V1\PendingRatingsController::class, 'index']);
    Route::get('/reviews', [SessionReviewController::class, 'index']);
    Route::post('/sessions/{id}/review', [SessionReviewController::class, 'store']);
    Route::put('/reviews/{id}', [SessionReviewController::class, 'update']);
    Route::get('/sessions/{id}/student-rating', [StudentRatingController::class, 'show']);
    Route::get('/mentor/students/{studentId}/ratings', [StudentRatingController::class, 'forStudent'])->middleware('mentor');
    Route::post('/sessions/{id}/student-rating', [StudentRatingController::class, 'store']);
    Route::post('/feedback', [PlatformFeedbackController::class, 'store'])->middleware('throttle:support-reports');

    // Messaging
    Route::get('/conversations', [MessageController::class, 'index']);
    Route::post('/conversations', [MessageController::class, 'store']);
    Route::get('/conversations/{id}', [MessageController::class, 'show']);
    Route::get('/conversations/{id}/poll', [MessageController::class, 'poll']);
    Route::post('/conversations/{id}/messages', [MessageController::class, 'send'])->middleware('throttle:messages-send');
    // Provider booking offers and payment requests inside a conversation (no payment is ever processed)
    // Zoom video meetings inside a chat (participants only). Join/start links come from their own no-store endpoints.
    Route::get('/conversations/{id}/meetings/options', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'options']);
    Route::get('/conversations/{id}/meetings', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'index']);
    Route::post('/conversations/{id}/meetings', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/zoom-meetings/{meeting}', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'show']);
    Route::get('/zoom-meetings/{meeting}/history', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'history']);
    Route::post('/zoom-meetings/{meeting}/approve', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'approve'])->middleware('throttle:20,1');
    Route::post('/zoom-meetings/{meeting}/decline', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'decline']);
    Route::post('/zoom-meetings/{meeting}/reschedule', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'reschedule'])->middleware('throttle:20,1');
    Route::post('/zoom-meetings/{meeting}/cancel', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'cancel']);
    Route::post('/zoom-meetings/{meeting}/review', [\App\Http\Controllers\Api\V1\SessionReviewController::class, 'storeForMeeting'])->middleware('throttle:20,1');
    Route::get('/zoom-meetings/{meeting}/recording', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'show']);
    Route::post('/zoom-meetings/{meeting}/recording/request-consent', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'requestConsent'])->middleware('throttle:10,1');
    Route::post('/zoom-meetings/{meeting}/recording/consent', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'respond'])->middleware('throttle:20,1');
    Route::post('/zoom-meetings/{meeting}/recording/share', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'share']);
    Route::post('/zoom-meetings/{meeting}/recording/revoke', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'revoke']);
    Route::get('/zoom-meetings/{meeting}/recording/files/{file}/link', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'link'])->middleware('throttle:60,1');
    Route::get('/zoom-meetings/{meeting}/summary', [\App\Http\Controllers\Api\V1\ZoomSummaryController::class, 'show']);
    Route::post('/zoom-meetings/{meeting}/summary/generate', [\App\Http\Controllers\Api\V1\ZoomSummaryController::class, 'generate'])->middleware('throttle:6,1');
    Route::put('/zoom-meetings/{meeting}/summary', [\App\Http\Controllers\Api\V1\ZoomSummaryController::class, 'update']);
    Route::post('/zoom-meetings/{meeting}/summary/share', [\App\Http\Controllers\Api\V1\ZoomSummaryController::class, 'share']);
    Route::post('/zoom-meetings/{meeting}/summary/revoke', [\App\Http\Controllers\Api\V1\ZoomSummaryController::class, 'revoke']);
    Route::post('/zoom-meetings/{meeting}/join', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'join'])->middleware('throttle:30,1');
    Route::post('/zoom-meetings/{meeting}/start', [\App\Http\Controllers\Api\V1\ZoomMeetingController::class, 'start'])->middleware('throttle:30,1');
    Route::get('/conversations/{id}/offers', [ChatOfferController::class, 'index']);
    Route::get('/conversations/{id}/offer-slots', [ChatOfferController::class, 'slots']);
    Route::post('/conversations/{id}/offers', [ChatOfferController::class, 'store'])->middleware('throttle:20,1');
    Route::post('/offers/{id}/accept', [ChatOfferController::class, 'accept'])->middleware('throttle:30,1');
    Route::post('/offers/{id}/pay', [\App\Http\Controllers\Api\V1\CheckoutController::class, 'payOffer'])->middleware('throttle:10,1');
    Route::post('/offers/{id}/decline', [ChatOfferController::class, 'decline'])->middleware('throttle:30,1');
    Route::post('/offers/{id}/cancel', [ChatOfferController::class, 'cancel'])->middleware('throttle:30,1');
    Route::get('/offers/{id}/history', [ChatOfferController::class, 'history']);

    // Study depth (spaced repetition)
    Route::get('/study/due', [StudyController::class, 'due'])->middleware('student');
    Route::get('/study/stats', [StudyController::class, 'stats'])->middleware('student');
    Route::post('/study/cards/{id}/review', [StudyController::class, 'review'])->middleware('student');

    // Checkout
    Route::get('/subscription', [\App\Http\Controllers\Api\V1\BillingController::class, 'subscription']);
    Route::post('/subscription/cancel', [\App\Http\Controllers\Api\V1\BillingController::class, 'cancel'])->middleware('not-impersonating');
    Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('not-impersonating');
    Route::post('/checkout/{id}/confirm', [CheckoutController::class, 'confirm'])->middleware('not-impersonating');
    Route::get('/checkout/{id}', [CheckoutController::class, 'show']);
    Route::post('/checkout/{id}/retry', [CheckoutController::class, 'retry'])->middleware(['not-impersonating', 'throttle:10,1']);
    Route::post('/checkout/{id}/cancel', [CheckoutController::class, 'cancel'])->middleware('not-impersonating');
    Route::post('/sessions/{id}/pay', [CheckoutController::class, 'paySession'])->middleware(['not-impersonating', 'throttle:10,1']);
    Route::get('/billing/plan-quote', [\App\Http\Controllers\Api\V1\BillingController::class, 'planQuote']);
    Route::get('/billing/history', [\App\Http\Controllers\Api\V1\BillingController::class, 'history']);
    Route::get('/billing/invoices/{id}', [\App\Http\Controllers\Api\V1\BillingController::class, 'invoice']);
    Route::post('/billing/portal', [\App\Http\Controllers\Api\V1\BillingController::class, 'portal'])->middleware(['not-impersonating', 'throttle:10,1']);
    Route::post('/subscription/change', [\App\Http\Controllers\Api\V1\BillingController::class, 'change'])->middleware(['not-impersonating', 'throttle:10,1']);
    Route::get('/mentor/payouts', [\App\Http\Controllers\Api\V1\MentorPayoutsController::class, 'show'])->middleware('mentor');
    Route::post('/mentor/payouts/onboarding', [\App\Http\Controllers\Api\V1\MentorPayoutsController::class, 'onboarding'])->middleware('mentor');

    // ── WhatsApp: student endpoints (an admin-granted membership is the only access) ──
    Route::middleware('student')->prefix('student/whatsapp')->group(function () {
        Route::get('/groups', [StudentWhatsAppController::class, 'groups']);
        Route::get('/summaries', [StudentWhatsAppController::class, 'history']);
        Route::post('/summaries', [StudentWhatsAppController::class, 'requestSummary'])->middleware('throttle:ai-interactive');
        Route::get('/summaries/{id}', [StudentWhatsAppController::class, 'show']);
        Route::post('/summaries/{id}/retry', [StudentWhatsAppController::class, 'retry'])->middleware('throttle:ai-interactive');
        Route::get('/groups/{id}/attachments', [StudentWhatsAppController::class, 'attachments']);
        Route::post('/attachments/{id}/link', [StudentWhatsAppController::class, 'attachmentLink']);
        // Verify the profile phone (a code sent to it on WhatsApp): the only basis for automatic group matching
        Route::get('/phone', [WhatsAppMatchingController::class, 'phoneStatus']);
        Route::post('/phone/verify', [WhatsAppMatchingController::class, 'startVerification'])->middleware('throttle:phone-code');
        Route::post('/phone/confirm', [WhatsAppMatchingController::class, 'confirmVerification'])->middleware('throttle:phone-confirm');
    });

    // ── WhatsApp: admin endpoints ────────────────────────────────────────────
    Route::middleware('admin')->prefix('admin/whatsapp')->group(function () {
        Route::get('/status', [AdminWhatsAppController::class, 'status']);
        Route::get('/groups', [AdminWhatsAppController::class, 'listGroups']);
        Route::post('/groups/sync', [AdminWhatsAppController::class, 'syncGroups']);
        Route::put('/groups/{id}/approve', [AdminWhatsAppController::class, 'approveGroup']);
        Route::put('/groups/{id}/reject', [AdminWhatsAppController::class, 'rejectGroup']);
        Route::post('/groups/{id}/sync-messages', [AdminWhatsAppController::class, 'syncMessages']);
        // Automatic phone matching: participants, review queue and overrides
        Route::post('/groups/{id}/sync-participants', [WhatsAppMatchingController::class, 'syncParticipants'])->middleware('throttle:10,1');
        Route::get('/groups/{id}/participants', [WhatsAppMatchingController::class, 'participants']);
        Route::get('/match-reviews', [WhatsAppMatchingController::class, 'reviews']);
        Route::post('/match-reviews/{id}/assign', [WhatsAppMatchingController::class, 'assign']);
        Route::post('/match-reviews/{id}/dismiss', [WhatsAppMatchingController::class, 'dismiss']);
        Route::post('/students/{id}/phone', [WhatsAppMatchingController::class, 'setPhoneVerified']);
        Route::get('/groups/{id}/members', [AdminWhatsAppController::class, 'members']);
        Route::post('/groups/{id}/members', [AdminWhatsAppController::class, 'addMember']);
        Route::delete('/members/{id}', [AdminWhatsAppController::class, 'removeMember']);
        Route::get('/groups/{id}/attachments', [AdminWhatsAppController::class, 'attachments']);
        Route::post('/attachments/{id}/retry', [AdminWhatsAppController::class, 'retryAttachment']);
        Route::get('/students', [AdminWhatsAppController::class, 'students']);
        Route::get('/students/{userId}/courses', [AdminWhatsAppController::class, 'studentCourses']);
        Route::post('/approvals', [AdminWhatsAppController::class, 'createApproval']);
        Route::delete('/approvals/{id}', [AdminWhatsAppController::class, 'revokeApproval']);
        Route::get('/runs', [AdminWhatsAppController::class, 'runs']);
        Route::post('/runs/{id}/retry', [AdminWhatsAppController::class, 'retryRun']);
        Route::get('/audit', [AdminWhatsAppController::class, 'auditLog']);
    });
});

// ── Batch 9 / CM-B9 — WhatsApp webhook (public — no Sanctum auth) ────────────
// Authentication: Green API's own `webhookUrlToken`, sent as `Authorization: Bearer <token>` (see the controller).
// This route is intentionally outside the auth:sanctum middleware group.
// Note: apiPrefix 'api/v1' is set in bootstrap/app.php, so no extra prefix needed.
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->middleware('throttle:60,1')
    ->name('webhooks.whatsapp');

// Signed, short-lived recording stream (bound to the person it was issued to; re-authorized on every request).
Route::get('/zoom-recordings/{file}/stream', [\App\Http\Controllers\Api\V1\ZoomRecordingController::class, 'stream'])
    ->middleware(['signed', 'throttle:120,1'])
    ->name('zoom.recording.stream');

// Zoom webhooks (signature verified by the controller; outside auth on purpose).
Route::post('/webhooks/zoom', [\App\Http\Controllers\Api\V1\ZoomWebhookController::class, 'receive'])
    ->middleware('throttle:120,1')
    ->name('webhooks.zoom');

// Stripe webhooks (Stripe-Signature verified by the controller; outside auth on purpose).
Route::post('/webhooks/stripe', [\App\Http\Controllers\Api\V1\StripeWebhookController::class, 'receive'])
    ->middleware('throttle:240,1')
    ->name('webhooks.stripe');

// Signed, short-lived attachment download (the link is minted for an authorized member; the controller re-checks
// the membership when the file is requested).
Route::get('/student/whatsapp/attachments/{id}/file', [StudentWhatsAppController::class, 'attachmentFile'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('whatsapp.attachment.file');
