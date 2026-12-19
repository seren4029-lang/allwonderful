<?php
declare(strict_types=1);

/*
 * 공통 파일: 환경변수 검사, DB 연결, 표 자동 생성, 입력 검사, JSON 응답 도우미.
 * 모든 API 파일이 가장 먼저 불러온다. 브라우저에서 직접 열면 아무것도 보여주지 않는다.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

// 환경변수에만 두는 값. 이 이름들의 값은 코드, 화면, 응답 어디에도 쓰지 않는다.
const ENV_NAMES = [
    'ADMIN_PASSWORD',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASSWORD',
];

const MAX_NAME_LENGTH = 20;
const MAX_MESSAGE_LENGTH = 200;     // DB 열 길이이기도 하다

// 방명록 글을 읽을 때 쓰는 열 목록
const GUESTBOOK_COLUMNS = 'id, name, message, is_visible, EXTRACT(EPOCH FROM created_at)::bigint AS ts';

/* ------------------------------------------------------------------ 응답 */

/** JSON으로 응답하고 끝낸다. */
function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 오류를 JSON으로 응답하고 끝낸다. 자세한 내용은 넣지 않는다. */
function fail(string $message, int $status = 400, array $extra = []): never
{
    json_response(['ok' => false, 'error' => $message] + $extra, $status);
}

/** 허용한 방식(GET, POST 등)이 아니면 405로 끝낸다. */
function require_method(array $allowed): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        fail('허용되지 않는 요청 방식이에요.', 405);
    }
}

/** 요청 본문의 JSON을 배열로 읽는다. 올바르지 않으면 400으로 끝낸다. */
function read_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if ($raw === false || $raw === '' || strlen($raw) > 65536) {
        fail('요청 내용이 올바르지 않아요.', 400);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail('요청 내용이 올바르지 않아요.', 400);
    }
    return $data;
}

/* ------------------------------------------------------------------ 환경변수 */

/** 환경변수 값을 읽는다. 없거나 비어 있으면 null. */
function env_value(string $name): ?string
{
    // 서버 설정에 따라 getenv()가 비는 경우를 위해 $_SERVER, $_ENV도 본다. 모두 환경변수에서 온 값이다.
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? null;
    }
    return (is_string($value) && $value !== '') ? $value : null;
}

/** 비어 있는 환경변수의 이름 목록. 값은 다루지 않는다. */
function missing_env(): array
{
    return array_values(array_filter(ENV_NAMES, static fn(string $n): bool => env_value($n) === null));
}

/** 하나라도 비어 있으면 빠진 이름만 알려주고 멈춘다. */
function require_env(): void
{
    $missing = missing_env();
    if ($missing !== []) {
        fail('필요한 환경변수가 비어 있어요.', 500, ['missing' => $missing]);
    }
}

/* ------------------------------------------------------------------ DB */

/** DB에 연결한다. 한 요청에서 한 번만 연결하고, 첫 연결 때 표를 준비한다. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    require_env();

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        env_value('DB_HOST'),
        env_value('DB_PORT'),
        env_value('DB_NAME')
    );

    try {
        $connection = new PDO($dsn, env_value('DB_USER'), env_value('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        ensure_schema($connection);
    } catch (Throwable $e) {
        // 자세한 원인은 서버 로그에만 남기고, 방문자에게는 일반적인 문장만 보여준다.
        error_log('[allwonderful] DB 오류: ' . get_class($e) . ' ' . $e->getMessage());
        fail('데이터베이스에 연결하지 못했어요.', 500);
    }

    $pdo = $connection;
    return $pdo;
}

/** guestbook, settings 표가 없으면 만든다. 이미 있으면 바로 끝낸다. */
function ensure_schema(PDO $pdo): void
{
    $tablesExist = (int) $pdo->query(
        "SELECT CASE WHEN to_regclass('public.guestbook') IS NOT NULL
                      AND to_regclass('public.settings') IS NOT NULL THEN 1 ELSE 0 END"
    )->fetchColumn();
    if ($tablesExist === 1) {
        return;
    }

    $pdo->beginTransaction();
    // 동시에 여러 요청이 표를 만들려 할 때 서로 부딪치지 않게 한다.
    $pdo->exec('SELECT pg_advisory_xact_lock(26121902)');

    // 새 글은 저장되는 즉시 공개(is_visible = TRUE)된다. 부적절한 글은 관리자가 비공개로 바꾸거나 삭제한다.
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS guestbook (
            id          SERIAL PRIMARY KEY,
            name        VARCHAR(20)  NOT NULL,
            message     VARCHAR(200) NOT NULL,
            is_visible  BOOLEAN      NOT NULL DEFAULT TRUE,
            ip_hash     CHAR(64)     NOT NULL,
            created_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
        );
        CREATE INDEX IF NOT EXISTS guestbook_visible_idx ON guestbook (is_visible, id DESC);
        CREATE INDEX IF NOT EXISTS guestbook_ip_time_idx ON guestbook (ip_hash, created_at DESC);
        CREATE TABLE IF NOT EXISTS settings (
            "key"       VARCHAR(50) PRIMARY KEY,
            "value"     TEXT        NOT NULL,
            updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
        );
        SQL);

    $pdo->commit();
}

