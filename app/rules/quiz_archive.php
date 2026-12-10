<?php
declare(strict_types=1);

require_once __DIR__ . '/quiz_phase.php';

/**
 * Pure rule: determines whether scores are considered released for a quiz.
 *
 * - If completed attempts exist (> 0): every completed attempt must be graded
 *   and have its score released (either stamped `score_released_at <= now` or
 *   via a due `scheduled` release `release_at <= now`).
 * - If 0 completed attempts exist: scores are considered released when
 *   `score_release === 'on_submission'` (including when the teacher explicitly
 *   clicked "Release scores") or `score_release === 'scheduled'` with `release_at <= now`.
 *
 * @param array<string, mixed> $quiz
 */
function quiz_scores_released(
    array $quiz,
    int $completedAttemptCount,
    int $gradedAttemptCount,
    int $releasedScoreAttemptCount,
    ?string $nowUtc = null
): bool {
    $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
    $scoreMode = (string) ($quiz['score_release'] ?? 'manual');
    $releaseAt = isset($quiz['release_at']) && $quiz['release_at'] !== '' ? (string) $quiz['release_at'] : null;
    $scheduledDue = $scoreMode === 'scheduled' && $releaseAt !== null && $releaseAt <= $now;

    if ($completedAttemptCount <= 0) {
        return $scoreMode === 'on_submission' || $scheduledDue;
    }

    if ($gradedAttemptCount < $completedAttemptCount) {
        return false;
    }

    return $scheduledDue || $releasedScoreAttemptCount >= $gradedAttemptCount;
}

/**
 * Pure rule: determines whether a quiz can be archived right now.
 *
 * - Draft quizzes can always be archived.
 * - Already-archived quizzes cannot be archived again.
 * - Published quizzes can ONLY be archived when:
 *     1. Their window has finished (`quiz_phase(...) === 'closed'`),
 *     2. No attempts are still `in_progress`,
 *     3. No written responses are pending grading, AND
 *     4. At least the scores have been released (`$scoresReleased === true`).
 *   (Answer review release is optional.)
 *
 * @param array<string, mixed> $quiz
 * @return array{can_archive: bool, reason: ?string}
 */
function quiz_archive_eligibility(
    array $quiz,
    int $inProgressCount,
    int $pendingWrittenCount,
    bool $scoresReleased,
    ?string $nowUtc = null
): array {
    $status = (string) ($quiz['status'] ?? 'draft');

    if ($status === 'archived') {
        return [
            'can_archive' => false,
            'reason'      => 'Quiz is already archived.',
        ];
    }

    if ($status === 'draft') {
        return [
            'can_archive' => true,
            'reason'      => null,
        ];
    }

    if ($status !== 'published') {
        return [
            'can_archive' => false,
            'reason'      => 'Invalid quiz status.',
        ];
    }

    $phase = quiz_phase(
        isset($quiz['opens_at']) ? (string) $quiz['opens_at'] : null,
        isset($quiz['closes_at']) ? (string) $quiz['closes_at'] : null,
        $nowUtc
    );

    if ($phase !== 'closed') {
        return [
            'can_archive' => false,
            'reason'      => 'Only finished quizzes whose closing time has passed can be archived.',
        ];
    }

    if ($inProgressCount > 0) {
        return [
            'can_archive' => false,
            'reason'      => 'Wait until all active attempts are finalized before archiving.',
        ];
    }

    if ($pendingWrittenCount > 0) {
        return [
            'can_archive' => false,
            'reason'      => 'Finish grading all written responses and release scores before archiving.',
        ];
    }

    if (!$scoresReleased) {
        return [
            'can_archive' => false,
            'reason'      => 'Release scores to students before archiving this finished quiz.',
        ];
    }

    return [
        'can_archive' => true,
        'reason'      => null,
    ];
}
