<?php
declare(strict_types=1);

/**
 * QuizService handles quiz lifecycle, settings, teacher/admin operations, and CRUD.
 *
 * Core principles:
 * - Every query enforces class ownership (`classes.teacher_id = ?`) unless `$isAdmin === true`.
 * - Stored status: draft, published, archived.
 * - Derived phase: scheduled, open, closed (computed via quiz_phase()).
 * - Archiving finished quizzes: a published quiz can only be archived once it is closed,
 *   has zero running or ungraded written attempts, and has at least released its scores.
 * - Timezone safety: all stored timestamps are UTC.
 * - Frozen published copies: once published, settings cannot be edited; duplicate as new version instead.
 */
final class QuizService
{
    public const PER_PAGE = 10;

    /**
     * Finds a quiz if it belongs to the given teacher (or any quiz when $isAdmin).
     */
    public static function find(int $id, int $teacherId, bool $isAdmin = false): ?array
    {
        AttemptService::finalizeOverdue($id, $isAdmin ? null : $teacherId);

        $sql = 'SELECT q.*, c.name AS class_name, c.section, c.course_code,
                       c.teacher_id AS class_teacher_id, u.full_name AS owner_name
                  FROM quizzes q
                  JOIN classes c ON c.id = q.class_id
                  JOIN users u ON u.id = c.teacher_id
                 WHERE q.id = ?';
        $args = [$id];
        if (!$isAdmin) {
            $sql .= ' AND c.teacher_id = ?';
            $args[] = $teacherId;
        }

        $stmt = db()->prepare($sql);
        $stmt->execute($args);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        return self::decorate($row);
    }

    /**
     * Decorates a quiz row with version number, derived phase, formatted window, counts,
     * score release state, and finished-quiz archive eligibility.
     */
    private static function decorate(array $row): array
    {
        $id = (int) $row['id'];
        $classId = (int) $row['class_id'];
        $now = utc_now();
        $pdo = db();

        // Stamp due scheduled releases onto graded attempts so release state stays consistent
        if ($row['release_at'] !== null && (string) $row['release_at'] <= $now) {
            if (($row['score_release'] ?? '') === 'scheduled') {
                $pdo->prepare(
                    "UPDATE quiz_attempts
                        SET score_released_at = COALESCE(score_released_at, ?)
                      WHERE quiz_id = ? AND status = 'graded'"
                )->execute([(string) $row['release_at'], $id]);
            }
            if (($row['review_release'] ?? '') === 'scheduled') {
                $pdo->prepare(
                    "UPDATE quiz_attempts
                        SET review_released_at = COALESCE(review_released_at, ?)
                      WHERE quiz_id = ? AND status = 'graded'"
                )->execute([(string) $row['release_at'], $id]);
            }
        }

        // Version: trace previous_version_id chain
        $version = 1;
        $prev = $row['previous_version_id'];
        while ($prev !== null) {
            $version++;
            $pStmt = $pdo->prepare('SELECT previous_version_id FROM quizzes WHERE id = ?');
            $pStmt->execute([(int) $prev]);
            $prev = $pStmt->fetchColumn();
            if ($prev === false) {
                break;
            }
        }
        $row['version'] = $version;

        // Derived phase
        if ($row['status'] === 'draft') {
            $row['phase'] = 'draft';
        } elseif ($row['status'] === 'archived') {
            $row['phase'] = 'archived';
        } else {
            $row['phase'] = quiz_phase($row['opens_at'], $row['closes_at'], $now);
        }

        // Manila window formatted
        $row['window_formatted'] = format_window_manila($row['opens_at'], $row['closes_at']);

        // Attempt aggregate counts (running, submitted/graded, graded, score released)
        $aggStmt = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                SUM(CASE WHEN status IN ('submitted', 'graded') THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN status = 'graded' THEN 1 ELSE 0 END) AS graded_count,
                SUM(CASE WHEN status = 'graded' AND score_released_at IS NOT NULL AND score_released_at <= ? THEN 1 ELSE 0 END) AS released_score_count
               FROM quiz_attempts
              WHERE quiz_id = ?"
        );
        $aggStmt->execute([$now, $id]);
        $agg = $aggStmt->fetch() ?: [];

        $inProgressCount    = (int) ($agg['in_progress_count'] ?? 0);
        $completedCount     = (int) ($agg['completed_count'] ?? 0);
        $gradedCount        = (int) ($agg['graded_count'] ?? 0);
        $releasedScoreCount = (int) ($agg['released_score_count'] ?? 0);

        $row['in_progress_count'] = $inProgressCount;
        $row['submitted_count']   = $completedCount;
        $row['graded_count']      = $gradedCount;

        $rStmt = $pdo->prepare('SELECT COUNT(*) FROM class_memberships WHERE class_id = ? AND removed_at IS NULL');
        $rStmt->execute([$classId]);
        $row['roster_count'] = (int) $rStmt->fetchColumn();

