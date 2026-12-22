<?php

const SESSION_IDLE_SECONDS = 8 * 3600;
const DEVICE_COOKIE = 'aetheris_device';
const DEVICE_COOKIE_SECONDS = 30 * 86400;

function start_session(): void
{
    session_name('aetheris');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => cookie_secure(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $id = $_SESSION['user_id'] ?? null;
    if ($id) {
        $row = one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($row && $row['active'] && (int) $row['session_version'] === ($_SESSION['session_version'] ?? -1)) {
            $user = $row;
        } else {
            unset($_SESSION['user_id'], $_SESSION['session_version']);
        }
    }
    return $user;
}

function log_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['session_version'] = (int) $user['session_version'];
    unset($_SESSION['csrf']);
}

// The token is bound to session_version and the password hash, so changing the password,
// "sign out everywhere" (end_all_sessions) and admin deactivation all invalidate old device cookies.
function device_token(array $user): string
{
    $id = (int) $user['id'];
    return $id . '.' . hash_hmac('sha256', "device:$id:{$user['session_version']}:{$user['password_hash']}", app_secret());
}

function device_cookie_options(int $expires): array
{
    return ['expires' => $expires, 'path' => '/', 'secure' => cookie_secure(), 'httponly' => true, 'samesite' => 'Strict'];
}

function remember_device(array $user): void
{
    setcookie(DEVICE_COOKIE, device_token($user), device_cookie_options(time() + DEVICE_COOKIE_SECONDS));
}

function forget_device(): void
{
    setcookie(DEVICE_COOKIE, '', device_cookie_options(time() - 3600));
}

function is_known_device(?array $user): bool
{
    $cookie = $_COOKIE[DEVICE_COOKIE] ?? null;
    return $user && is_string($cookie) && hash_equals(device_token($user), $cookie);
}

function log_out(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    forget_device();
}

function end_all_sessions(int $userId): void
{
    query('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('index.php?page=login');
    }
    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        audit_denied('forbidden_page', (string) ($_GET['page'] ?? ''));
        redirect('index.php?page=dashboard');
    }
    return $user;
}

function action_user(string ...$roles): array
{
    $user = current_user();
    if (!$user) {
        fail('Please sign in again.', 401);
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        audit_denied('forbidden_action', (string) (input('action') ?? ''));
        fail('You do not have permission for this action.', 403);
    }
    return $user;
}

function course_role(array $user, int $courseId): ?string
{
    return match ($user['role']) {
        'ADMIN' => value('SELECT 1 FROM courses WHERE id = ?', [$courseId]) ? 'admin' : null,
        'LECTURER' => value('SELECT 1 FROM courses WHERE id = ? AND lecturer_id = ?', [$courseId, $user['id']]) ? 'lecturer' : null,
        default => value('SELECT 1 FROM enrollments WHERE course_id = ? AND user_id = ?', [$courseId, $user['id']]) ? 'student' : null,
    };
}

function can_manage(?string $courseRole): bool
{
    return $courseRole === 'lecturer' || $courseRole === 'admin';
}

function consultation_access(int $id, array $user): array
{
    $c = one('SELECT c.*, co.lecturer_id AS course_lecturer FROM consultations c LEFT JOIN courses co ON co.id = c.course_id WHERE c.id = ?', [$id]);
    $side = null;
    if ($c && (int) $c['student_id'] === (int) $user['id']) {
        $side = 'student';
    } elseif ($c && $c['recipient_type'] === 'LECTURER' && (int) $c['recipient_id'] === (int) $user['id']
        && ($c['course_id'] === null || (int) $c['course_lecturer'] === (int) $user['id'])) {
        $side = 'recipient';
    } elseif ($c && $c['recipient_type'] === 'SUPPORT' && $user['role'] === 'ADMIN') {
        $side = 'recipient';
    }
    if (!$side) {
        fail('Request not found.', 404);
    }
    return [$c, $side];
}

function require_course(array $user, int $courseId, bool $manage = false): string
{
    $role = course_role($user, $courseId);
    if (!$role) {
        audit_denied('course_access_denied', "course $courseId");
        fail('Course not found.', 404);
    }
    if ($manage && !can_manage($role)) {
        audit_denied('forbidden_action', "manage course $courseId");
        fail('Only the course lecturer can do this.', 403);
    }
    return $role;
}
