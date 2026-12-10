<?php
declare(strict_types=1);

/**
 * Everything about classes and who is in them. Pages call this; only this runs the SQL.
 *
 * The one habit that keeps teachers out of each other's data: every query that touches a
 * single class goes through findOwned(), which includes "and this class belongs to this teacher"
 * unless the signed-in user is an administrator.
 * A class you do not own simply does not exist as far as you are concerned (the page shows "not found").
 */
final class ClassService
{
    /** No 0, O, 1 or I: they look alike when read aloud or off a projector. */
    public const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const CODE_LENGTH = 6;

    /** "ABC234" shown as "ABC-234". (Typing it with or without the hyphen works: see EnrollmentService.) */
    public static function formatCode(string $code): string
    {
        return strlen($code) === self::CODE_LENGTH ? substr($code, 0, 3) . '-' . substr($code, 3) : $code;
    }

    public static function generateCode(): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, $max)];
        }
        return $code;
    }

    /** The school terms offered in the "School term" list. */
    public static function termOptions(): array
    {
        $y = (int) date('Y');
        $out = [];
        foreach ([$y - 1, $y] as $start) {
            $label = $start . '–' . substr((string) ($start + 1), 2);
            $out[] = $label . ' · First semester';
            $out[] = $label . ' · Second semester';
        }
        return $out;
    }

    // ---------------------------------------------------------------- classes

    /**
     * Creates a class for this teacher with a fresh join code. Returns the new class id.
     * Retries if (very rarely) the random code is already taken.
     */
    public static function create(int $teacherId, string $name, string $courseCode, string $section, string $term): int
    {
        for ($try = 0; $try < 5; $try++) {
            try {
                db()->prepare(
                    'INSERT INTO classes (teacher_id, name, course_code, section, school_year, join_code, code_enabled, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, 1, ?)'
                )->execute([
                    $teacherId, $name, $courseCode !== '' ? $courseCode : null, $section !== '' ? $section : null,
                    $term, self::generateCode(), utc_now(),
                ]);
                return (int) db()->lastInsertId();
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
        throw new RuntimeException('Could not generate a unique join code.');
    }

    /**
     * Updates class metadata (and optionally reassigns the owning teacher when edited by an administrator).
     */
    public static function update(
        int $classId,
        string $name,
        string $courseCode,
        string $section,
        string $term,
        ?int $newTeacherId = null
    ): void {
        if ($newTeacherId !== null && $newTeacherId > 0) {
            db()->prepare(
                'UPDATE classes
                    SET teacher_id = ?, name = ?, course_code = ?, section = ?, school_year = ?
                  WHERE id = ?'
            )->execute([
                $newTeacherId,
                $name,
                $courseCode !== '' ? $courseCode : null,
                $section !== '' ? $section : null,
                $term,
                $classId,
            ]);
            return;
        }

        db()->prepare(
            'UPDATE classes
                SET name = ?, course_code = ?, section = ?, school_year = ?
              WHERE id = ?'
        )->execute([
            $name,
            $courseCode !== '' ? $courseCode : null,
            $section !== '' ? $section : null,
            $term,
            $classId,
        ]);
    }

    /** The teacher's own classes (or all school classes when $isAdmin) with live student counts. */
    public static function listForTeacher(
        int $teacherId,
        string $search = '',
        ?int $limit = null,
        bool $isAdmin = false,
        bool $includeArchived = false
    ): array {
        $where = [];
        $args  = [];

        if (!$isAdmin) {
            $where[] = 'c.teacher_id = ?';
            $args[]  = $teacherId;
        }
        if (!$includeArchived) {
            $where[] = 'c.archived_at IS NULL';
        }
        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            if ($isAdmin) {
                $where[] = '(c.name LIKE ? OR c.course_code LIKE ? OR c.section LIKE ? OR u.full_name LIKE ?)';
                array_push($args, $like, $like, $like, $like);
            } else {
                $where[] = '(c.name LIKE ? OR c.course_code LIKE ? OR c.section LIKE ?)';
                array_push($args, $like, $like, $like);
            }
        }

        $wSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
        $sql = 'SELECT c.*, u.full_name AS owner_name,
                       (SELECT COUNT(*) FROM class_memberships m WHERE m.class_id = c.id AND m.removed_at IS NULL) AS student_count
                  FROM classes c
                  JOIN users u ON u.id = c.teacher_id'
             . $wSql
             . ' ORDER BY c.archived_at IS NOT NULL, c.created_at DESC, c.id DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        $stmt = db()->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** Totals for the "8 classes · 212 students" line. */
    public static function totalsForTeacher(int $teacherId, bool $isAdmin = false): array
    {
        if ($isAdmin) {
            $stmt = db()->query(
                'SELECT COUNT(DISTINCT c.id) AS classes, COUNT(m.id) AS students
                   FROM classes c
                   LEFT JOIN class_memberships m ON m.class_id = c.id AND m.removed_at IS NULL
                  WHERE c.archived_at IS NULL'
            );
            $r = $stmt->fetch();
            return ['classes' => (int) ($r['classes'] ?? 0), 'students' => (int) ($r['students'] ?? 0)];
        }

        $stmt = db()->prepare(
            'SELECT COUNT(DISTINCT c.id) AS classes, COUNT(m.id) AS students
               FROM classes c
               LEFT JOIN class_memberships m ON m.class_id = c.id AND m.removed_at IS NULL
              WHERE c.teacher_id = ? AND c.archived_at IS NULL'
        );
        $stmt->execute([$teacherId]);
        $r = $stmt->fetch();
        return ['classes' => (int) $r['classes'], 'students' => (int) $r['students']];
    }

    /**
     * The one class this person may manage, or null. Teachers only get their own classes;
     * an administrator may open any class. Archived classes can still be opened.
     */
    public static function findOwned(int $classId, array $user): ?array
    {
        $sql = 'SELECT c.*, u.full_name AS owner_name,
                       (SELECT COUNT(*) FROM class_memberships m WHERE m.class_id = c.id AND m.removed_at IS NULL) AS student_count
                  FROM classes c JOIN users u ON u.id = c.teacher_id
                 WHERE c.id = ?';
        $args = [$classId];
        if ($user['role'] !== 'admin') {
            $sql .= ' AND c.teacher_id = ?';
            $args[] = (int) $user['id'];
        }
        $stmt = db()->prepare($sql);
        $stmt->execute($args);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Lists quizzes assigned to a specific class with derived phase and submission counts. */
    public static function quizzesForClass(int $classId): array
    {
        $stmt = db()->prepare(
            "SELECT q.id, q.title, q.status, q.opens_at, q.closes_at, q.published_at, q.updated_at,
                    (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id = q.id) AS questions_count,
                    (SELECT COUNT(*) FROM quiz_attempts a WHERE a.quiz_id = q.id AND a.status IN ('submitted', 'graded')) AS submitted_count
               FROM quizzes q
              WHERE q.class_id = ?
              ORDER BY q.status = 'archived' ASC, q.updated_at DESC, q.id DESC"
        );
        $stmt->execute([$classId]);
        $now = utc_now();
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if ($row['status'] === 'draft') {
                $row['phase'] = 'draft';
            } elseif ($row['status'] === 'archived') {
                $row['phase'] = 'archived';
            } else {
                $row['phase'] = quiz_phase($row['opens_at'], $row['closes_at'], $now);
            }
            $row['window_formatted'] = format_window_manila($row['opens_at'], $row['closes_at']);
            $out[] = $row;
        }
        return $out;
    }

    /** Every class, for the administrator's overview. */
    public static function listAll(): array
    {
        return db()->query(
            'SELECT c.*, u.full_name AS owner_name,
                    (SELECT COUNT(*) FROM class_memberships m WHERE m.class_id = c.id AND m.removed_at IS NULL) AS student_count
               FROM classes c JOIN users u ON u.id = c.teacher_id
              ORDER BY c.archived_at IS NOT NULL, c.created_at DESC'
        )->fetchAll();
    }

    /** Filtered school classes for the administrator's directory. */
    public static function adminList(string $q = '', ?int $limit = 10): array
    {
        $sql = 'SELECT c.*, u.full_name AS owner_name,
                       (SELECT COUNT(*) FROM class_memberships m WHERE m.class_id = c.id AND m.removed_at IS NULL) AS student_count
                  FROM classes c JOIN users u ON u.id = c.teacher_id';
        $args = [];
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $sql .= ' WHERE (c.name LIKE ? OR c.course_code LIKE ? OR c.section LIKE ? OR u.full_name LIKE ?)';
            array_push($args, $like, $like, $like, $like);
        }
        $sql .= ' ORDER BY c.archived_at IS NOT NULL, c.created_at DESC, c.id DESC';
        if ($limit !== null && $limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        $stmt = db()->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** Old code stops working immediately. Students already enrolled keep access. */
    public static function regenerateCode(int $classId): void
    {
        for ($try = 0; $try < 5; $try++) {
            try {
                db()->prepare('UPDATE classes SET join_code = ?, code_enabled = 1 WHERE id = ? AND archived_at IS NULL')
                    ->execute([self::generateCode(), $classId]);
                return;
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
        throw new RuntimeException('Could not generate a unique join code.');
    }

    public static function setCodeEnabled(int $classId, bool $enabled): void
    {
        db()->prepare('UPDATE classes SET code_enabled = ? WHERE id = ? AND archived_at IS NULL')
            ->execute([$enabled ? 1 : 0, $classId]);
    }

    /**
     * Archive: attempts, grades and rosters are kept. Joining closes.
     * Refuses to archive while the class has an open quiz, active in-progress attempts, or ungraded written responses.
     */
    public static function archive(int $classId): void
    {
        $now = utc_now();
        $pdo = db();

        // Sweep any overdue attempts in this class first so expired sittings don't falsely block archiving
        $qStmt = $pdo->prepare("SELECT id, opens_at, closes_at FROM quizzes WHERE class_id = ? AND status = 'published'");
        $qStmt->execute([$classId]);
        $publishedQuizzes = $qStmt->fetchAll();
        foreach ($publishedQuizzes as $pq) {
            AttemptService::finalizeOverdue((int) $pq['id'], null, $now);
            if (quiz_phase($pq['opens_at'], $pq['closes_at'], $now) === 'open') {
                throw new DomainException('Cannot archive this class while a published quiz is currently open.');
            }
        }

        $ipStmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM quiz_attempts a
               JOIN quizzes q ON q.id = a.quiz_id
              WHERE q.class_id = ? AND a.status = 'in_progress'"
        );
        $ipStmt->execute([$classId]);
        if ((int) $ipStmt->fetchColumn() > 0) {
            throw new DomainException('Wait until all active student attempts in this class are finalized before archiving.');
        }

        $pendStmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM responses r
               JOIN quiz_attempts a ON a.id = r.attempt_id
               JOIN quiz_questions qq ON qq.id = r.quiz_question_id
               JOIN quizzes q ON q.id = a.quiz_id
              WHERE q.class_id = ?
                AND a.status IN ('submitted', 'graded')
                AND qq.type IN ('short', 'essay')
                AND r.points_awarded IS NULL
                AND TRIM(COALESCE(r.answer_text, '')) <> ''"
        );
        $pendStmt->execute([$classId]);
        if ((int) $pendStmt->fetchColumn() > 0) {
            throw new DomainException('Finish grading all pending written responses in this class before archiving.');
        }

        $pdo->prepare('UPDATE classes SET archived_at = ?, code_enabled = 0 WHERE id = ? AND archived_at IS NULL')
            ->execute([$now, $classId]);
    }

    /** Restore an archived class back to active status (join code remains off until re-enabled). */
    public static function unarchive(int $classId): void
    {
        db()->prepare('UPDATE classes SET archived_at = NULL WHERE id = ? AND archived_at IS NOT NULL')
            ->execute([$classId]);
    }

    /**
     * Permanently deletes a class if it has no student quiz attempt history.
     * Classes with historical attempts must be archived instead to protect academic records.
     */
    public static function delete(int $classId): void
    {
        $pdo = db();
        $attStmt = $pdo->prepare(
            'SELECT COUNT(*)
               FROM quiz_attempts a
               JOIN quizzes q ON q.id = a.quiz_id
              WHERE q.class_id = ?'
        );
        $attStmt->execute([$classId]);
        if ((int) $attStmt->fetchColumn() > 0) {
            throw new DomainException('This class has student quiz records and cannot be permanently deleted. Archive the class instead.');
        }

        $pdo->beginTransaction();
        try {
            self::deleteInTransaction($pdo, $classId);
            $pdo->commit();
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }

    /** Internal transaction-safe helper used by ClassService::delete() and AccountService::deleteAccount(). */
    public static function deleteInTransaction(PDO $pdo, int $classId): void
    {
        $qStmt = $pdo->prepare('SELECT id FROM quizzes WHERE class_id = ?');
        $qStmt->execute([$classId]);
        $quizIds = array_map('intval', $qStmt->fetchAll(PDO::FETCH_COLUMN));

        if ($quizIds !== []) {
            $inQ = implode(',', array_fill(0, count($quizIds), '?'));
            $pdo->prepare("UPDATE quizzes SET previous_version_id = NULL WHERE previous_version_id IN ($inQ)")
                ->execute($quizIds);
            foreach ($quizIds as $qid) {
                QuizService::deleteInTransaction($pdo, $qid);
            }
        }

        $pdo->prepare('DELETE FROM class_memberships WHERE class_id = ?')->execute([$classId]);
        $pdo->prepare('DELETE FROM classes WHERE id = ?')->execute([$classId]);
    }

    // ---------------------------------------------------------------- roster

    public static function rosterCount(int $classId, string $search = ''): int
    {
        [$where, $args] = self::rosterWhere($classId, $search);
        $stmt = db()->prepare('SELECT COUNT(*) FROM class_memberships m JOIN users u ON u.id = m.student_id WHERE ' . $where);
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    public static function roster(int $classId, string $search = '', int $page = 1, int $perPage = 10): array
    {
        [$where, $args] = self::rosterWhere($classId, $search);
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = db()->prepare(
            'SELECT u.id, u.full_name, u.username, m.joined_at
               FROM class_memberships m JOIN users u ON u.id = m.student_id
              WHERE ' . $where . ' ORDER BY u.full_name, u.id LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** @return array{0:string,1:array} */
    private static function rosterWhere(int $classId, string $search): array
    {
        $where = 'm.class_id = ? AND m.removed_at IS NULL';
        $args = [$classId];
        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ?)';
            array_push($args, $like, $like);
        }
        return [$where, $args];
    }

    /** Returns 'added', 'already', 'closed', or 'not_found'. */
    public static function addByUsername(int $classId, string $username): string
    {
        $class = db()->prepare('SELECT archived_at FROM classes WHERE id = ?');
        $class->execute([$classId]);
        $c = $class->fetch();
        if ($c === false || $c['archived_at'] !== null) {
            return 'closed';
        }
        $stmt = db()->prepare("SELECT id FROM users WHERE username = ? AND role = 'student' AND status = 'active'");
        $stmt->execute([$username]);
        $studentId = $stmt->fetchColumn();
        if ($studentId === false) {
            return 'not_found';
        }
        $ex = db()->prepare('SELECT removed_at FROM class_memberships WHERE class_id = ? AND student_id = ?');
        $ex->execute([$classId, $studentId]);
        $row = $ex->fetch();
        if ($row !== false && $row['removed_at'] === null) {
            return 'already';
        }
        db()->prepare(
            'INSERT INTO class_memberships (class_id, student_id, joined_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE removed_at = NULL, joined_at = VALUES(joined_at)'
        )->execute([$classId, $studentId, utc_now()]);
        return 'added';
    }

    /** Soft remove: the student's earlier attempts and grades are kept; any active sitting is finalized. */
    public static function removeStudent(int $classId, int $studentId): void
    {
        $now = utc_now();
        db()->prepare('UPDATE class_memberships SET removed_at = ? WHERE class_id = ? AND student_id = ? AND removed_at IS NULL')
            ->execute([$now, $classId, $studentId]);
        AttemptService::finalizeInProgressForClassStudent($classId, $studentId, $now);
    }

    /**
     * Gives a student of THIS class a temporary password and forces a change at next sign-in.
     * Also clears any login rate-limit lockout so the temporary password works immediately.
     * Returns the temporary password, or null if that student is not in this class.
     */
    public static function issueTemporaryPassword(int $classId, int $studentId): ?string
    {
        $stmt = db()->prepare(
            "SELECT u.id, u.username FROM class_memberships m JOIN users u ON u.id = m.student_id
              WHERE m.class_id = ? AND m.student_id = ? AND m.removed_at IS NULL AND u.role = 'student'"
        );
        $stmt->execute([$classId, $studentId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $temp = '';
        for ($i = 0; $i < 12; $i++) {
            $temp .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')
            ->execute([password_hash($temp, PASSWORD_DEFAULT), $studentId]);
        RateLimiter::clearFor('login', (string) $row['username']);
        return $temp;
    }

    // ---------------------------------------------------------------- student side

    public static function listForStudent(int $studentId): array
    {
        $stmt = db()->prepare(
            'SELECT c.id, c.name, c.course_code, c.section, c.school_year, u.full_name AS owner_name
               FROM class_memberships m JOIN classes c ON c.id = m.class_id JOIN users u ON u.id = c.teacher_id
              WHERE m.student_id = ? AND m.removed_at IS NULL AND c.archived_at IS NULL
              ORDER BY c.name'
        );
        $stmt->execute([$studentId]);
        return $stmt->fetchAll();
    }

    private static function escapeLike(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }
}
