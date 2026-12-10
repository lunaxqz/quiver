<?php
declare(strict_types=1);

/** Administrator tools for user accounts, credentials, and full account CRUD. */
final class AccountService
{
    public const PAGE_SIZE = 10;
    public const ROLES = ['teacher', 'student', 'admin'];

    /** Make text safe to use inside LIKE '%...%' (so a typed % or _ is just a character). */
    private static function escapeLike(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /** Finds one user account by ID for editing, or null if not found. */
    public static function findById(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $stmt = db()->prepare(
            'SELECT id, username, full_name, role, status, must_change_password, created_at, last_login_at
               FROM users
              WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Active faculty and administrator accounts eligible to own classes. */
    public static function activeTeachersAndAdmins(): array
    {
        $stmt = db()->query(
            "SELECT id, username, full_name, role
               FROM users
              WHERE role IN ('teacher', 'admin') AND status = 'active'
              ORDER BY role = 'teacher' DESC, full_name ASC, username ASC"
        );
        return $stmt->fetchAll();
    }

    /** @return array{rows: array, total: int, page: int, pages: int} */
    public static function search(string $q, string $role, string $status, int $page): array
    {
        $where = [];
        $args  = [];
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = '(full_name LIKE ? OR username LIKE ?)';
            $args[] = $like;
            $args[] = $like;
        }
        if (in_array($role, self::ROLES, true)) {
            $where[] = 'role = ?';
            $args[]  = $role;
        }
        if (in_array($status, ['active', 'disabled'], true)) {
            $where[] = 'status = ?';
            $args[]  = $status;
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $count = db()->prepare("SELECT COUNT(*) FROM users $w");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page  = min(max(1, $page), $pages);

        $stmt = db()->prepare(
            "SELECT id, username, full_name, role, status, must_change_password, last_login_at
               FROM users $w
              ORDER BY created_at DESC, id DESC
              LIMIT ? OFFSET ?"
        );
        $i = 1;
        foreach ($args as $a) {
            $stmt->bindValue($i++, $a);
        }
        $stmt->bindValue($i++, self::PAGE_SIZE, PDO::PARAM_INT);
        $stmt->bindValue($i, ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Creates a user account of any role (`teacher`, `student`, `admin`) with a temporary password
     * they must change at first sign-in. Returns the password so it can be shown ONCE.
     * @throws DuplicateUsernameException
     */
    public static function createAccount(string $fullName, string $username, string $role, ?string $tempPassword): string
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException('Invalid account role.');
        }
        $password = ($tempPassword === null || $tempPassword === '') ? AuthService::randomPassword() : $tempPassword;
        AuthService::createUser($username, $fullName, $password, $role, true);
        return $password;
    }

    /**
     * Creates a teacher with a temporary password they must change at first sign-in.
     * If $tempPassword is null a strong one is generated. Returns the password so it can be shown ONCE.
     * @throws DuplicateUsernameException
     */
    public static function createTeacher(string $fullName, string $username, ?string $tempPassword): string
    {
        return self::createAccount($fullName, $username, 'teacher', $tempPassword);
    }

    /**
     * Updates an existing user account's name, username, role, and status.
     * Returns an error message on failure, or null on success.
     */
    public static function updateAccount(
        int $userId,
        string $fullName,
        string $username,
        string $role,
        string $status,
        int $actingAdminId
    ): ?string {
        $existing = self::findById($userId);
        if ($existing === null) {
            return 'That account was not found.';
        }
        if (!in_array($role, self::ROLES, true)) {
            return 'Choose a valid role.';
        }
        if (!in_array($status, ['active', 'disabled'], true)) {
            return 'Choose a valid account status.';
        }
        if ($userId === $actingAdminId) {
            if ($role !== 'admin') {
                return 'You cannot remove administrator access from your own account.';
            }
            if ($status !== 'active') {
                return 'You cannot deactivate your own account.';
            }
        }

        // Prevent role transitions that would orphan owned classes/questions or mix student attempts with faculty roles
        $currentRole = (string) $existing['role'];
        if ($role !== $currentRole) {
            $pdo = db();
            if ($role === 'student' && in_array($currentRole, ['teacher', 'admin'], true)) {
                $chkClass = $pdo->prepare('SELECT 1 FROM classes WHERE teacher_id = ? LIMIT 1');
                $chkClass->execute([$userId]);
                if ($chkClass->fetchColumn() !== false) {
                    return 'Cannot change role to Student while this account owns classes. Reassign those classes first.';
                }
                $chkBank = $pdo->prepare('SELECT 1 FROM questions WHERE teacher_id = ? LIMIT 1');
                $chkBank->execute([$userId]);
                if ($chkBank->fetchColumn() !== false) {
                    return 'Cannot change role to Student while this account owns Question Bank items.';
                }
            }
            if ($currentRole === 'student' && in_array($role, ['teacher', 'admin'], true)) {
                $chkAtt = $pdo->prepare('SELECT 1 FROM quiz_attempts WHERE student_id = ? LIMIT 1');
                $chkAtt->execute([$userId]);
                if ($chkAtt->fetchColumn() !== false) {
                    return 'Cannot change a student account with quiz attempts into a faculty role. Create a separate teacher/admin account instead.';
                }
                $chkMem = $pdo->prepare('SELECT 1 FROM class_memberships WHERE student_id = ? AND removed_at IS NULL LIMIT 1');
                $chkMem->execute([$userId]);
                if ($chkMem->fetchColumn() !== false) {
                    return 'Remove this student from active class rosters before changing their role, or create a separate account.';
                }
            }
        }

        try {
            db()->prepare(
                'UPDATE users SET full_name = ?, username = ?, role = ?, status = ? WHERE id = ?'
            )->execute([$fullName, $username, $role, $status, $userId]);
            return null;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return 'That username is already taken. Choose another one.';
            }
            throw $e;
        }
    }

    /**
     * Permanently deletes an account ONLY when it has no historical academic or audit records
     * (no owned classes, no student quiz attempts, no grading/attempt audit events).
     * Accounts with history must be deactivated (`status = 'disabled'`) instead.
     * Returns an error message on failure, or null on success.
     */
    public static function deleteAccount(int $userId, int $actingAdminId): ?string
    {
        if ($userId === $actingAdminId) {
            return 'You cannot delete your own account.';
        }
        $target = self::findById($userId);
        if ($target === null) {
            return 'That account was not found.';
        }

        $pdo = db();

        // Guard against wiping academic history or falsifying immutable audit logs
        $checks = [
            ['SELECT 1 FROM classes WHERE teacher_id = ? LIMIT 1', 'This account owns class records. Reassign its classes or deactivate the account instead.'],
            ['SELECT 1 FROM quiz_attempts WHERE student_id = ? LIMIT 1', 'This student has quiz attempt records. Deactivate the account instead to preserve academic history.'],
            ['SELECT 1 FROM grade_events WHERE graded_by = ? LIMIT 1', 'This account has grading audit history and cannot be permanently deleted. Deactivate it instead.'],
            ['SELECT 1 FROM attempt_events WHERE created_by = ? LIMIT 1', 'This account has live proctoring audit history and cannot be permanently deleted. Deactivate it instead.'],
            ['SELECT 1 FROM responses WHERE graded_by = ? LIMIT 1', 'This account has graded student responses and cannot be permanently deleted. Deactivate it instead.'],
            ['SELECT 1 FROM quizzes WHERE created_by = ? LIMIT 1', 'This account authored quiz records and cannot be permanently deleted. Deactivate it instead.'],
        ];
        foreach ($checks as [$sql, $msg]) {
            $chk = $pdo->prepare($sql);
            $chk->execute([$userId]);
            if ($chk->fetchColumn() !== false) {
                return $msg;
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM login_attempts WHERE identifier = ? OR identifier = ?")
                ->execute([(string) $target['username'], 'student:' . $userId]);

            // Detach and delete any unused bank questions authored by this user
            $qStmt = $pdo->prepare('SELECT id FROM questions WHERE teacher_id = ?');
            $qStmt->execute([$userId]);
            $qIds = array_map('intval', $qStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($qIds !== []) {
                $inQ = implode(',', array_fill(0, count($qIds), '?'));
                $pdo->prepare("UPDATE quiz_questions SET source_question_id = NULL WHERE source_question_id IN ($inQ)")
                    ->execute($qIds);
                $pdo->prepare("DELETE FROM question_options WHERE question_id IN ($inQ)")
                    ->execute($qIds);
                $pdo->prepare("DELETE FROM question_tags WHERE question_id IN ($inQ)")
                    ->execute($qIds);
                $pdo->prepare("DELETE FROM questions WHERE id IN ($inQ)")
                    ->execute($qIds);
            }

            // Delete empty class memberships (student has zero quiz attempts)
            $pdo->prepare('DELETE FROM class_memberships WHERE student_id = ?')
                ->execute([$userId]);

            $pdo->prepare('DELETE FROM users WHERE id = ?')
                ->execute([$userId]);

            $pdo->commit();
            return null;
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }

    /** @return array{ok: bool, error?: string, password?: string, name?: string} */
    public static function issueTemporaryPassword(string $username, int $actingAdminId): array
    {
        $stmt = db()->prepare('SELECT id, full_name, username FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $u = $stmt->fetch();
        if ($u === false) {
            return ['ok' => false, 'error' => 'No account has that username.'];
        }
        if ((int) $u['id'] === $actingAdminId) {
            return ['ok' => false, 'error' => 'Use "Change password" for your own account.'];
        }
        $password = AuthService::randomPassword();
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        // If they were locked out by too many wrong tries, the temporary password must work straight away.
        RateLimiter::clearFor('login', (string) $u['username']);
        return ['ok' => true, 'password' => $password, 'name' => (string) $u['full_name']];
    }

    /** Deactivate or reactivate. Returns an error message, or null on success. */
    public static function setStatus(int $userId, string $status, int $actingAdminId): ?string
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            return 'That is not a valid status.';
        }
        if ($userId === $actingAdminId) {
            return 'You cannot deactivate your own account.';
        }
        $stmt = db()->prepare('UPDATE users SET status = ? WHERE id = ?');
        $stmt->execute([$status, $userId]);
        return $stmt->rowCount() === 0 && !self::exists($userId) ? 'That account was not found.' : null;
    }

    private static function exists(int $userId): bool
    {
        $stmt = db()->prepare('SELECT 1 FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }
}
