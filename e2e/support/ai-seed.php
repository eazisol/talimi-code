<?php

/**
 * Seeds one ready lecture + summary for an existing user, directly in the DISPOSABLE sqlite DB
 * of the backend this script is run from (never a real database).
 *
 *   php e2e/support/ai-seed.php <backend-dir> <user-id> <en|ar|he|table> [marker]
 *
 * Prints {"summary_id":N,"lecture_id":N} on stdout. `marker` is appended to the markdown and
 * is what the local AI stub keys its behaviour off (e.g. [[500]], [[429]], [[slow]]).
 */
$backend = $argv[1] ?? null;
$userId = (int) ($argv[2] ?? 0);
$kind = $argv[3] ?? 'en';
$marker = $argv[4] ?? '';

if (! $backend || ! is_file($backend.'/artisan') || $userId < 1) {
    fwrite(STDERR, "usage: php ai-seed.php <backend-dir> <user-id> <kind> [marker]\n");
    exit(2);
}

chdir($backend);
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$samples = [
    'en' => ['en', 'Cell biology', "# Cell biology\n\n## Mitochondria\n\nMitochondria produce **ATP** for the cell.\n\n- Energy\n- Respiration\n"],
    'ar' => ['ar', 'علم الخلية', "# علم الخلية\n\n## الميتوكوندريا\n\nتنتج الميتوكوندريا **ATP** للخلية.\n\n- الطاقة\n- التنفس الخلوي\n\nMitochondria are the powerhouse.\n"],
    'he' => ['he', 'ביולוגיה של התא', "# ביולוגיה של התא\n\n## המיטוכונדריה\n\nהמיטוכונדריה מייצרת **ATP** עבור התא.\n\n- אנרגיה\n- נשימה תאית\n\nMitochondria are the powerhouse.\n"],
    'math' => ['en', 'Photosynthesis', '# Photosynthesis

Sunlight splits water ($H_2O$) and releases $O_2$.

$6CO_2 + 6H_2O \to C_6H_{12}O_6 + 6O_2$ and a snack costs $5 or $6.

Glucose is $\text{C}_6\text{H}_{12}\text{O}_6$ and carbon dioxide is $\text{CO}_2$.
'],
    'table' => ['en', 'Table summary', "# Table summary\n\n| Organelle | Role |\n| --- | --- |\n| Nucleus | DNA storage |\n| Ribosome | Protein synthesis |\n\nAfter the table.\n"],
];
[$lang, $title, $markdown] = $samples[$kind] ?? $samples['en'];
$markdown .= $marker !== '' ? "\n{$marker}\n" : '';

$course = App\Models\Course::firstOrCreate(['user_id' => $userId, 'name' => 'AI E2E course']);
$lecture = App\Models\Lecture::create([
    'user_id' => $userId, 'course_id' => $course->id, 'title' => $title, 'lecture_no' => 1,
    'language' => $lang, 'audio_path' => 'seed.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1,
    'status' => 'ready', 'duration_seconds' => 1620,
]);
$summary = App\Models\Summary::create([
    'lecture_id' => $lecture->id, 'title' => $title, 'content_markdown' => $markdown,
    'content_html' => App\Services\MarkdownService::toHtml($markdown),
    'transcript' => '', 'language' => $lang, 'tokens_used' => 0, 'model' => 'seed',
]);

echo json_encode(['summary_id' => $summary->id, 'lecture_id' => $lecture->id, 'html' => $summary->fresh()->content_html]);
