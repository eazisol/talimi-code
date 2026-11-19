<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\QuizAttemptRequest;
use App\Http\Requests\StoreQuizRequest;
use App\Http\Resources\QuizResource;
use App\Models\Folder;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Summary;
use App\Services\AiService;
use App\Services\AiUsageGuard;
use App\Services\StudyActivityService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QuizController extends Controller
{
    /** Keeps a folder with many collected snippets inside a sane token budget. */
    private const MAX_SOURCE_CHARACTERS = 100000;

    private const DEFAULT_QUESTION_COUNT = 8;

    public function index(Request $request): JsonResponse
    {
        $quizzes = $request->user()
            ->quizzes()
            ->withCount('questions')
            ->withCount('attempts')
            ->orderBy('created_at', 'desc');
        $quizzes = ListCap::apply($quizzes, $request)->get();

        return response()->json([
            'data' => QuizResource::collection($quizzes),
        ]);
    }

    public function store(StoreQuizRequest $request, AiService $ai): JsonResponse
    {
        $summary = $request->filled('summary_id')
            ? Summary::with('lecture')->find($request->integer('summary_id'))
            : null;

        $folder = $request->filled('folder_id')
            ? Folder::with('items.summary')->find($request->integer('folder_id'))
            : null;

        $questions = $request->input('questions');

        if ($questions === null) {
            $content = $summary ? $this->summaryContent($summary) : $this->folderContent($folder);

            if (blank($content)) {
                return response()->json([
                    'message' => 'There is no study material to build questions from yet.',
                    'code' => 'EMPTY_SOURCE',
                ], 422);
            }

            if (! AiUsageGuard::allow($request->user())) {
                return AiUsageGuard::limitedResponse();
            }

            try {
                $questions = $ai->generateQuizQuestions(
                    $content,
                    $request->integer('question_count') ?: self::DEFAULT_QUESTION_COUNT,
                    $summary?->lecture,
                );
            } catch (AiNotConfiguredException) {
                return response()->json([
                    'message' => AiNotConfiguredException::USER_MESSAGE,
                    'code' => AiNotConfiguredException::CODE,
                ], 503);
            } catch (AiRateLimitedException $e) {
                return response()->json([
                    'message' => 'The question generator is busy right now. Please try again in a moment.',
                    'code' => 'AI_RATE_LIMITED',
                ], 429);
            } catch (AiRequestFailedException|ConnectionException $e) {
                return response()->json([
                    'message' => 'Questions could not be generated. Please try again.',
                    'code' => 'AI_GENERATION_FAILED',
                ], 502);
            }
        }

        $quiz = DB::transaction(function () use ($request, $summary, $folder, $questions) {
            $quiz = $request->user()->quizzes()->create([
                'title' => $request->input('title') ?: $this->defaultTitle($summary, $folder),
                'summary_id' => $summary?->id,
                'folder_id' => $folder?->id,
                'status' => Quiz::STATUS_READY,
            ]);

            foreach (array_values($questions) as $position => $question) {
                $quiz->questions()->create([
                    'question' => $question['question'],
                    'options' => array_values($question['options']),
                    'correct_index' => $question['correct_index'],
                    'explanation' => $question['explanation'] ?? null,
                    'position' => $position,
                ]);
            }

            return $quiz;
        });

        return response()->json([
            'message' => 'Quiz created',
            'quiz' => new QuizResource($this->withQuestions($quiz)),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()->findOrFail($id);

        return response()->json([
            'quiz' => new QuizResource($this->withQuestions($quiz)),
        ]);
    }

    public function attempt(QuizAttemptRequest $request, StudyActivityService $activity, int $id): JsonResponse
    {
        $quiz = $request->user()->quizzes()->with('questions')->findOrFail($id);

        $answers = array_values($request->input('answers'));
        $questions = $quiz->questions;

        $score = 0;

        foreach ($questions->values() as $index => $question) {
            if (isset($answers[$index]) && $answers[$index] === $question->correct_index) {
                $score++;
            }
        }

        $attempt = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'user_id' => $request->user()->id,
            'score' => $score,
            'total_questions' => $questions->count(),
            'answers' => $answers,
            'completed_at' => now(),
        ]);

        $activity->record($request->user(), max(1, $questions->count()) * StudyActivityService::QUIZ_QUESTION_SECONDS);

        return response()->json([
            'message' => 'Quiz completed',
            'score' => $attempt->score,
            'total' => $attempt->total_questions,
            'percentage' => $attempt->percentage(),
            'attempt' => [
                'id' => $attempt->id,
                'completed_at' => $attempt->completed_at,
            ],
        ]);
    }

    /**
     * Loads the questions and points each one back at the quiz already in hand,
     * so QuizQuestionResource's ownership check costs no extra queries.
     */
    private function withQuestions(Quiz $quiz): Quiz
    {
        $quiz->load('questions')->loadCount(['questions', 'attempts']);

        $quiz->questions->each(fn ($question) => $question->setRelation('quiz', $quiz));

        return $quiz;
    }

    private function summaryContent(Summary $summary): string
    {
        return trim((string) $summary->content_markdown);
    }

    private function folderContent(?Folder $folder): string
    {
        if ($folder === null) {
            return '';
        }

        $parts = $folder->items
            ->map(fn ($item) => trim((string) ($item->summary?->content_markdown ?: $item->text)))
            ->filter()
            ->all();

        return mb_substr(implode("\n\n---\n\n", $parts), 0, self::MAX_SOURCE_CHARACTERS);
    }

    private function defaultTitle(?Summary $summary, ?Folder $folder): string
    {
        $source = $summary?->title ?? $folder?->name ?? 'Quiz';

        return mb_substr($source.' - Quiz', 0, 255);
    }
}
