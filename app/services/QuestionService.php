<?php
declare(strict_types=1);

/**
 * The teacher's question bank: the MASTER copies. A quiz takes its own copy later (Day 10),
 * so editing a bank question can never change an old quiz or an old grade.
 * Every query enforces ownership (`q.teacher_id = ?`) unless `$isAdmin === true`.
 */
final class QuestionService
{
    public const TYPES = [
        'single'     => 'Single-select',
        'true_false' => 'True / false',
        'multi'      => 'Multi-select',
        'short'      => 'Short answer',
        'essay'      => 'Essay',
    ];
    /** Every type the editor can write. */
    public const EDITABLE = ['single', 'true_false', 'multi', 'short', 'essay'];
    public const MAX_OPTIONS = 6;
    public const MAX_ACCEPTED = 10;
    public const PER_PAGE = 10;

    // ------------------------------------------------------------ list

    /** @return array{0:string,1:array} the WHERE text and its values */
    private static function where(int $teacherId, string $q, string $type, string $tag, bool $archived, bool $isAdmin = false): array
    {
        $w = [$archived ? 'q.archived_at IS NOT NULL' : 'q.archived_at IS NULL'];
        $a = [];
        if (!$isAdmin) {
            $w[] = 'q.teacher_id = ?';
            $a[] = $teacherId;
        }
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if ($isAdmin) {
                $w[] = '(q.prompt LIKE ? OR u.full_name LIKE ?)';
                $a[] = $like;
                $a[] = $like;
            } else {
                $w[] = 'q.prompt LIKE ?';
                $a[] = $like;
            }
        }
        if (isset(self::TYPES[$type])) {
            $w[] = 'q.type = ?';
            $a[] = $type;
        }
        if ($tag !== '') {
            $w[] = 'EXISTS (SELECT 1 FROM question_tags t WHERE t.question_id = q.id AND t.tag = ?)';
            $a[] = $tag;
        }
        return [implode(' AND ', $w), $a];
    }

    public static function count(
        int $teacherId,
        string $q = '',
        string $type = '',
        string $tag = '',
        bool $archived = false,
        bool $isAdmin = false
    ): int {
        [$where, $args] = self::where($teacherId, $q, $type, $tag, $archived, $isAdmin);
        $stmt = db()->prepare('SELECT COUNT(*) FROM questions q JOIN users u ON u.id = q.teacher_id WHERE ' . $where);
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    /** One page of the bank, each row with its author, tags, and "used in N quizzes". */
    public static function list(
        int $teacherId,
        string $q = '',
        string $type = '',
        string $tag = '',
        int $page = 1,
        bool $archived = false,
        bool $isAdmin = false
    ): array {
        [$where, $args] = self::where($teacherId, $q, $type, $tag, $archived, $isAdmin);
        $offset = max(0, ($page - 1) * self::PER_PAGE);
        $stmt = db()->prepare(
            'SELECT q.id, q.teacher_id, q.type, q.prompt, q.points, q.updated_at,
                    u.full_name AS author_name,
                    (SELECT COUNT(DISTINCT qq.quiz_id) FROM quiz_questions qq WHERE qq.source_question_id = q.id) AS used_in,
                    (SELECT GROUP_CONCAT(t.tag ORDER BY t.tag SEPARATOR \',\') FROM question_tags t WHERE t.question_id = q.id) AS tags
               FROM questions q
               JOIN users u ON u.id = q.teacher_id
              WHERE ' . $where . '
              ORDER BY q.updated_at DESC, q.id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** Every tag this teacher (or all teachers when $isAdmin) has used, for the filter list. */
    public static function tagsFor(int $teacherId, bool $isAdmin = false): array
    {
        if ($isAdmin) {
            $stmt = db()->query(
                'SELECT DISTINCT t.tag FROM question_tags t JOIN questions q ON q.id = t.question_id
                  WHERE q.archived_at IS NULL ORDER BY t.tag'
            );
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        $stmt = db()->prepare(
            'SELECT DISTINCT t.tag FROM question_tags t JOIN questions q ON q.id = t.question_id
              WHERE q.teacher_id = ? AND q.archived_at IS NULL ORDER BY t.tag'
        );
        $stmt->execute([$teacherId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // ------------------------------------------------------------ one question

    /** The question with its options and tags, or null if it is not accessible. */
    public static function find(int $id, int $teacherId, bool $isAdmin = false): ?array
    {
        if ($isAdmin) {
            $stmt = db()->prepare(
                'SELECT q.*, u.full_name AS author_name
                   FROM questions q
                   JOIN users u ON u.id = q.teacher_id
                  WHERE q.id = ?'
            );
            $stmt->execute([$id]);
        } else {
            $stmt = db()->prepare(
                'SELECT q.*, u.full_name AS author_name
                   FROM questions q
                   JOIN users u ON u.id = q.teacher_id
                  WHERE q.id = ? AND q.teacher_id = ?'
            );
            $stmt->execute([$id, $teacherId]);
        }
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $o = db()->prepare('SELECT label, is_correct FROM question_options WHERE question_id = ? ORDER BY position');
        $o->execute([$id]);
        $row['options'] = $o->fetchAll();

        $t = db()->prepare('SELECT tag FROM question_tags WHERE question_id = ? ORDER BY tag');
        $t->execute([$id]);
        $row['tags'] = $t->fetchAll(PDO::FETCH_COLUMN);

        $u = db()->prepare('SELECT COUNT(DISTINCT quiz_id) FROM quiz_questions WHERE source_question_id = ?');
        $u->execute([$id]);
        $row['used_in'] = (int) $u->fetchColumn();
        return $row;
    }

    /** "Networking, week 3 ,networking" becomes ['Networking','week 3'] (case kept, repeats dropped). */
    public static function parseTags(string $text): array
    {
        $out = [];
        foreach (explode(',', $text) as $t) {
            $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');
            if ($t !== '' && !isset($out[mb_strtolower($t)])) {
                $out[mb_strtolower($t)] = $t;
            }
        }
        return array_values($out);
    }

    /** Archive hides a bank question; restore brings it back. Quizzes that used it are not affected. */
    public static function setArchived(int $id, int $teacherId, bool $archived, bool $isAdmin = false): void
    {
        if ($isAdmin) {
            db()->prepare('UPDATE questions SET archived_at = ? WHERE id = ?')
                ->execute([$archived ? utc_now() : null, $id]);
            return;
        }
        db()->prepare('UPDATE questions SET archived_at = ? WHERE id = ? AND teacher_id = ?')
            ->execute([$archived ? utc_now() : null, $id, $teacherId]);
    }

    /**
     * Permanently deletes a bank question while detaching `quiz_questions.source_question_id`
     * so frozen copies on existing quizzes and student grades remain completely intact.
     */
    public static function delete(int $id, int $teacherId, bool $isAdmin = false): bool
    {
        if (self::find($id, $teacherId, $isAdmin) === null) {
            return false;
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE quiz_questions SET source_question_id = NULL WHERE source_question_id = ?')
                ->execute([$id]);
            $pdo->prepare('DELETE FROM question_options WHERE question_id = ?')
                ->execute([$id]);
            $pdo->prepare('DELETE FROM question_tags WHERE question_id = ?')
                ->execute([$id]);
            $pdo->prepare('DELETE FROM questions WHERE id = ?')
                ->execute([$id]);
            $pdo->commit();
            return true;
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }

    /**
     * Checks the form values. Returns [fieldId => message]; an empty array means valid.
     * $d keys: type, prompt, points, options (list of [label, correct]), tf (true|false), tags (list)
     */
    public static function validate(array $d): array
    {
        $err = [];
        if (!in_array($d['type'], self::EDITABLE, true)) {
            $err['type'] = 'Choose a question type.';
            return $err;
        }
        if ($d['prompt'] === '') {
            $err['prompt'] = 'Write the question.';
        } elseif (mb_strlen($d['prompt']) > 5000) {
            $err['prompt'] = 'Keep the question under 5,000 characters.';
        }
        if (!is_numeric($d['points']) || (float) $d['points'] < 0.25 || (float) $d['points'] > 100) {
            $err['points'] = 'Points must be between 0.25 and 100.';
        }
        if ($d['type'] === 'true_false') {
            if (!in_array($d['tf'], ['true', 'false'], true)) {
                $err['tf'] = 'Choose whether the statement is true or false.';
            }
        } elseif ($d['type'] === 'short') {
            $acc = $d['accepted'] ?? [];
            if (!$acc) {
                $err['accepted'] = 'Add at least one accepted answer.';
            } elseif (count($acc) > self::MAX_ACCEPTED) {
                $err['accepted'] = 'Use at most ' . self::MAX_ACCEPTED . ' accepted answers.';
            }
            foreach ($acc as $a) {
                if (mb_strlen($a) > 200) {
                    $err['accepted'] = 'Keep each accepted answer under 200 characters.';
                }
            }
        } elseif ($d['type'] === 'essay') {
            if (mb_strlen((string) ($d['rubric'] ?? '')) > 5000) {
                $err['rubric'] = 'Keep the marking rubric under 5,000 characters.';
            }
        } else {
            $filled = array_filter($d['options'], static fn($o) => $o['label'] !== '');
            $correct = array_filter($filled, static fn($o) => $o['correct']);
            if (count($filled) < 2) {
                $err['option_0'] = 'Give at least two answer choices.';
            }
            foreach ($filled as $i => $o) {
                if (mb_strlen($o['label']) > 500) {
                    $err['option_' . $i] = 'Keep each choice under 500 characters.';
                }
            }
            if (!$correct) {
                $err['correct'] = $d['type'] === 'single' ? 'Mark the correct answer.' : 'Mark at least one correct answer.';
            } elseif ($d['type'] === 'single' && count($correct) !== 1) {
                $err['correct'] = 'A single-choice question has exactly one correct answer.';
            }
            if (count(array_unique(array_map(static fn($o) => mb_strtolower($o['label']), $filled))) < count($filled)) {
                $err['option_0'] = 'Two choices are identical. Make each one different.';
            }
        }
        if (count($d['tags']) > 10) {
            $err['tags'] = 'Use at most 10 tags.';
        }
        foreach ($d['tags'] as $t) {
            if (mb_strlen($t) > 40) {
                $err['tags'] = 'Each tag can be up to 40 characters.';
            }
        }
        return $err;
    }

    /** Saves a valid form. $id null creates; otherwise updates (preserving original author when $isAdmin). Returns the id. */
    public static function save(int $teacherId, ?int $id, array $d, bool $isAdmin = false): int
    {
        $pdo = db();
        $rubric = $d['type'] === 'essay' && trim((string) ($d['rubric'] ?? '')) !== '' ? trim((string) $d['rubric']) : null;
        $pdo->beginTransaction();
        try {
            $now = utc_now();
            if ($id === null) {
                $pdo->prepare('INSERT INTO questions (teacher_id, type, prompt, points, rubric, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$teacherId, $d['type'], $d['prompt'], $d['points'], $rubric, $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } else {
                if ($isAdmin) {
                    $u = $pdo->prepare('UPDATE questions SET prompt = ?, points = ?, rubric = ?, updated_at = ? WHERE id = ?');
                    $u->execute([$d['prompt'], $d['points'], $rubric, $now, $id]);
                    if ($u->rowCount() === 0 && self::find($id, $teacherId, true) === null) {
                        throw new RuntimeException('Question not found.');
                    }
                } else {
                    $u = $pdo->prepare('UPDATE questions SET prompt = ?, points = ?, rubric = ?, updated_at = ? WHERE id = ? AND teacher_id = ?');
                    $u->execute([$d['prompt'], $d['points'], $rubric, $now, $id, $teacherId]);
                    if ($u->rowCount() === 0 && self::find($id, $teacherId, false) === null) {
                        throw new RuntimeException('Not your question.');
                    }
                }
                $pdo->prepare('DELETE FROM question_options WHERE question_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM question_tags WHERE question_id = ?')->execute([$id]);
            }

            if ($d['type'] === 'true_false') {
                $opts = [['label' => 'True', 'correct' => $d['tf'] === 'true'], ['label' => 'False', 'correct' => $d['tf'] === 'false']];
            } elseif ($d['type'] === 'short') {
                // Accepted answers are stored as options that are all "correct".
                $opts = array_map(static fn($a) => ['label' => $a, 'correct' => true], $d['accepted']);
            } elseif ($d['type'] === 'essay') {
                $opts = [];
            } else {
                $opts = array_values(array_filter($d['options'], static fn($o) => $o['label'] !== ''));
            }
            $ins = $pdo->prepare('INSERT INTO question_options (question_id, label, is_correct, position) VALUES (?, ?, ?, ?)');
            foreach ($opts as $pos => $o) {
                $ins->execute([$id, $o['label'], $o['correct'] ? 1 : 0, $pos + 1]);
            }
            $tag = $pdo->prepare('INSERT INTO question_tags (question_id, tag) VALUES (?, ?)');
            foreach ($d['tags'] as $t) {
                $tag->execute([$id, $t]);
            }
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