        // Pending written responses count (for 'Grade · N pending →' link)
        $pStmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM responses r
               JOIN quiz_attempts a ON a.id = r.attempt_id
               JOIN quiz_questions qq ON qq.id = r.quiz_question_id
              WHERE a.quiz_id = ?
                AND a.status IN ('submitted', 'graded')
                AND qq.type IN ('short', 'essay')
                AND r.points_awarded IS NULL
                AND TRIM(COALESCE(r.answer_text, '')) <> ''"
        );
        $pStmt->execute([$id]);
        $row['pending_written_count'] = (int) $pStmt->fetchColumn();

        // Score release & finished-quiz archive eligibility
        $scoresReleased = quiz_scores_released($row, $completedCount, $gradedCount, $releasedScoreCount, $now);
        $elig = quiz_archive_eligibility($row, $inProgressCount, $row['pending_written_count'], $scoresReleased, $now);
        $row['scores_released']      = $scoresReleased;
        $row['can_archive']          = $elig['can_archive'];
        $row['archive_block_reason'] = $elig['reason'];

        // Question count and points
        $qStmt = $pdo->prepare('SELECT COUNT(*), COALESCE(SUM(points), 0) FROM quiz_questions WHERE quiz_id = ?');
        $qStmt->execute([$id]);
        [$qCount, $points] = $qStmt->fetch(PDO::FETCH_NUM);
        $row['questions_count'] = (int) $qCount;
        $row['total_points']    = (float) $points;

        return $row;
    }

    /**
     * Lists quizzes for teacher (or across the school when $isAdmin) with filtering, search, and pagination.
     */
    public static function listForTeacher(
        int $teacherId,
        string $q = '',
        string $classId = '',
        string $state = '',
        string $tab = 'all',
        int $page = 1,
        bool $isAdmin = false
    ): array {
        AttemptService::finalizeOverdue(null, $isAdmin ? null : $teacherId);

        $where = [];
        $args  = [];
        if (!$isAdmin) {
            $where[] = 'c.teacher_id = ?';
            $args[]  = $teacherId;
        }

        if ($tab === 'drafts') {
            $where[] = "q.status = 'draft'";
        } elseif ($tab === 'published') {
            $where[] = "q.status = 'published'";
        } elseif ($tab === 'archived') {
            $where[] = "q.status = 'archived'";
        } else {
            // 'all' tab shows everything except archived
            $where[] = "q.status != 'archived'";
        }

        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if ($isAdmin) {
                $where[] = '(q.title LIKE ? OR c.name LIKE ? OR c.course_code LIKE ? OR c.section LIKE ? OR u.full_name LIKE ?)';
                array_push($args, $like, $like, $like, $like, $like);
            } else {
                $where[] = '(q.title LIKE ? OR c.name LIKE ? OR c.course_code LIKE ? OR c.section LIKE ?)';
                array_push($args, $like, $like, $like, $like);
            }
        }

        if ($classId !== '' && is_numeric($classId)) {
            $where[] = 'q.class_id = ?';
            $args[] = (int) $classId;
        }

        $sql = 'SELECT q.*, c.name AS class_name, c.section, c.course_code,
                       c.teacher_id AS class_teacher_id, u.full_name AS owner_name
                  FROM quizzes q
                  JOIN classes c ON c.id = q.class_id
                  JOIN users u ON u.id = c.teacher_id
                 WHERE ' . implode(' AND ', $where) . '
              ORDER BY q.updated_at DESC, q.id DESC';

        $stmt = db()->prepare($sql);
        $stmt->execute($args);
        $all = $stmt->fetchAll();

        // Decorate
        $decorated = [];
        foreach ($all as $item) {
            $dec = self::decorate($item);
            if ($state !== '') {
                if ($state === 'draft' && $dec['phase'] !== 'draft') {
                    continue;
                }
                if ($state === 'open' && $dec['phase'] !== 'open') {
                    continue;
                }
                if ($state === 'scheduled' && $dec['phase'] !== 'scheduled') {
                    continue;
                }
                if ($state === 'closed' && $dec['phase'] !== 'closed') {
                    continue;
                }
                if ($state === 'archived' && $dec['phase'] !== 'archived') {
                    continue;
                }
            }
            $decorated[] = $dec;
        }

        $total = count($decorated);
        $offset = max(0, ($page - 1) * self::PER_PAGE);
        $paged = array_slice($decorated, $offset, self::PER_PAGE);

        return [
            'items' => $paged,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'page'  => $page,
        ];
    }

    /**
     * Counts quizzes by tab for teacher (or all school quizzes when $isAdmin).
     */
    public static function countForTeacher(int $teacherId, string $tab = 'all', bool $isAdmin = false): int
    {
        $where = [];
        $args  = [];
        if (!$isAdmin) {
            $where[] = 'c.teacher_id = ?';
            $args[]  = $teacherId;
        }
        if ($tab === 'drafts') {
            $where[] = "q.status = 'draft'";
        } elseif ($tab === 'published') {
            $where[] = "q.status = 'published'";
        } elseif ($tab === 'archived') {
            $where[] = "q.status = 'archived'";
        } else {
            $where[] = "q.status != 'archived'";
        }

        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM quizzes q JOIN classes c ON c.id = q.class_id WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Active classes owned by teacher (or all active classes across the school when $isAdmin).
     */
    public static function activeClassesForTeacher(int $teacherId, bool $isAdmin = false): array
    {
        if ($isAdmin) {
            $stmt = db()->query(
                'SELECT c.id, c.name, c.section, c.course_code, u.full_name AS owner_name
                   FROM classes c
                   JOIN users u ON u.id = c.teacher_id
                  WHERE c.archived_at IS NULL
                  ORDER BY c.name, c.section'
            );
            return $stmt->fetchAll();
        }

        $stmt = db()->prepare(
            'SELECT c.id, c.name, c.section, c.course_code, u.full_name AS owner_name
               FROM classes c
               JOIN users u ON u.id = c.teacher_id
              WHERE c.teacher_id = ? AND c.archived_at IS NULL
              ORDER BY c.name, c.section'
        );
        $stmt->execute([$teacherId]);
        return $stmt->fetchAll();
    }

    /**
     * Creates a new draft quiz.
     */
    public static function createDraft(int $teacherId, int $classId, string $title, bool $isAdmin = false): int
    {
        if ($isAdmin) {
            $classStmt = db()->prepare('SELECT id FROM classes WHERE id = ? AND archived_at IS NULL');
            $classStmt->execute([$classId]);
        } else {
            $classStmt = db()->prepare('SELECT id FROM classes WHERE id = ? AND teacher_id = ? AND archived_at IS NULL');
            $classStmt->execute([$classId, $teacherId]);
        }
        if (!$classStmt->fetch()) {
            throw new InvalidArgumentException('Class not found or not owned.');
        }

        $title = trim($title);
        if ($title === '') {
            $title = 'Untitled Quiz';
        }
        if (mb_strlen($title) > 160) {
            $title = mb_substr($title, 0, 160);
        }

        $now = utc_now();
        $stmt = db()->prepare(
            'INSERT INTO quizzes (
                class_id, created_by, title, instructions, status, duration_min,
                max_attempts, score_policy, score_release, review_release, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $classId,
            $teacherId,
            $title,
            "Follow each question's instructions.",
            'draft',
            45,
            1,
            'highest',
            'manual',
            'manual',
            $now,
            $now,
        ]);

        return (int) db()->lastInsertId();
    }

    /**
     * Validates form settings.
     */
    public static function validateSettings(array $d, int $teacherId, bool $isAdmin = false): array
    {
        $errors = [];

        // Title
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') {
            $errors['title'] = 'Enter a quiz title.';
        } elseif (mb_strlen($title) > 160) {
            $errors['title'] = 'Keep title under 160 characters.';
        }

        // Class
        $classId = (int) ($d['class_id'] ?? 0);
        if ($isAdmin) {
            $cStmt = db()->prepare('SELECT id FROM classes WHERE id = ? AND archived_at IS NULL');
            $cStmt->execute([$classId]);
        } else {
            $cStmt = db()->prepare('SELECT id FROM classes WHERE id = ? AND teacher_id = ? AND archived_at IS NULL');
            $cStmt->execute([$classId, $teacherId]);
        }
        if (!$cStmt->fetch()) {
            $errors['class_id'] = 'Select an active class.';
        }

        // Instructions
        $instructions = trim((string) ($d['instructions'] ?? ''));
        if (mb_strlen($instructions) > 5000) {
            $errors['instructions'] = 'Keep instructions under 5,000 characters.';
        }

        // Duration
        $duration = (int) ($d['duration_min'] ?? 0);
        if ($duration < 1 || $duration > 600) {
            $errors['duration_min'] = 'Duration must be between 1 and 600 minutes.';
        }

        // Max attempts
        $attempts = (int) ($d['max_attempts'] ?? 1);
        if ($attempts < 1 || $attempts > 10) {
            $errors['max_attempts'] = 'Attempts must be between 1 and 10.';
        }

        // Score policy
        $policy = (string) ($d['score_policy'] ?? 'highest');
        if (!in_array($policy, ['highest', 'latest'], true)) {
            $errors['score_policy'] = 'Invalid score policy.';
        }

        // Dates (if provided)
        $opensManila = trim((string) ($d['opens_at_manila'] ?? ''));
        $closesManila = trim((string) ($d['closes_at_manila'] ?? ''));

        $opensUtc = null;
        $closesUtc = null;

        if ($opensManila !== '') {
            $opensUtc = manila_to_utc($opensManila);
            if ($opensUtc === null) {
                $errors['opens_at'] = 'Invalid opening date/time.';
            }
        }
        if ($closesManila !== '') {
            $closesUtc = manila_to_utc($closesManila);
            if ($closesUtc === null) {
                $errors['closes_at'] = 'Invalid closing date/time.';
            }
        }

        if ($opensUtc !== null && $closesUtc !== null && $errors === []) {
            if ($closesUtc <= $opensUtc) {
                $errors['closes_at'] = 'Closes must be after opening time.';
            }
        }

        return $errors;
    }

    /**
     * Saves settings for a draft quiz.
     */
    public static function saveSettings(int $id, int $teacherId, array $d, bool $isAdmin = false): void
    {
        $quiz = self::find($id, $teacherId, $isAdmin);
        if (!$quiz) {
            throw new RuntimeException('Quiz not found or not owned.');
        }

        if ($quiz['status'] !== 'draft') {
            throw new RuntimeException('Published quizzes are frozen. Duplicate as a new version to make changes.');
        }

        $opensUtc = manila_to_utc($d['opens_at_manila'] ?? null);
        $closesUtc = manila_to_utc($d['closes_at_manila'] ?? null);

        $scoreRelease = ($d['hold_score'] ?? false) ? 'manual' : 'on_submission';
        $reviewRelease = ($d['hold_review'] ?? false) ? 'manual' : 'on_submission';

        $stmt = db()->prepare(
            'UPDATE quizzes
                SET title = ?,
                    class_id = ?,
                    instructions = ?,
                    opens_at = ?,
                    closes_at = ?,
                    duration_min = ?,
                    max_attempts = ?,
                    score_policy = ?,
                    score_release = ?,
                    review_release = ?,
                    updated_at = ?
              WHERE id = ?'
        );

        $stmt->execute([
            trim($d['title']),
            (int) $d['class_id'],
            trim($d['instructions'] ?? ''),
            $opensUtc,
            $closesUtc,
            (int) ($d['duration_min'] ?? 45),
            (int) ($d['max_attempts'] ?? 1),
            $d['score_policy'] ?? 'highest',
            $scoreRelease,
            $reviewRelease,
            utc_now(),
            $id,
        ]);
    }

    /**
     * Archives or restores a quiz.
     * Draft quizzes can always be archived; published quizzes can only be archived when finished
     * (`phase === 'closed'`) and at least the scores have been released.
     */
    public static function setArchived(int $id, int $teacherId, bool $archived, bool $isAdmin = false): void
    {
        $quiz = self::find($id, $teacherId, $isAdmin);
        if (!$quiz) {
            throw new RuntimeException('Quiz not found or not owned.');
        }

        $now = utc_now();
        if ($archived) {
            if (empty($quiz['can_archive'])) {
                throw new DomainException((string) ($quiz['archive_block_reason'] ?? 'This quiz cannot be archived yet.'));
            }
            $stmt = db()->prepare("UPDATE quizzes SET status = 'archived', archived_at = ?, updated_at = ? WHERE id = ?");
            $stmt->execute([$now, $now, $id]);
        } else {
            // Restore back to draft if it had no published_at, or published
            $status = $quiz['published_at'] !== null ? 'published' : 'draft';
            $stmt = db()->prepare('UPDATE quizzes SET status = ?, archived_at = NULL, updated_at = ? WHERE id = ?');
            $stmt->execute([$status, $now, $id]);
        }
    }

    /**
     * Permanently deletes a quiz and its questions inside a transaction.
     * Quizzes with student attempts cannot be hard-deleted (even by admins); archive them instead.
     * Teachers can only delete unpublished drafts.
     */
    public static function delete(int $id, int $teacherId, bool $isAdmin = false): void
    {
        $quiz = self::find($id, $teacherId, $isAdmin);
        if (!$quiz) {
            throw new RuntimeException('Quiz not found or not owned.');
        }
        if (!$isAdmin && $quiz['published_at'] !== null) {
            throw new DomainException('Published quizzes cannot be deleted by teachers. Archive finished quizzes instead.');
        }

        $pdo = db();
        $attStmt = $pdo->prepare('SELECT COUNT(*) FROM quiz_attempts WHERE quiz_id = ?');
        $attStmt->execute([$id]);
        if ((int) $attStmt->fetchColumn() > 0) {
            throw new DomainException('This quiz has student attempt records and cannot be permanently deleted. Archive it instead.');
        }

        $pdo->beginTransaction();
        try {
            self::deleteInTransaction($pdo, $id);
            $pdo->commit();
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }

    /** Internal transaction-safe delete helper used by QuizService::delete() and ClassService::deleteInTransaction(). */
    public static function deleteInTransaction(PDO $pdo, int $quizId): void
    {
        $pdo->prepare('UPDATE quizzes SET previous_version_id = NULL WHERE previous_version_id = ?')
            ->execute([$quizId]);

        $pdo->prepare(
            'DELETE ge FROM grade_events ge
               JOIN responses r ON r.id = ge.response_id
               JOIN quiz_attempts a ON a.id = r.attempt_id
              WHERE a.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare(
            'DELETE ro FROM response_options ro
               JOIN responses r ON r.id = ro.response_id
               JOIN quiz_attempts a ON a.id = r.attempt_id
              WHERE a.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare(
            'DELETE r FROM responses r
               JOIN quiz_attempts a ON a.id = r.attempt_id
              WHERE a.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare(
            'DELETE r FROM responses r
               JOIN quiz_questions qq ON qq.id = r.quiz_question_id
              WHERE qq.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare(
            'DELETE ae FROM attempt_events ae
               JOIN quiz_attempts a ON a.id = ae.attempt_id
              WHERE a.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare('DELETE FROM quiz_attempts WHERE quiz_id = ?')
            ->execute([$quizId]);

        $pdo->prepare(
            'DELETE qqo FROM quiz_question_options qqo
               JOIN quiz_questions qq ON qq.id = qqo.quiz_question_id
              WHERE qq.quiz_id = ?'
        )->execute([$quizId]);

        $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id = ?')
            ->execute([$quizId]);

        $pdo->prepare('DELETE FROM quizzes WHERE id = ?')
            ->execute([$quizId]);
    }

    /**
     * Duplicates a quiz as a new version in draft status.
     */
    public static function duplicateAsVersion(int $id, int $teacherId, bool $isAdmin = false): int
    {
        $source = self::find($id, $teacherId, $isAdmin);
        if (!$source) {
            throw new RuntimeException('Quiz not found or not owned.');
        }

        $cs = db()->prepare('SELECT 1 FROM classes WHERE id = ? AND archived_at IS NULL');
        $cs->execute([(int) $source['class_id']]);
        if ($cs->fetchColumn() === false) {
            throw new DomainException('Restore the archived class before duplicating its quizzes.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $now = utc_now();
            $stmt = $pdo->prepare(
                'INSERT INTO quizzes (
                    class_id, created_by, previous_version_id, title, instructions, status,
                    opens_at, closes_at, duration_min, max_attempts, score_policy,
                    score_release, review_release, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $source['class_id'],
                $teacherId,
                $id,
                $source['title'],
                $source['instructions'],
                'draft',
                $source['opens_at'],
                $source['closes_at'],
                $source['duration_min'],
                $source['max_attempts'],
                $source['score_policy'],
                $source['score_release'],
                $source['review_release'],
                $now,
                $now,
            ]);
            $newId = (int) $pdo->lastInsertId();

            // Copy questions from source if any exist
            $qStmt = $pdo->prepare('SELECT * FROM quiz_questions WHERE quiz_id = ? ORDER BY position');
            $qStmt->execute([$id]);
            $questions = $qStmt->fetchAll();

            $insQ = $pdo->prepare(
                'INSERT INTO quiz_questions (quiz_id, source_question_id, position, type, prompt, points, rubric)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insOpt = $pdo->prepare(
                'INSERT INTO quiz_question_options (quiz_question_id, label, is_correct, position)
                 VALUES (?, ?, ?, ?)'
            );

            foreach ($questions as $q) {
                $insQ->execute([
                    $newId,
                    $q['source_question_id'],
                    $q['position'],
                    $q['type'],
                    $q['prompt'],
                    $q['points'],
                    $q['rubric'],
                ]);
                $newQId = (int) $pdo->lastInsertId();

                $optStmt = $pdo->prepare('SELECT * FROM quiz_question_options WHERE quiz_question_id = ? ORDER BY position');
                $optStmt->execute([(int) $q['id']]);
                foreach ($optStmt->fetchAll() as $opt) {
                    $insOpt->execute([
                        $newQId,
                        $opt['label'],
                        $opt['is_correct'],
                        $opt['position'],
                    ]);
                }
            }

            $pdo->commit();
            return $newId;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Returns all copied questions for a quiz with their options.
     */
    public static function getQuestions(int $quizId): array
    {
        $stmt = db()->prepare(
            'SELECT * FROM quiz_questions WHERE quiz_id = ? ORDER BY position ASC'
        );
        $stmt->execute([$quizId]);
        $questions = $stmt->fetchAll();

        $optStmt = db()->prepare(
            'SELECT * FROM quiz_question_options WHERE quiz_question_id = ? ORDER BY position ASC'
        );

        foreach ($questions as &$q) {
            $optStmt->execute([(int) $q['id']]);
            $q['options'] = $optStmt->fetchAll();
        }
        unset($q);

        return $questions;
    }

    /**
     * Returns blocking issues for publishing.
     */
    public static function getBlockers(int $quizId, int $teacherId, bool $isAdmin = false): array
    {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz) {
            return ['Quiz not found or not owned.'];
        }
        $questions = self::getQuestions($quizId);
        return quiz_blockers($quiz, $questions);
    }

    /**
     * Adds questions from the question bank to the quiz draft.
     * Deep-copies prompt, points, type, rubric, and options.
     */
    public static function addBankQuestions(int $quizId, int $teacherId, array $bankQuestionIds, bool $isAdmin = false): int
    {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz) {
            throw new RuntimeException('Quiz not found or not owned.');
        }
        if ($quiz['status'] !== 'draft') {
            throw new RuntimeException('Published quizzes are frozen and cannot be edited. Duplicate as a new version instead.');
        }

        if (empty($bankQuestionIds)) {
            return 0;
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Lock the draft quiz row to serialize concurrent "Add from bank" submits
            $qLock = $pdo->prepare("SELECT status FROM quizzes WHERE id = ? FOR UPDATE");
            $qLock->execute([$quizId]);
            if ($qLock->fetchColumn() !== 'draft') {
                $pdo->rollBack();
                throw new RuntimeException('Published quizzes are frozen and cannot be edited. Duplicate as a new version instead.');
            }

            // Track bank questions already present in this quiz so duplicates / double-clicks are skipped
            $exStmt = $pdo->prepare('SELECT source_question_id FROM quiz_questions WHERE quiz_id = ? AND source_question_id IS NOT NULL');
            $exStmt->execute([$quizId]);
            $existingSources = [];
            foreach ($exStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $existingSources[(int) $sid] = true;
            }

            $posStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM quiz_questions WHERE quiz_id = ?');
            $posStmt->execute([$quizId]);
            $curPos = (int) $posStmt->fetchColumn();

            $qBankStmt = $isAdmin
                ? $pdo->prepare('SELECT * FROM questions WHERE id = ? AND archived_at IS NULL')
                : $pdo->prepare('SELECT * FROM questions WHERE id = ? AND teacher_id = ? AND archived_at IS NULL');
            $optBankStmt = $pdo->prepare(
                'SELECT * FROM question_options WHERE question_id = ? ORDER BY position ASC'
            );

            $insQ = $pdo->prepare(
                'INSERT INTO quiz_questions (quiz_id, source_question_id, position, type, prompt, points, rubric)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insOpt = $pdo->prepare(
                'INSERT INTO quiz_question_options (quiz_question_id, label, is_correct, position)
                 VALUES (?, ?, ?, ?)'
            );

            $count = 0;
            foreach ($bankQuestionIds as $bId) {
                $bId = (int) $bId;
                if ($bId <= 0 || isset($existingSources[$bId])) {
                    continue;
                }

                $qBankStmt->execute($isAdmin ? [$bId] : [$bId, $teacherId]);
                $bankQ = $qBankStmt->fetch();
                if (!$bankQ) {
                    continue;
                }
                $existingSources[$bId] = true;

                $curPos++;
                $insQ->execute([
                    $quizId,
                    $bankQ['id'],
                    $curPos,
                    $bankQ['type'],
                    $bankQ['prompt'],
                    $bankQ['points'],
                    $bankQ['rubric'],
                ]);
                $newQId = (int) $pdo->lastInsertId();

                $optBankStmt->execute([$bId]);
                $bankOpts = $optBankStmt->fetchAll();
                foreach ($bankOpts as $opt) {
                    $insOpt->execute([
                        $newQId,
                        $opt['label'],
                        $opt['is_correct'],
                        $opt['position'],
                    ]);
                }
                $count++;
            }

            $pdo->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
            $pdo->commit();
            return $count;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Updates inline points for a question in a draft quiz.
     */
    public static function updateQuestionPoints(
        int $quizId,
        int $teacherId,
        int $quizQuestionId,
        float $points,
        bool $isAdmin = false
    ): void {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz) {
            throw new RuntimeException('Quiz not found or not owned.');
        }
        if ($quiz['status'] !== 'draft') {
            throw new RuntimeException('Published quizzes are frozen and cannot be edited. Duplicate as a new version instead.');
        }

        $points = min(100.0, max(0.25, round($points, 2)));

        $stmt = db()->prepare(
            'UPDATE quiz_questions SET points = ? WHERE id = ? AND quiz_id = ?'
        );
        $stmt->execute([$points, $quizQuestionId, $quizId]);

        db()->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
    }

    /**
     * Reorders questions within a draft quiz.
     */
    public static function reorderQuestions(int $quizId, int $teacherId, array $orderedIds, bool $isAdmin = false): void
    {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz || $quiz['status'] !== 'draft') {
            throw new RuntimeException('Cannot reorder: quiz is frozen or not found.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $curStmt = $pdo->prepare('SELECT id FROM quiz_questions WHERE quiz_id = ? ORDER BY position ASC FOR UPDATE');
            $curStmt->execute([$quizId]);
            $existingIds = array_map('intval', $curStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($existingIds === []) {
                $pdo->commit();
                return;
            }

            // Build a complete, deduplicated ordering of all questions in this quiz
            $existingMap = array_flip($existingIds);
            $finalOrder = [];
            foreach ($orderedIds as $rawId) {
                $qId = (int) $rawId;
                if (isset($existingMap[$qId]) && !isset($finalOrder[$qId])) {
                    $finalOrder[$qId] = $qId;
                }
            }
            foreach ($existingIds as $qId) {
                if (!isset($finalOrder[$qId])) {
                    $finalOrder[$qId] = $qId;
                }
            }
            $finalList = array_values($finalOrder);

            // Temporary positive offset pass (position is SMALLINT UNSIGNED, so negative values overflow)
            $tmpStmt = $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ? AND quiz_id = ?');
            foreach ($finalList as $idx => $qId) {
                $tmpStmt->execute([10000 + $idx + 1, $qId, $quizId]);
            }

            // Final 1..N pass
            $posStmt = $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ? AND quiz_id = ?');
            foreach ($finalList as $idx => $qId) {
                $posStmt->execute([$idx + 1, $qId, $quizId]);
            }

            $pdo->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Moves a question one position up or down.
     */
    public static function moveQuestion(
        int $quizId,
        int $teacherId,
        int $quizQuestionId,
        string $direction,
        bool $isAdmin = false
    ): void {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz || $quiz['status'] !== 'draft') {
            throw new RuntimeException('Cannot reorder: quiz is frozen or not found.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, position FROM quiz_questions WHERE id = ? AND quiz_id = ?');
            $stmt->execute([$quizQuestionId, $quizId]);
            $cur = $stmt->fetch();
            if (!$cur) {
                $pdo->rollBack();
                return;
            }

            $curPos = (int) $cur['position'];
            if ($direction === 'up') {
                $swapStmt = $pdo->prepare(
                    'SELECT id, position FROM quiz_questions WHERE quiz_id = ? AND position < ? ORDER BY position DESC LIMIT 1'
                );
            } else {
                $swapStmt = $pdo->prepare(
                    'SELECT id, position FROM quiz_questions WHERE quiz_id = ? AND position > ? ORDER BY position ASC LIMIT 1'
                );
            }
            $swapStmt->execute([$quizId, $curPos]);
            $target = $swapStmt->fetch();
            if (!$target) {
                $pdo->rollBack();
                return;
            }

            $targetId = (int) $target['id'];
            $targetPos = (int) $target['position'];

            // Swap using temporary position 0
            $pdo->prepare('UPDATE quiz_questions SET position = 0 WHERE id = ?')->execute([$cur['id']]);
            $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ?')->execute([$curPos, $targetId]);
            $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ?')->execute([$targetPos, $cur['id']]);

            $pdo->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Removes a question from a draft quiz and normalizes positions.
     */
    public static function removeQuestion(int $quizId, int $teacherId, int $quizQuestionId, bool $isAdmin = false): void
    {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz || $quiz['status'] !== 'draft') {
            throw new RuntimeException('Cannot remove question: quiz is frozen or not found.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM quiz_question_options WHERE quiz_question_id = ?')->execute([$quizQuestionId]);
            $pdo->prepare('DELETE FROM quiz_questions WHERE id = ? AND quiz_id = ?')->execute([$quizQuestionId, $quizId]);

            $qStmt = $pdo->prepare('SELECT id FROM quiz_questions WHERE quiz_id = ? ORDER BY position ASC');
            $qStmt->execute([$quizId]);
            $remaining = $qStmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($remaining as $i => $qId) {
                $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ?')->execute([10000 + $i + 1, $qId]);
            }
            foreach ($remaining as $i => $qId) {
                $pdo->prepare('UPDATE quiz_questions SET position = ? WHERE id = ?')->execute([$i + 1, $qId]);
            }

            $pdo->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Updates prompt, points, rubric and options for an individual question copy.
     */
    public static function updateQuestionCopy(
        int $quizId,
        int $teacherId,
        int $quizQuestionId,
        array $data,
        bool $isAdmin = false
    ): void {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz || $quiz['status'] !== 'draft') {
            throw new RuntimeException('Cannot edit question copy: quiz is frozen or not found.');
        }

        $prompt = trim((string) ($data['prompt'] ?? ''));
        if ($prompt === '') {
            throw new InvalidArgumentException('Question prompt cannot be empty.');
        }
        if (mb_strlen($prompt) > 5000) {
            throw new InvalidArgumentException('Keep the question prompt under 5,000 characters.');
        }

        $rawPoints = $data['points'] ?? 1.0;
        if (!is_numeric($rawPoints) || (float) $rawPoints < 0.25 || (float) $rawPoints > 100.0) {
            throw new InvalidArgumentException('Points must be between 0.25 and 100.');
        }
        $points = round((float) $rawPoints, 2);
        $rubric = !empty($data['rubric']) ? trim((string) $data['rubric']) : null;
        if ($rubric !== null && mb_strlen($rubric) > 5000) {
            throw new InvalidArgumentException('Keep the marking rubric under 5,000 characters.');
        }

        $pdo = db();
        $typeStmt = $pdo->prepare('SELECT type FROM quiz_questions WHERE id = ? AND quiz_id = ?');
        $typeStmt->execute([$quizQuestionId, $quizId]);
        $qType = $typeStmt->fetchColumn();
        if ($qType === false) {
            throw new RuntimeException('Question copy not found in this quiz.');
        }
        $qType = (string) $qType;

        $normalizedOptions = null;
        if (isset($data['options']) && is_array($data['options'])) {
            if ($qType === 'short') {
                $seen = [];
                $normalizedOptions = [];
                foreach ($data['options'] as $opt) {
                    $label = trim(preg_replace('/\s+/u', ' ', (string) ($opt['label'] ?? '')) ?? '');
                    if ($label === '') {
                        continue;
                    }
                    if (mb_strlen($label) > 200) {
                        throw new InvalidArgumentException('Keep each accepted answer under 200 characters.');
                    }
                    $k = mb_strtolower($label);
                    if (!isset($seen[$k])) {
                        $seen[$k] = true;
                        $normalizedOptions[] = ['label' => $label, 'is_correct' => 1];
                    }
                }
                if (empty($normalizedOptions)) {
                    throw new InvalidArgumentException('Provide at least one accepted answer.');
                }
                if (count($normalizedOptions) > QuestionService::MAX_ACCEPTED) {
                    throw new InvalidArgumentException('Use at most ' . QuestionService::MAX_ACCEPTED . ' accepted answers.');
                }
            } elseif (in_array($qType, ['single', 'true_false', 'multi'], true)) {
                $seen = [];
                $normalizedOptions = [];
                $correctCount = 0;
                foreach ($data['options'] as $opt) {
                    $label = trim((string) ($opt['label'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    if (mb_strlen($label) > 500) {
                        throw new InvalidArgumentException('Keep each choice under 500 characters.');
                    }
                    $k = mb_strtolower($label);
                    if (isset($seen[$k])) {
                        throw new InvalidArgumentException('Two answer choices are identical. Make each one different.');
                    }
                    $seen[$k] = true;
                    $isCorrect = !empty($opt['is_correct']) ? 1 : 0;
                    if ($isCorrect === 1) {
                        $correctCount++;
                    }
                    $normalizedOptions[] = ['label' => $label, 'is_correct' => $isCorrect];
                }
                if (count($normalizedOptions) < 2) {
                    throw new InvalidArgumentException('Give at least two answer choices.');
                }
                if ($correctCount === 0) {
                    throw new InvalidArgumentException('Mark at least one correct answer.');
                }
                if (in_array($qType, ['single', 'true_false'], true) && $correctCount !== 1) {
                    throw new InvalidArgumentException('Single-choice and true/false questions must have exactly one correct answer.');
                }
            }
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'UPDATE quiz_questions SET prompt = ?, points = ?, rubric = ? WHERE id = ? AND quiz_id = ?'
            );
            $stmt->execute([$prompt, $points, $rubric, $quizQuestionId, $quizId]);

            if ($normalizedOptions !== null) {
                $pdo->prepare('DELETE FROM quiz_question_options WHERE quiz_question_id = ?')->execute([$quizQuestionId]);
                $insOpt = $pdo->prepare(
                    'INSERT INTO quiz_question_options (quiz_question_id, label, is_correct, position) VALUES (?, ?, ?, ?)'
                );
                $pos = 1;
                foreach ($normalizedOptions as $opt) {
                    $insOpt->execute([$quizQuestionId, $opt['label'], $opt['is_correct'], $pos++]);
                }
            }

            $pdo->prepare('UPDATE quizzes SET updated_at = ? WHERE id = ?')->execute([utc_now(), $quizId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Publishes a quiz if there are zero blockers, freezing its contents.
     */
    public static function publish(int $quizId, int $teacherId, bool $isAdmin = false): array
    {
        $quiz = self::find($quizId, $teacherId, $isAdmin);
        if (!$quiz) {
            return ['success' => false, 'blockers' => ['Quiz not found or not owned.']];
        }
        if ($quiz['status'] !== 'draft') {
            return ['success' => false, 'blockers' => ['Quiz is already published or archived.']];
        }

        $cs = db()->prepare('SELECT 1 FROM classes WHERE id = ? AND archived_at IS NULL');
        $cs->execute([(int) $quiz['class_id']]);
        if ($cs->fetchColumn() === false) {
            return ['success' => false, 'blockers' => ['This quiz\'s class is archived. Restore the class before publishing.']];
        }

        $blockers = self::getBlockers($quizId, $teacherId, $isAdmin);
        if (!empty($blockers)) {
            return ['success' => false, 'blockers' => $blockers];
        }

        $now = utc_now();
        $stmt = db()->prepare(
            'UPDATE quizzes SET status = "published", published_at = ?, updated_at = ? WHERE id = ? AND status = "draft"'
        );
        $stmt->execute([$now, $now, $quizId]);

        return ['success' => true, 'blockers' => []];
    }

    /**
     * Lists bank questions for this teacher (or across the school when $isAdmin), noting which ones are already added.
     */
    public static function getAvailableBankQuestions(
        int $teacherId,
        int $quizId,
        string $q = '',
        string $type = '',
        bool $isAdmin = false
    ): array {
        $sql = 'SELECT q.*, u.full_name AS author_name,
                       (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = ? AND qq.source_question_id = q.id) AS in_this_quiz
                  FROM questions q
                  JOIN users u ON u.id = q.teacher_id
                 WHERE q.archived_at IS NULL';
        $params = [$quizId];

        if (!$isAdmin) {
            $sql .= ' AND q.teacher_id = ?';
            $params[] = $teacherId;
        }

        if ($q !== '') {
            $sql .= ' AND q.prompt LIKE ?';
            $params[] = '%' . $q . '%';
        }
        if ($type !== '' && in_array($type, ['single', 'true_false', 'multi', 'short', 'essay'], true)) {
            $sql .= ' AND q.type = ?';
            $params[] = $type;
        }
        $sql .= ' ORDER BY q.id DESC LIMIT 100';

        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
