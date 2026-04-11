<?php
ini_set('display_errors', 0);
error_reporting(0);

require 'db.php';

// ===================== 人数转K单位函数 =====================
function formatMemberToK($count) {
    $count = intval($count);
    if ($count >= 1000) {
        $kValue = number_format($count / 1000, 1);
        $kValue = rtrim(rtrim($kValue, '0'), '.');
        return $kValue . 'K';
    }
    return $count;
}

// ===================== TOKEN =====================
$stmt = $pdo->query("SELECT token FROM token LIMIT 1");
$token = $stmt->fetchColumn();
if (!$token) exit;

// ===================== INPUT =====================
$raw = file_get_contents("php://input");
$input = json_decode($raw, true);

// ===================== CALLBACK =====================
if (isset($input['callback_query'])) {
    $data = $input['callback_query']['data'];
    $chat_id = $input['callback_query']['message']['chat']['id'];
    $message_id = $input['callback_query']['message']['message_id'];
    $from = $input['callback_query']['from'] ?? [];
    
    if (preg_match('/\/lsj\s+(.*)\s+(\d+)/', $data, $m)) {
        $keyword = trim($m[1]);
        $page = max(1, intval($m[2]));
        $user_real_name = !empty($from['first_name']) ? $from['first_name'] : (trim($from['first_name'] . ' ' . $from['last_name']) ?: ($from['username'] ?? "用户{$from['id']}"));
        handleSearch($chat_id, $keyword, $page, $pdo, $token, $message_id, $user_real_name);
    }
    exit;
}

