<?php
declare(strict_types=1);

/*
 * 관리자 API: 모든 요청은 POST + JSON {action: ...}.
 * login, logout, status 외의 모든 action은 로그인한 세션에서만 동작한다.
 *
 *   login {password}      logout      status
 *   list {limit, before}  set_visible {id, visible}      delete {id}
 */
require __DIR__ . '/db.php';

const SESSION_SECONDS = 7200;       // 2시간 동안 요청이 없으면 로그아웃
const LOGIN_MAX_FAILS = 5;          // 이 횟수만큼 틀리면
const LOGIN_LOCK_SECONDS = 900;     // 15분 동안 로그인을 막는다 (실패 횟수도 15분 안에서만 센다)

require_method(['POST']);

// 다른 사이트의 폼은 이 헤더를 붙일 수 없다. 쿠키 SameSite=Strict와 함께 CSRF를 막는다.
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'allwonderful-admin') {
    fail('올바르지 않은 요청이에요.', 403);
}

$body = read_json_body();
$action = is_string($body['action'] ?? null) ? $body['action'] : '';
$pdo = db();
start_admin_session($action);

switch ($action) {
    case 'login':
        handle_login($pdo, $body);
    case 'logout':
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        json_response(['ok' => true]);
    case 'status':
        json_response(['ok' => true, 'logged_in' => is_admin()]);
}

require_admin();

switch ($action) {
    case 'list':
        handle_list($pdo, $body);
    case 'set_visible':
        handle_set_visible($pdo, $body);
    case 'delete':
        handle_delete($pdo, $body);
    default:
        fail('알 수 없는 요청이에요.', 400);
}

/* ------------------------------------------------------------------ 세션 */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function start_admin_session(string $action): void
{
    // 쿠키도 없고 로그인 시도도 아니면 세션을 만들지 않는다 (아무나 세션 파일을 쌓지 못하게).
    if (!isset($_COOKIE['ow_admin']) && $action !== 'login') {
        $_SESSION = [];
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('ow_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    if (!empty($_SESSION['admin']) && (time() - (int) ($_SESSION['at'] ?? 0)) > SESSION_SECONDS) {
        $_SESSION = [];
    }
    if (!empty($_SESSION['admin'])) {
        $_SESSION['at'] = time();
    }
}

function is_admin(): bool
{
    return !empty($_SESSION['admin']);
}

function require_admin(): void
{
    if (!is_admin()) {
        fail('로그인이 필요해요.', 401);
    }
}

/* ------------------------------------------------------------------ 로그인 */

function login_lock_key(): string
{
    return 'login_lock:' . substr(client_ip_hash(), 0, 16);
}

/** @return array{n:int, first:int, until:int} */
function read_login_state(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT "value" FROM settings WHERE "key" = :key');
    $stmt->execute(['key' => login_lock_key()]);
    $state = json_decode((string) $stmt->fetchColumn(), true);
    return [
        'n' => (int) ($state['n'] ?? 0),
        'first' => (int) ($state['first'] ?? 0),
        'until' => (int) ($state['until'] ?? 0),
    ];
}

/** 로그인하지 못한 요청에는 세션 쿠키를 주지 않는다. */
function drop_session_cookie(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_abort();
    }
    header_remove('Set-Cookie');
}

function handle_login(PDO $pdo, array $body): never
{
    $state = read_login_state($pdo);
    $now = time();
    if ($state['until'] > $now) {
        $minutes = (int) ceil(($state['until'] - $now) / 60);
        header('Retry-After: ' . ($state['until'] - $now));
        drop_session_cookie();
        fail('로그인을 여러 번 틀려서 잠시 막혔어요. 약 ' . $minutes . '분 뒤에 다시 시도해 주세요.', 429);
    }

    $given = is_string($body['password'] ?? null) ? $body['password'] : '';
    // 해시로 바꿔 비교하면 비밀번호의 길이가 응답 시간으로 새지 않는다.
    $same = hash_equals(hash('sha256', (string) env_value('ADMIN_PASSWORD')), hash('sha256', $given));

    if ($same) {
        $pdo->prepare('DELETE FROM settings WHERE "key" = :key')->execute(['key' => login_lock_key()]);
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['at'] = $now;
        json_response(['ok' => true]);
    }

    // 실패: 1초 기다리고, 횟수를 센다.
    sleep(1);
    $n = ($state['first'] > 0 && $now - $state['first'] <= LOGIN_LOCK_SECONDS) ? $state['n'] + 1 : 1;
    $first = $n === 1 ? $now : $state['first'];
    $until = $n >= LOGIN_MAX_FAILS ? $now + LOGIN_LOCK_SECONDS : 0;
    save_setting($pdo, login_lock_key(), json_encode(['n' => $n, 'first' => $first, 'until' => $until]));
    // 오래된 잠금 기록은 치운다.
    $pdo->exec("DELETE FROM settings WHERE \"key\" LIKE 'login_lock:%' AND updated_at < now() - interval '1 day'");

    drop_session_cookie();
    fail('비밀번호가 맞지 않아요.', 401);
}

/* ------------------------------------------------------------------ 글 관리 */

function positive_id(array $body): int
{
    $id = $body['id'] ?? null;
    if (!is_int($id) || $id <= 0) {
        fail('글 번호가 올바르지 않아요.', 400);
    }
    return $id;
}

function handle_list(PDO $pdo, array $body): never
{
    $limit = max(1, min(100, (int) ($body['limit'] ?? 50)));
    $before = (int) ($body['before'] ?? 0);
    if ($before <= 0) {
        $before = 2147483647;
    }

    // 비공개 글을 포함해 모두 읽는다.
    $stmt = $pdo->prepare(
        'SELECT ' . GUESTBOOK_COLUMNS . ' FROM guestbook WHERE id < :before ORDER BY id DESC LIMIT :lim'
    );
    $stmt->bindValue('before', $before, PDO::PARAM_INT);
    $stmt->bindValue('lim', $limit + 1, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $hasMore = count($rows) > $limit;
    $items = array_map('admin_item', array_slice($rows, 0, $limit));

    json_response([
        'ok' => true,
        'items' => $items,
        'has_more' => $hasMore,
        'next_before' => $items === [] ? null : $items[count($items) - 1]['id'],
    ]);
}

function handle_set_visible(PDO $pdo, array $body): never
{
    $id = positive_id($body);
    if (!is_bool($body['visible'] ?? null)) {
        fail('공개 여부가 올바르지 않아요.', 400);
    }
    $stmt = $pdo->prepare('UPDATE guestbook SET is_visible = :visible WHERE id = :id');
    $stmt->bindValue('visible', $body['visible'], PDO::PARAM_BOOL);
    $stmt->bindValue('id', $id, PDO::PARAM_INT);
    $stmt->execute();

    $row = find_guestbook_row($pdo, $id);
    $row === null ? fail('글을 찾을 수 없어요.', 404) : json_response(['ok' => true, 'item' => admin_item($row)]);
}

function handle_delete(PDO $pdo, array $body): never
{
    $stmt = $pdo->prepare('DELETE FROM guestbook WHERE id = :id');
    $stmt->execute(['id' => positive_id($body)]);
    $stmt->rowCount() === 0 ? fail('글을 찾을 수 없어요.', 404) : json_response(['ok' => true]);
}
