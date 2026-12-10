<?php
declare(strict_types=1);

require_once __DIR__ . '/status_mark.php';
require_once __DIR__ . '/states.php';

/**
 * Shared page frames for QUIVER (Teacher, Administrator, Student, and Auth).
 */

function _saved_theme(): string
{
    $c = $_COOKIE['quiver_theme'] ?? '';
    return $c === 'dark' ? 'dark' : 'light';
}

function _page_head(string $title, array $extraCss = [], string $bodyClass = ''): void
{
    $t = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    /* Keep timed quiz-taking screens calm with minimal motion */
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (str_ends_with($scriptName, '/student/attempt.php')) {
        $bodyClass = trim($bodyClass . ' calm-focus');
    }

    $theme = _saved_theme();

    echo '<!doctype html><html lang="en" data-theme="' . $theme . '"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . $t . ' · QUIVER</title>'
       . '<script src="/assets/js/theme-boot.js"></script>'
       . '<link rel="stylesheet" href="/assets/css/tokens.css">'
       . '<link rel="stylesheet" href="/assets/css/layout.css">'
       . '<link rel="stylesheet" href="/assets/css/forms.css">'
       . '<link rel="stylesheet" href="/assets/css/tables.css">';
    foreach ($extraCss as $css) {
        echo '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">';
    }
    echo '<script src="/assets/js/ui.js" defer></script>';
    echo '</head><body' . ($bodyClass !== '' ? ' class="' . htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8') . '"' : '') . '>';
}

/** "Sign out" must be a POST with a CSRF ticket (a plain link could be triggered by another site). */
function _signout_form(string $btnClass = 'btn btn--sm'): string
{
    if (!function_exists('csrf_field')) {
        return '<a class="' . htmlspecialchars($btnClass, ENT_QUOTES, 'UTF-8') . '" href="/login.php">Sign in</a>';
    }
    return '<form class="inline-form" method="post" action="/logout.php">' . csrf_field()
         . '<button class="' . htmlspecialchars($btnClass, ENT_QUOTES, 'UTF-8') . '" type="submit">Sign out</button></form>';
}

/** Light / Dark theme toggle button rendered in headers and rails. */
function _theme_toggle_btn(): string
{
    $isDark = _saved_theme() === 'dark';
    $label  = $isDark ? '☀ Light' : '☾ Dark';
    $title  = $isDark ? 'Switch to light theme' : 'Switch to dark theme';
    return '<button class="theme-toggle" type="button" data-theme-toggle aria-pressed="'
         . ($isDark ? 'true' : 'false') . '" title="' . $title . '">' . $label . '</button>';
}

/** A one-time message left by the previous page (e.g. "Password changed."). Printed once, then forgotten. */
function _flash_html(): string
{
    $f = function_exists('flash_get') ? flash_get() : null;
    if ($f === null) {
        return '';
    }
    $cls = ($f['type'] ?? '') === 'error' ? 'alert--error' : 'alert--notice';
    return '<div class="alert ' . $cls . '" role="status">' . htmlspecialchars((string) $f['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
}

function _who(): array
{
    $u = function_exists('current_user') ? current_user() : null;
    return $u ?? ['full_name' => 'Not signed in', 'role' => ''];
}

/** Crisp 16x16 monochrome stroke icons for sidebar navigation. */
function _nav_icon(string $name): string
{
    $svg = match ($name) {
        'overview' => '<rect x="2.5" y="2.5" width="4.5" height="4.5" rx="1"/><rect x="9" y="2.5" width="4.5" height="4.5" rx="1"/><rect x="2.5" y="9" width="4.5" height="4.5" rx="1"/><rect x="9" y="9" width="4.5" height="4.5" rx="1"/>',
        'accounts' => '<circle cx="6" cy="5.2" r="2.4"/><path d="M1.8 13.2c0-2.1 1.9-3.6 4.2-3.6s4.2 1.5 4.2 3.6"/><circle cx="11.4" cy="5.8" r="1.8"/><path d="M11.6 9.8c1.5.2 2.6 1.3 2.6 3"/>',
        'classes'  => '<path d="M2.5 3.5h4.2c1 0 1.3.4 1.3 1.2v8.3c0-.6-.5-1-1.3-1H2.5z"/><path d="M13.5 3.5H9.3c-1 0-1.3.4-1.3 1.2v8.3c0-.6.5-1 1.3-1h4.2z"/>',
        'bank'     => '<path d="M8 2.2 2.2 5.2 8 8.2l5.8-3z"/><path d="M2.2 8.2 8 11.2l5.8-3"/><path d="M2.2 11.1 8 14.1l5.8-3"/>',
        'quizzes'  => '<rect x="3" y="2.2" width="10" height="11.6" rx="1.4"/><path d="M5.6 5.8h4.8M5.6 8.5h4.8M5.6 11.2h2.8"/>',
        'grading'  => '<path d="M3 3.2h10a1 1 0 0 1 1 1v6.4a1 1 0 0 1-1 1H6.5L3 14v-2.4H3a1 1 0 0 1-1-1V4.2a1 1 0 0 1 1-1z"/><path d="m6 7.4 1.5 1.5 3-3"/>',
        'reports'  => '<path d="M3.5 13V8.2M8 13V4.2M12.5 13V6.4"/>',
        default    => '<circle cx="8" cy="8" r="3"/>',
    };
    return '<svg class="t-nav__icon" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $svg . '</svg>';
}

/**
 * Teacher & Administrator workspace frame with flush architectural sidebar.
 */
function teacher_start(string $title, string $active = '', string $role = 'teacher', array $extraCss = [], string $subtitle = '', string $action = ''): void
{
    _page_head($title, $extraCss);
    $who = _who();
    $actualRole = (($who['role'] ?? '') === 'admin') ? 'admin' : $role;
    $roleLabel = match ($actualRole) {
        'admin'   => 'Administrator workspace',
        'teacher' => 'Teacher workspace',
        default   => ucfirst((string) ($who['role'] ?? '')),
    };

    $gradingBadge = 0;
    if (in_array($actualRole, ['teacher', 'admin'], true) && isset($who['id']) && (int) $who['id'] > 0 && class_exists('GradingService')) {
        try {
            $gradingBadge = GradingService::pendingCountForTeacher((int) $who['id'], $actualRole === 'admin');
        } catch (Throwable) {
            $gradingBadge = 0;
        }
    }

    echo '<div class="t-shell"><aside class="t-rail">'
       . '<div class="t-rail__top">'
       . '<a class="brand-lockup" href="/"><span>QUIVER</span></a>'
       . _theme_toggle_btn()
       . '</div>';

    if ($actualRole === 'admin') {
        $navLinks = [
            'overview' => ['Overview',      '/teacher/index.php'],
            'accounts' => ['Accounts',      '/admin/index.php'],
            'classes'  => ['Classes',       '/admin/classes.php'],
            'bank'     => ['Question bank', '/teacher/bank.php'],
            'quizzes'  => ['Quizzes',       '/teacher/quizzes.php'],
            'grading'  => ['Grading',       '/teacher/grading.php'],
            'reports'  => ['Reports',       '/teacher/reports.php'],
        ];
        $navAria = 'Administrator navigation';
    } else {
        $navLinks = [
            'overview' => ['Overview',      '/teacher/index.php'],
            'classes'  => ['Classes',       '/teacher/classes.php'],
            'bank'     => ['Question bank', '/teacher/bank.php'],
            'quizzes'  => ['Quizzes',       '/teacher/quizzes.php'],
            'grading'  => ['Grading',       '/teacher/grading.php'],
            'reports'  => ['Reports',       '/teacher/reports.php'],
        ];
        $navAria = 'Teacher navigation';
    }

    echo '<nav class="t-nav" aria-label="' . $navAria . '">';
    foreach ($navLinks as $key => [$label, $href]) {
        $cur = $key === $active ? ' aria-current="page"' : '';
        $badgeHtml = ($key === 'grading' && $gradingBadge > 0)
            ? ' <span class="t-nav__badge" id="nav-grading-badge">' . $gradingBadge . '</span>'
            : ($key === 'grading' ? ' <span class="t-nav__badge" id="nav-grading-badge" hidden>0</span>' : '');
        echo '<a href="' . $href . '"' . $cur . '>'
           . _nav_icon($key)
           . '<span class="t-nav__label">' . $label . '</span>'
           . $badgeHtml . '</a>';
    }
    echo '</nav>';

    echo '<div class="t-user">'
       . '<strong class="t-user__name">' . htmlspecialchars((string) $who['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>'
       . '<span class="t-user__meta">' . htmlspecialchars($roleLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>'
       . '<div class="t-user__actions">'
       . '<a class="t-user__link" href="/change_password.php">Password</a>'
       . '<span class="t-user__sep" aria-hidden="true">·</span>'
       . _signout_form('t-user__link')
       . '</div></div></aside>'
       . '<main class="t-main"><div class="t-content">'
       . '<div class="page-head' . ($subtitle !== '' || $action !== '' ? ' page-head--clean' : '') . '"><div><h1>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1>'
       . ($subtitle !== '' ? '<p class="page-head__sub">' . $subtitle . '</p>' : '') . '</div>' . $action . '</div>'
       . _flash_html();
}

function teacher_end(): void
{
    echo '</div></main></div></body></html>';
}

/**
 * Student frame with flush structural topbar, clear home navigation, and theme toggle.
 */
function student_start(string $title, string $context = '', bool $ownHead = false, array $extraCss = []): void
{
    _page_head($title, $extraCss);
    $who = _who();
    $displayName = (string) $who['full_name'];
    if ($context !== '') {
        $displayName .= ' · ' . $context;
    }

    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $onAttempt  = str_ends_with($scriptName, '/student/attempt.php');
    $onHome     = str_ends_with($scriptName, '/student/index.php');

    echo '<header class="s-header"><div class="s-header__inner">'
       . '<div class="s-header__left">'
       . '<a class="brand-lockup" href="/student/index.php"><span>QUIVER</span></a>';
    if (!$onAttempt) {
        echo '<nav class="s-nav" aria-label="Student navigation"><a class="s-nav__link"' . ($onHome ? ' aria-current="page"' : '') . ' href="/student/index.php">Classes &amp; quizzes</a></nav>';
    }
    echo '</div>'
       . '<div class="s-header__right">'
       . _theme_toggle_btn()
       . '<span class="s-who"><span class="s-who__name">' . htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span></span>';
    if (!$onAttempt) {
        echo '<a class="t-user__link" href="/change_password.php">Password</a>'
           . _signout_form('btn btn--sm btn--quiet');
    }
    echo '</div></div></header><main class="s-main">';

    if (!$ownHead) {
        echo '<div class="page-head"><h1>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1></div>';
    }
    echo _flash_html();
}

function student_end(): void
{
    echo '</main></body></html>';
}