// ===================== 进群欢迎 =====================
if (isset($input['message']['new_chat_members'])) {

    $chat_id = $input['message']['chat']['id'];
    $chat_title = $input['message']['chat']['title'] ?? 'Unknown Group';
    $members = $input['message']['new_chat_members'];

    foreach ($members as $user) {

        $name = !empty($user['first_name']) 
            ? $user['first_name'] 
            : ($user['username'] ?? "用户{$user['id']}");

        // ===================== 进群日志 =====================
        $log = [
            'time' => date("Y-m-d H:i:s"),
            'type' => 'join_group',
            'chat_id' => $chat_id,
            'chat_title' => $chat_title,
            'user_id' => $user['id'] ?? 0,
            'username' => $user['username'] ?? '',
            'name' => $name
        ];

        file_put_contents(
            __DIR__ . '/log.txt',
            json_encode($log, JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND
        );
        // ===================== 日志结束 =====================

        // ===== 原欢迎逻辑 =====
        $welcome = "🎉 欢迎 <b>{$name}</b> 加入群聊！\n\n"
                 . "🔍 发送 /lsj 关键词 即可搜索资源";

        file_get_contents("https://api.telegram.org/bot{$token}/sendMessage?" . http_build_query([
            'chat_id' => $chat_id,
            'text' => $welcome,
            'parse_mode' => 'HTML'
        ]));
    }

    exit;
}


// ===================== 频道 / 群状态变化（重点新增） =====================
if (isset($input['my_chat_member'])) {

    $chat = $input['my_chat_member']['chat'];
    $from = $input['my_chat_member']['from'];
    $new_status = $input['my_chat_member']['new_chat_member']['status'];

    $chat_id = $chat['id'];
    $chat_title = $chat['title'] ?? '';
    $chat_type = $chat['type']; // channel / group / supergroup

    $user_id = $from['id'] ?? 0;
    $username = $from['username'] ?? '';

    // 只记录“加入/成为管理员”
    if (in_array($new_status, ['member', 'administrator'])) {

        $log = [
            'time' => date("Y-m-d H:i:s"),
            'type' => 'join_' . $chat_type,
            'chat_id' => $chat_id,
            'chat_title' => $chat_title,
            'status' => $new_status,
            'user_id' => $user_id,
            'username' => $username
        ];

        file_put_contents(
            __DIR__ . '/log.txt',
            json_encode($log, JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND
        );
    }

    exit;
}



// ===================== MESSAGE =====================
if (!isset($input['message'])) exit;

$m = $input['message'];
$chat_id = $m['chat']['id'] ?? 0;
$message = trim($m['text'] ?? '');

// ❗ 没有文本直接跳过（防图片/表情触发）
if (empty($message)) exit;

$user_id = $m['from']['id'] ?? 0;
$username = $m['from']['username'] ?? '';
$first_name = $m['from']['first_name'] ?? '';
$last_name = $m['from']['last_name'] ?? '';

// ===================== ✅ 日志（新增，不影响原逻辑） =====================
$log = [
    'time' => date("Y-m-d H:i:s"),
    'user_id' => $user_id,
    'username' => $username,
    'text' => $message,
    'chat_id' => $chat_id
];

file_put_contents(
    __DIR__ . '/log.txt',
    json_encode($log, JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND
);
// ===================== 日志结束 =====================

$user_real_name = !empty($first_name) ? $first_name : (trim($first_name . ' ' . $last_name) ?: ($username ?? "用户{$user_id}"));

// ===================== SEARCH（核心修复） =====================
$page = 1;
$keyword = '';
$chat_type = $m['chat']['type'] ?? 'private';

// ===== 私聊：直接搜索 =====
if ($chat_type == 'private') {

    if (preg_match('/^\/lsj\s+(.*)\s+(\d+)/', $message, $mm)) {
        $keyword = trim($mm[1]);
        $page = max(1, intval($mm[2]));
    } elseif (preg_match('/^\/lsj\s+(.*)/', $message, $mm)) {
        $keyword = trim($mm[1]);
    } else {
        $keyword = $message;
    }

// ===== 群聊：必须 /lsj =====
} else {

    if (preg_match('/^\/lsj\s+(.*)\s+(\d+)/', $message, $mm)) {
        $keyword = trim($mm[1]);
        $page = max(1, intval($mm[2]));
    } elseif (preg_match('/^\/lsj\s+(.*)/', $message, $mm)) {
        $keyword = trim($mm[1]);
    } else {
        exit;
    }
}

// ===== 校验 =====
if (!$keyword) {
    sendMessage($chat_id, "❌ 请输入关键词");
    exit;
}

handleSearch($chat_id, $keyword, $page, $pdo, $token, null, $user_real_name);

// =====================================================
// ================= 核心搜索函数 =========================
// =====================================================
function handleSearch($chat_id, $keyword, $page, $pdo, $token, $message_id = null, $user_real_name = '用户') {
    $limit = 15;
    $offset = ($page - 1) * $limit;

    $ads = $pdo->query("SELECT * FROM ads ORDER BY sort DESC LIMIT 10")->fetchAll();
    $all = $pdo->query("SELECT * FROM keywords")->fetchAll();

    $rows = [];
    foreach ($all as $r) {
        $text = $r['search_text'] ?? '';
        if (!empty($text) && mb_strpos($text, $keyword) !== false) {
            $rows[] = $r;
        }
    }

    usort($rows, function($a, $b) {
        if (($a['is_top'] ?? 0) != ($b['is_top'] ?? 0)) {
            return ($b['is_top'] ?? 0) <=> ($a['is_top'] ?? 0);
        }
        return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
    });

    $total = count($rows);
    $totalPages = max(1, ceil($total / $limit));
    $rows = array_slice($rows, $offset, $limit);

    if (!$rows && !$ads) {
        sendMessage($chat_id, "❌ 没找到内容");
        return;
    }

    $pad = str_repeat(" ", 60);
    $name_line = "<b>{$user_real_name}</b>";
    $keyword_line = $keyword;
    $quote_content = "{$name_line}{$pad}\n{$keyword_line}{$pad}";
    $text = "<blockquote>{$quote_content}</blockquote>\n\n";

    if ($ads) {
        $text .= "🏆 热门推荐\n";
        foreach ($ads as $ad) {
            $text .= "<a href=\"{$ad['url']}\">{$ad['keyword']}</a>\n";
        }
        $text .= "\n";
    }

    $top_icons = ['🥇', '🥈', '🥉', '🏅'];
    $top_count = 0;
    
    foreach ($rows as $i => $r) {
        $title = htmlspecialchars($r['keyword'] ?? '', ENT_QUOTES, 'UTF-8');
        $url = htmlspecialchars($r['url'] ?? '', ENT_QUOTES, 'UTF-8');
        $icon = ($r['category'] == 'group') ? '👥' : '📢';
        $top_icon = '';

        if (!empty($r['is_top'])) {
            $top_icon = $top_icons[$top_count % count($top_icons)] . ' ';
            $top_count++;
        }

        $member = formatMemberToK($r['member_count'] ?? 0);

        $text .= ($offset + $i + 1) . ". {$top_icon}{$icon} <a href=\"{$url}\">{$title}</a> {$member}\n";
    }

    $keyboard = ['inline_keyboard' => []];
    $keyboard['inline_keyboard'][] = [
        ['text'=>'⬅️ 上一页','callback_data'=>"/lsj {$keyword} " . max(1, $page - 1)],
        ['text'=>'➡️ 下一页','callback_data'=>"/lsj {$keyword} " . min($totalPages, $page + 1)]
    ];
    $keyboard['inline_keyboard'][] = [
        ['text'=>'📢 官方公告','url'=>'https://t.me/lsjssu1'],
        ['text'=>'💬 交流群','url'=>'https://t.me/lsjssu'],
        ['text'=>'📩 提交收录','url'=>'https://t.me/lsjssuubot']
    ];

    sendOrEditMessage($chat_id, $text, $keyboard, $message_id);
}

// =====================================================
function sendOrEditMessage($chat_id, $text, $keyboard, $message_id = null) {
    global $token;
    $api = $message_id ? "editMessageText" : "sendMessage";

    $params = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard) $params['reply_markup'] = json_encode($keyboard);
    if ($message_id) $params['message_id'] = $message_id;

    file_get_contents("https://api.telegram.org/bot{$token}/{$api}?" . http_build_query($params));
}

function sendMessage($chat_id, $text) {
    global $token;
    file_get_contents("https://api.telegram.org/bot{$token}/sendMessage?" . http_build_query([
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML'
    ]));
}