/** 설정 하나를 저장한다 (없으면 만들고, 있으면 고친다). 지금은 로그인 잠금 기록에만 쓴다. */
function save_setting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO settings ("key", "value") VALUES (:key, :value)
         ON CONFLICT ("key") DO UPDATE SET "value" = EXCLUDED."value", updated_at = now()'
    );
    $stmt->execute(['key' => $key, 'value' => $value]);
}

/* ------------------------------------------------------------------ 입력 처리 */

/**
 * 사용자가 보낸 글자를 정리한다. 문자열이 아니거나 UTF-8이 아니면 null.
 * 제어 문자를 없애고 앞뒤 공백을 자른다. 여러 줄을 허용하면 줄바꿈은 남긴다.
 */
function clean_text(mixed $value, bool $multiline = false): ?string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        return null;
    }
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    if ($multiline) {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        $value = $value === null ? null : preg_replace("/\n{3,}/", "\n\n", $value);
    } else {
        $value = preg_replace('/\s+/u', ' ', $value);
    }
    return $value === null ? null : trim($value);
}

/**
 * 개인정보로 보이는 글인지 검사한다 (전화·카드·계좌번호, 이메일).
 * 숫자 사이의 공백·하이픈·점을 없앤 뒤 숫자가 연속 11자리 이상이면 true.
 */
function looks_like_personal_info(string $text): bool
{
    $joined = preg_replace('/(?<=\d)[\s\-.·,](?=\d)/u', '', $text) ?? $text;
    if (preg_match('/\d{11,}/', $joined) === 1) {
        return true;
    }
    return preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+/u', $text) === 1;
}

/** 방문자의 IP. 서버 앞에 프록시가 있어 REMOTE_ADDR이 내부 주소일 때만 X-Forwarded-For의 마지막 공인 주소를 쓴다. */
function client_ip(): string
{
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false) {
        return $ip;
    }
    $forwarded = array_reverse(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    foreach ($forwarded as $candidate) {
        $candidate = trim($candidate);
        if (filter_var($candidate, FILTER_VALIDATE_IP, $flags) !== false) {
            return $candidate;
        }
    }
    return $ip !== '' ? $ip : 'unknown';
}

/** IP의 해시. 원래 IP는 저장하지 않는다. 64자리 16진수. */
function client_ip_hash(): string
{
    return hash_hmac('sha256', client_ip(), (string) env_value('DB_PASSWORD'));
}

/* ------------------------------------------------------------------ 방명록 글 모양 */

/** 방문자에게 보여줄 글 모양. ip_hash 같은 내부 값은 넣지 않는다. */
function public_item(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'message' => (string) $row['message'],
        'ts' => (int) $row['ts'],
    ];
}

/** 관리자에게 보여줄 글 모양. */
function admin_item(array $row): array
{
    return public_item($row) + ['is_visible' => (bool) $row['is_visible']];
}

/** 글 하나를 id로 읽는다. 없으면 null. */
function find_guestbook_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT ' . GUESTBOOK_COLUMNS . ' FROM guestbook WHERE id = :id');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}
