<?php

namespace App\Livewire\Quizzes;

use App\Models\Quiz;
use App\Models\UserQuizAttempt;
use Livewire\Component;
use Livewire\Attributes\Layout;

#[Layout('layouts.app')]
class Show extends Component
{
    /**
     * Минимальная пауза между попытками прохождения теста, чтобы нельзя
     * было бесконечно пересдавать тест подряд, подбирая правильные ответы.
     */
    private const RETRY_COOLDOWN_SECONDS = 120;

    public Quiz $quiz;
    public $questions;
    public array $userAnswers = [];
    public int $currentQuestionIndex = 0;
    public bool $quizInProgress = false;
    public ?array $quizResult = null;
    public ?int $cooldownSecondsRemaining = null;

    public function mount(Quiz $quiz)
    {
        $this->quiz = $quiz->load('questions.answers');
        $this->questions = $this->quiz->questions;

        $bestAttempt = $this->bestAttempt();

        if ($bestAttempt) {
            $this->quizResult = [
                'score' => $bestAttempt->score,
                'passed' => $bestAttempt->passed,
            ];
        }

        $remaining = $this->cooldownSecondsLeft();
        $this->cooldownSecondsRemaining = $remaining > 0 ? $remaining : null;
    }

    /**
     * Лучшая попытка ученика: сначала по факту сдачи, затем по баллу.
     * Баннер результата должен отражать лучшее достижение, а не последнюю
     * попытку, иначе удачная пересдача "для интереса" с худшим результатом
     * выглядела бы как провал уже пройденного теста.
     */
    private function bestAttempt(): ?UserQuizAttempt
    {
        return UserQuizAttempt::where('user_id', auth()->id())
            ->where('quiz_id', $this->quiz->id)
            ->orderByDesc('passed')
            ->orderByDesc('score')
            ->first();
    }

    private function cooldownSecondsLeft(): int
    {
        $latestAttempt = UserQuizAttempt::where('user_id', auth()->id())
            ->where('quiz_id', $this->quiz->id)
            ->latest()
            ->first();

        if (! $latestAttempt) {
            return 0;
        }

        $elapsed = $latestAttempt->created_at->diffInSeconds(now());

        return max(0, self::RETRY_COOLDOWN_SECONDS - $elapsed);
    }

    public function startQuiz()
    {
        $remaining = $this->cooldownSecondsLeft();

        if ($remaining > 0) {
            $this->cooldownSecondsRemaining = $remaining;
            return;
        }

        $this->cooldownSecondsRemaining = null;

        // Перемешиваем вопросы и варианты ответов при каждой попытке,
        // чтобы тест нельзя было пройти простым заучиванием порядка через пересдачи.
        $this->questions = $this->quiz->questions
            ->shuffle()
            ->values()
            ->map(function ($question) {
                $question->setRelation('answers', $question->answers->shuffle()->values());

                return $question;
            });

        $this->quizInProgress = true;
        $this->currentQuestionIndex = 0;
        $this->userAnswers = [];
        $this->quizResult = null;
    }

    public function selectAnswer($questionId, $answerId)
    {
        $this->userAnswers[$questionId] = $answerId;
    }

    public function nextQuestion()
    {
        if ($this->currentQuestionIndex < $this->questions->count() - 1) {
            $this->currentQuestionIndex++;
            $this->dispatch('reset-timer');
        }
    }

    public function previousQuestion()
    {
        if ($this->currentQuestionIndex > 0) {
            $this->currentQuestionIndex--;
            $this->dispatch('reset-timer');
        }
    }

    public function handleTimeOut()
    {
        if ($this->currentQuestionIndex < $this->questions->count() - 1) {
            $this->currentQuestionIndex++;
            $this->dispatch('reset-timer');
        } else {
            $this->submitQuiz();
        }
    }

    public function submitQuiz()
    {
        $correctAnswers = 0;
        $totalQuestions = $this->questions->count();

        foreach ($this->questions as $question) {
            $userAnswerId = $this->userAnswers[$question->id] ?? null;

            if ($userAnswerId) {
                // Query the database directly to avoid any collection hydration or strict type issues
                $isCorrect = \App\Models\QuizAnswer::where('id', $userAnswerId)
                    ->where('is_correct', true)
                    ->exists();

                if ($isCorrect) {
                    $correctAnswers++;
                }
            }
        }

        $score = $totalQuestions > 0 ? round(($correctAnswers / $totalQuestions) * 100) : 0;
        $passed = $score >= $this->quiz->pass_threshold;

        UserQuizAttempt::create([
            'user_id' => auth()->id(),
            'quiz_id' => $this->quiz->id,
            'score' => $score,
            'passed' => $passed,
        ]);

        $bestAttempt = $this->bestAttempt();

        $this->quizResult = [
            'score' => $bestAttempt->score,
            'passed' => $bestAttempt->passed,
            'attemptScore' => $score,
        ];
        $this->quizInProgress = false;
    }

    public function retakeQuiz()
    {
        $this->startQuiz();
    }

    public function render()
    {
        return view('livewire.quizzes.show');
    }
}
