# Talimi - Educational Content Platform

A Laravel 11 API application for educational content management with AI-powered lecture summarization.

## Requirements

- PHP 8.3+
- MySQL 8.0+
- Composer
- FFmpeg (for audio duration extraction, optional)

## Installation

1. **Clone and install dependencies:**
```bash
cd ~/Sites/talimi
composer install
```

2. **Configure environment:**
```bash
cp .env.example .env
# Edit .env with your database and API credentials
```

3. **Environment variables needed:**
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=talimi
DB_USERNAME=root
DB_PASSWORD=

SUMMARY_MODEL=gemini
GEMINI_API_KEY=your-gemini-api-key
GEMINI_TRANSCRIBE_MODEL=gemini-3.5-transcribe
GEMINI_SUMMARY_MODEL=gemini-3.6-flash
GEMINI_TRANSCRIBE_FALLBACK_MODELS=gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
GEMINI_SUMMARY_FALLBACK_MODELS=gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
PAYMENTS_FAKE=true
```

CORS is env-configurable (`CORS_ALLOWED_ORIGINS`, `CORS_ALLOWED_ORIGIN_PATTERNS`; see `.env.example`). Outside production any `http://localhost:<port>` / `http://127.0.0.1:<port>` is allowed; in production only the configured hosts.

Set `SUMMARY_MODEL=openai` instead only if you want to use OpenAI for the whole AI pipeline.

4. **Generate keys and run migrations:**
```bash
php artisan key:generate
php artisan migrate
```

5. **Seed the database:**
```bash
php artisan db:seed
```

6. **Start the queue worker:**
```bash
php artisan queue:work
```

7. **Start the development server:**
```bash
php artisan serve
```

## API Endpoints

All endpoints are prefixed with `/api/v1`

### Public Routes
- `POST /auth/register` - Register new user
- `POST /auth/login` - Login
- `POST /auth/forgot-password` - Request password reset
- `POST /auth/reset-password` - Reset password
- `GET /colleges` - List colleges
- `GET /colleges/{id}/majors` - Get majors for a college
- `GET /majors` - List all majors
- `GET /plans` - List subscription plans

### Protected Routes (require Sanctum token)
- `POST /auth/logout` - Logout
- `GET /auth/me` - Current user info
- `POST /auth/onboarding` - Complete onboarding
- `PUT /profile` - Update profile
- `PUT /profile/password` - Change password
- `DELETE /profile` - Delete account
- `GET /dashboard` - Dashboard with stats
- `GET/POST/PUT/DELETE /courses` - CRUD courses
- `GET/POST /books` - List/create books
- `GET /books/{id}/download` - Download book (signed URL)
- `DELETE /books/{id}` - Delete book
- `POST /lectures` - Upload lecture (rate limited: 10/min)
- `GET /lectures` - List lectures
- `GET /lectures/{id}` - Get lecture status
- `DELETE /lectures/{id}` - Delete lecture
- `GET/PUT/DELETE /summaries/{id}` - CRUD summaries
- `POST /summaries/{id}/move` - Move to folder
- `POST /summaries/{id}/share` - Generate share token
- `GET /summaries/{id}/pdf` - Generate PDF
- `GET/POST/PUT/DELETE /folders` - CRUD folders
- `GET/POST/PUT/DELETE /decks` - CRUD flashcard decks
- `GET /quizzes` - List quizzes with question/attempt counts
- `POST /quizzes` - Generate a quiz from a `summary_id` or `folder_id`
- `GET /quizzes/{id}` - Get quiz with questions
- `POST /quizzes/{id}/attempts` - Submit quiz attempt
- `POST /checkout` - Create checkout session
- `POST /checkout/{id}/confirm` - Confirm payment

## Demo Account

After seeding:
- Email: `demo@talimi.app`
- Password: `password`

## Features

- **Audio Upload & Processing**: Upload lectures with provider-aware validation. OpenAI mode accepts MP3, MP4, MPEG, MPGA, M4A, WAV, and WEBM up to 25MB; Gemini mode also keeps the existing AAC/OGG path and the app-level 500MB limit.
- **AI Transcription**: OpenAI or Gemini audio transcription
- **AI Summarization**: OpenAI or Gemini summary generation
- **Flashcard Generation**: Auto-generated flashcards from lectures
- **Quiz System**: Gemini-generated multiple-choice quizzes from a summary or folder, with scored attempts
- **File Management**: Secure book storage with signed URLs
- **Quota System**: Free tier: 3 uploads/month
- **Subscription Plans**: Free, Student ($9.99/mo), Provider ($49.99/mo)

## Queue Jobs

The `ProcessLectureJob` handles:
1. Transcription (OpenAI when `SUMMARY_MODEL=openai`, otherwise Gemini)
2. Summarization (OpenAI or Gemini)
3. Flashcard generation (OpenAI or Gemini)
4. Status updates

Run with: `php artisan queue:work`

Transcribing a full-length lecture can run for many minutes. The job sets a 30 minute
timeout, so the queue's `retry_after` must be larger than that or the worker will
reclaim and re-run jobs that are still in flight:

```env
DB_QUEUE_RETRY_AFTER=2000
```

## Storage

Files are stored on the `private` disk at `storage/app/private/`
- Lectures: `lectures/YYYY/MM/`
- Books: `books/YYYY/MM/`
- PDFs: `summaries/YYYY/MM/`

## Rate Limiting

- Global: 60 requests/minute
- Lecture upload: 10 requests/minute

## License

MIT
