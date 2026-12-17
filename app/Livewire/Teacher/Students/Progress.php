<?php

declare(strict_types=1);

namespace App\Livewire\Teacher\Students;

use App\Models\PracticeSubmission;
use App\Models\Quiz;
use App\Models\User;
use App\Models\UserQuizAttempt;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Progress extends Component
{
    /**
     * Если попытка по тому же тесту пришла быстрее этого числа секунд после
     * предыдущей — это физически слишком быстро, чтобы осмысленно прочитать
     * вопросы заново, и отмечается как подозрительная серия пересдач.
     * Совпадает с кулдауном на пересдачу в App\Livewire\Quizzes\Show.
     */
    private const BURST_THRESHOLD_SECONDS = 120;

    public User $student;

    public string $quizFilter = 'all'; // all, passed, failed
    public string $quizSort = 'date_desc'; // date_desc, date_asc, score_desc

    public string $practiceFilter = 'all'; // all, passed, failed
    public string $practiceSort = 'date_desc'; // date_desc, date_asc

    public function mount(User $student)
    {
        $this->student = $student;
    }

    /**
     * Для каждой попытки считает её порядковый номер и интервал с
     * предыдущей попыткой по тому же тесту (в хронологическом порядке,
     * независимо от фильтра/сортировки таблицы), плюс сводку тестов,
     * где есть подозрительно частые пересдачи подряд.
     */
    private function computeQuizAttemptStats(): array
    {
        $chronological = UserQuizAttempt::where('user_id', $this->student->id)
            ->orderBy('quiz_id')
            ->orderBy('created_at')
            ->get(['id', 'quiz_id', 'created_at']);

        $stats = [];
        $quizIdByAttempt = [];
        $countByQuiz = [];
        $burstCountByQuiz = [];
        $previousCreatedAtByQuiz = [];

        foreach ($chronological as $attempt) {
            $quizId = $attempt->quiz_id;
            $quizIdByAttempt[$attempt->id] = $quizId;
            $countByQuiz[$quizId] = ($countByQuiz[$quizId] ?? 0) + 1;

            $gapSeconds = null;
            if (isset($previousCreatedAtByQuiz[$quizId])) {
                $gapSeconds = $previousCreatedAtByQuiz[$quizId]->diffInSeconds($attempt->created_at);

                if ($gapSeconds < self::BURST_THRESHOLD_SECONDS) {
                    $burstCountByQuiz[$quizId] = ($burstCountByQuiz[$quizId] ?? 0) + 1;
                }
            }
            $previousCreatedAtByQuiz[$quizId] = $attempt->created_at;

            $stats[$attempt->id] = [
                'ordinal' => $countByQuiz[$quizId],
                'gapSeconds' => $gapSeconds,
            ];
        }

        foreach ($stats as $id => $row) {
            $stats[$id]['total'] = $countByQuiz[$quizIdByAttempt[$id]];
        }

        $burstSummary = [];
        if ($burstCountByQuiz !== []) {
            $quizTitles = Quiz::whereIn('id', array_keys($burstCountByQuiz))->pluck('title', 'id');

            foreach ($burstCountByQuiz as $quizId => $burstCount) {
                $burstSummary[] = [
                    'title' => $quizTitles[$quizId] ?? 'Удалённый тест',
                    'totalAttempts' => $countByQuiz[$quizId],
                    'fastRetries' => $burstCount,
                ];
            }
        }

        return [$stats, $burstSummary];
    }

    public function render()
    {
        [$attemptStats, $quizBurstSummary] = $this->computeQuizAttemptStats();

        $quizQuery = UserQuizAttempt::where('user_id', $this->student->id)
            ->with('quiz.course');

        if ($this->quizFilter === 'passed') {
            $quizQuery->where('passed', true);
        } elseif ($this->quizFilter === 'failed') {
            $quizQuery->where('passed', false);
        }

        if ($this->quizSort === 'date_desc') {
            $quizQuery->orderByDesc('created_at');
        } elseif ($this->quizSort === 'date_asc') {
            $quizQuery->orderBy('created_at');
        } elseif ($this->quizSort === 'score_desc') {
            $quizQuery->orderByDesc('score');
        }

        $quizAttempts = $quizQuery->get();

        $practiceQuery = PracticeSubmission::where('user_id', $this->student->id)
            ->with('practice.practicable');

        if ($this->practiceFilter === 'passed') {
            $practiceQuery->where('status', 'completed')->where('passed', true);
        } elseif ($this->practiceFilter === 'failed') {
            $practiceQuery->where(function ($q) {
                $q->where('status', 'failed')
                  ->orWhere(function ($q) {
                      $q->where('status', 'completed')->where('passed', false);
                  });
            });
        }

        if ($this->practiceSort === 'date_desc') {
            $practiceQuery->orderByDesc('created_at');
        } elseif ($this->practiceSort === 'date_asc') {
            $practiceQuery->orderBy('created_at');
        }

        $practiceSubmissions = $practiceQuery->get();

        return view('livewire.teacher.students.progress', [
            'quizAttempts' => $quizAttempts,
            'practiceSubmissions' => $practiceSubmissions,
            'attemptStats' => $attemptStats,
            'quizBurstSummary' => $quizBurstSummary,
        ]);
    }
}
