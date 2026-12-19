<?php
declare(strict_types=1);

/*
 * 공개 API (축하 메시지)
 *   GET  ?limit=20&before=<글 번호>  공개된 글만 최신순으로. before보다 번호가 작은 글만.
 *   POST {name, message, website}    글 저장. 저장하면 바로 공개된다 (website는 도배 방지용 함정 칸)
 */
require __DIR__ . '/db.php';

require_method(['GET', 'POST']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    list_posts($pdo);
}
create_post($pdo);

function list_posts(PDO $pdo): never
{
    $limit = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
    $before = (int) ($_GET['before'] ?? 0);
    if ($before <= 0) {
        $before = 2147483647;
    }

    // 다음 페이지가 있는지 알기 위해 한 개 더 읽는다. 공개된 글만 돌려준다.
    $stmt = $pdo->prepare(
        'SELECT ' . GUESTBOOK_COLUMNS . ' FROM guestbook
         WHERE is_visible = TRUE AND id < :before
         ORDER BY id DESC LIMIT :lim'
    );
    $stmt->bindValue('before', $before, PDO::PARAM_INT);
    $stmt->bindValue('lim', $limit + 1, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $hasMore = count($rows) > $limit;
    $items = array_map('public_item', array_slice($rows, 0, $limit));

    json_response([
        'ok' => true,
        'items' => $items,
        'has_more' => $hasMore,
        'next_before' => $items === [] ? null : $items[count($items) - 1]['id'],
        'max_length' => MAX_MESSAGE_LENGTH,
        'max_name_length' => MAX_NAME_LENGTH,
    ]);
}

function create_post(PDO $pdo): never
{
    $body = read_json_body();

    // 함정 칸이 채워져 있으면 사람이 아니다. 성공한 척 응답하고 저장하지 않는다.
    if (!empty($body['website'])) {
        json_response(['ok' => true, 'item' => null], 200);
    }

    $name = clean_text($body['name'] ?? null);
    $message = clean_text($body['message'] ?? null, true);

    if ($name === null || $name === '' || mb_strlen($name) > MAX_NAME_LENGTH) {
        fail('이름은 1자 이상 ' . MAX_NAME_LENGTH . '자 이하로 적어 주세요.', 422);
    }
    if ($message === null || $message === '' || mb_strlen($message) > MAX_MESSAGE_LENGTH) {
        fail('내용은 1자 이상 ' . MAX_MESSAGE_LENGTH . '자 이하로 적어 주세요.', 422);
    }
    if (looks_like_personal_info($name) || looks_like_personal_info($message)) {
        fail('전화번호, 카드·계좌번호, 이메일 같은 개인정보는 적을 수 없어요. 지우고 다시 남겨 주세요.', 422);
    }

    // 같은 IP는 1분에 하나만.
    $ipHash = client_ip_hash();
    $recent = $pdo->prepare("SELECT 1 FROM guestbook WHERE ip_hash = :ip AND created_at > now() - interval '1 minute' LIMIT 1");
    $recent->execute(['ip' => $ipHash]);
    if ($recent->fetchColumn() !== false) {
        header('Retry-After: 60');
        fail('메시지는 1분에 하나씩 남길 수 있어요. 잠시 뒤에 다시 남겨 주세요.', 429);
    }

    // 저장하면 바로 공개된다. 관리자 화면은 없다 (부적절한 글은 DB에서 직접 숨기거나 지운다).
    $insert = $pdo->prepare(
        'INSERT INTO guestbook (name, message, is_visible, ip_hash) VALUES (:name, :message, TRUE, :ip) RETURNING id'
    );
    $insert->execute(['name' => $name, 'message' => $message, 'ip' => $ipHash]);

    $row = find_guestbook_row($pdo, (int) $insert->fetchColumn());
    json_response(['ok' => true, 'item' => $row === null ? null : public_item($row)], 201);
}
