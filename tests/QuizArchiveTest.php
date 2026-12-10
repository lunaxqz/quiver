<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/rules/quiz_archive.php';

final class QuizArchiveTest extends TestCase
{
    public function testDraftQuizCanAlwaysBeArchived(): void
    {
        $quiz = [
            'status'        => 'draft',
            'opens_at'      => null,
            'closes_at'     => null,
            'score_release' => 'manual',
        ];

        $res = quiz_archive_eligibility($quiz, 0, 0, false, '2026-11-10 12:00:00');
        $this->assertTrue($res['can_archive']);
        $this->assertNull($res['reason']);
    }

    public function testOpenOrScheduledPublishedQuizCannotBeArchivedEvenIfScoresAutoRelease(): void
    {
        $scheduledQuiz = [
            'status'        => 'published',
            'opens_at'      => '2026-11-12 08:00:00',
            'closes_at'     => '2026-11-12 09:00:00',
            'score_release' => 'on_submission',
        ];
        $resScheduled = quiz_archive_eligibility($scheduledQuiz, 0, 0, true, '2026-11-10 12:00:00');
        $this->assertFalse($resScheduled['can_archive']);

        $openQuiz = [
            'status'        => 'published',
            'opens_at'      => '2026-11-10 08:00:00',
            'closes_at'     => '2026-11-10 14:00:00',
            'score_release' => 'on_submission',
        ];
        $resOpen = quiz_archive_eligibility($openQuiz, 0, 0, true, '2026-11-10 12:00:00');
        $this->assertFalse($resOpen['can_archive']);
    }

    public function testClosedQuizWithUnreleasedScoresCannotBeArchived(): void
    {
        $closedQuiz = [
            'status'        => 'published',
            'opens_at'      => '2026-11-09 08:00:00',
            'closes_at'     => '2026-11-09 09:00:00',
            'score_release' => 'manual',
            'release_at'    => null,
        ];

        $scoresReleased = quiz_scores_released($closedQuiz, 5, 5, 0, '2026-11-10 12:00:00');
        $this->assertFalse($scoresReleased);

        $elig = quiz_archive_eligibility($closedQuiz, 0, 0, $scoresReleased, '2026-11-10 12:00:00');
        $this->assertFalse($elig['can_archive']);
        $this->assertSame('Release scores to students before archiving this finished quiz.', $elig['reason']);
    }

    public function testClosedQuizWithPendingWrittenGradingCannotBeArchived(): void
    {
        $closedQuiz = [
            'status'        => 'published',
            'opens_at'      => '2026-11-09 08:00:00',
            'closes_at'     => '2026-11-09 09:00:00',
            'score_release' => 'on_submission',
            'release_at'    => null,
        ];

        $scoresReleased = quiz_scores_released($closedQuiz, 5, 3, 3, '2026-11-10 12:00:00');
        $this->assertFalse($scoresReleased);

        $elig = quiz_archive_eligibility($closedQuiz, 0, 2, $scoresReleased, '2026-11-10 12:00:00');
        $this->assertFalse($elig['can_archive']);
    }

    public function testClosedQuizWithScoresReleasedAndReviewStillPrivateCanBeArchived(): void
    {
        $closedQuiz = [
            'status'         => 'published',
            'opens_at'       => '2026-11-09 08:00:00',
            'closes_at'      => '2026-11-09 09:00:00',
            'score_release'  => 'on_submission',
            'review_release' => 'manual',
            'release_at'     => null,
        ];

        $scoresReleased = quiz_scores_released($closedQuiz, 8, 8, 8, '2026-11-10 12:00:00');
        $this->assertTrue($scoresReleased);

        $elig = quiz_archive_eligibility($closedQuiz, 0, 0, $scoresReleased, '2026-11-10 12:00:00');
        $this->assertTrue($elig['can_archive']);
        $this->assertNull($elig['reason']);
    }

    public function testClosedQuizWithScheduledScoreReleasePastDueCanBeArchived(): void
    {
        $closedQuiz = [
            'status'        => 'published',
            'opens_at'      => '2026-11-09 08:00:00',
            'closes_at'     => '2026-11-09 09:00:00',
            'score_release' => 'scheduled',
            'release_at'    => '2026-11-10 10:00:00',
        ];

        $beforeDue = quiz_scores_released($closedQuiz, 4, 4, 0, '2026-11-10 09:30:00');
        $this->assertFalse($beforeDue);

        $afterDue = quiz_scores_released($closedQuiz, 4, 4, 0, '2026-11-10 10:05:00');
        $this->assertTrue($afterDue);

        $elig = quiz_archive_eligibility($closedQuiz, 0, 0, $afterDue, '2026-11-10 10:05:00');
        $this->assertTrue($elig['can_archive']);
    }

    public function testClosedZeroSubmissionQuizRequiresReleasedScorePolicy(): void
    {
        $manualEmpty = [
            'status'        => 'published',
            'opens_at'      => '2026-11-09 08:00:00',
            'closes_at'     => '2026-11-09 09:00:00',
            'score_release' => 'manual',
            'release_at'    => null,
        ];
        $this->assertFalse(quiz_scores_released($manualEmpty, 0, 0, 0, '2026-11-10 12:00:00'));

        $releasedEmpty = $manualEmpty;
        $releasedEmpty['score_release'] = 'on_submission';
        $this->assertTrue(quiz_scores_released($releasedEmpty, 0, 0, 0, '2026-11-10 12:00:00'));
    }
}
