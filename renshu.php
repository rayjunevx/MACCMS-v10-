<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'db.php';

// ===================== DEBUG 开关 =====================
$DEBUG = true;

// ===================== AJAX =====================
if (isset($_GET['ajax'])) {

    header('Content-Type: application/json; charset=utf-8');

    // ===================== TOKEN =====================
    $stmt = $pdo->query("SELECT token FROM tokens LIMIT 1");
    $token = $stmt->fetchColumn();

    if (!$token) {
        echo json_encode(['error' => 'no token']);
        exit;
    }

    // ===================== 自动补 @ =====================
    function fixUsername($username) {
        $username = trim($username);
        if (!$username) return '';
        if ($username[0] !== '@') {
            $username = '@' . $username;
        }
        return $username;
    }

    // ===================== 请求人数 =====================
    function getMembers($token, $username, &$debug) {

        $username = fixUsername($username);
        if (!$username) return 0;

        $url = "https://api.telegram.org/bot{$token}/getChatMembersCount?chat_id={$username}";

        $res = @file_get_contents($url);

        $debug[] = [
            'url' => $url,
            'response' => $res
        ];

        if (!$res) return 0;

        $data = json_decode($res, true);

        if (!is_array($data)) return 0;
        if (empty($data['ok'])) return 0;

        return intval($data['result']);
    }

    // ===================== 单个更新（API获取） =====================
    if (isset($_GET['single_id'])) {

        $id = intval($_GET['single_id']);

        $stmt = $pdo->prepare("SELECT keyword, channel_username, member_count FROM keywords WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $debug = [];
        $count = getMembers($token, $row['channel_username'], $debug);

        if ($count > 0) {

            $pdo->prepare("UPDATE keywords SET member_count=? WHERE id=?")
                ->execute([$count, $id]);

            echo json_encode([
                'success' => 1,
                'old' => $row['member_count'],
                'count' => $count,
                'msg' => "✅ {$row['keyword']} => {$count}",
                'debug' => $debug
            ]);
        } else {

            echo json_encode([
                'success' => 0,
                'msg' => "❌ {$row['keyword']} 获取失败",
                'debug' => $debug
            ]);
        }

        exit;
    }

    // ===================== 🆕 手动修改人数 =====================
    if (isset($_GET['update_count'])) {

        $id = intval($_GET['update_count']);
        $count = intval($_POST['count'] ?? 0);

        $stmt = $pdo->prepare("UPDATE keywords SET member_count=? WHERE id=?");
        $ok = $stmt->execute([$count, $id]);

        echo json_encode([
            'success' => $ok ? 1 : 0,
            'msg' => $ok ? "✅ 手动更新成功" : "❌ 更新失败",
            'count' => $count
        ]);

        exit;
    }

    // ===================== 批量更新 =====================
    $page = max(1, intval($_GET['page'] ?? 1));
    $limit = 10;
    $offset = ($page - 1) * $limit;

    $total = $pdo->query("
        SELECT COUNT(*) FROM keywords
        WHERE channel_username IS NOT NULL
        AND channel_username != ''
    ")->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT id, keyword, channel_username, member_count
        FROM keywords
        WHERE channel_username IS NOT NULL
        AND channel_username != ''
        ORDER BY id DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();

    $logs = [];
    $success = 0;
    $fail = 0;

    foreach ($rows as $r) {

        $debug = [];
        $count = getMembers($token, $r['channel_username'], $debug);

        if ($count > 0) {

            $pdo->prepare("UPDATE keywords SET member_count=? WHERE id=?")
                ->execute([$count, $r['id']]);

            $logs[] = "✅ {$r['keyword']} {$r['member_count']} → {$count}";
            $success++;

        } else {
            $logs[] = "❌ {$r['keyword']} 获取失败";
            $fail++;
        }

        usleep(200000);
    }

    $hasNext = ($offset + $limit) < $total;

    echo json_encode([
        'page' => $page,
        'total' => $total,
        'success' => $success,
        'fail' => $fail,
        'logs' => $logs,
        'next' => $hasNext ? $page + 1 : 0
    ], JSON_UNESCAPED_UNICODE);

    exit;
}
?>

<!-- ===================== UI ===================== -->
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Telegram 同步系统</title>

<style>
body{
    font-family: Arial;
    background:#0f172a;
    color:#fff;
    padding:20px;
}

.card{
    background:#111827;
    padding:15px;
    margin-bottom:15px;
    border-radius:10px;
}

button{
    padding:6px 10px;
    background:#22c55e;
    border:none;
    color:#fff;
    border-radius:6px;
    cursor:pointer;
}

button:hover{background:#16a34a}

.save-btn{
    background:#3b82f6;
}

.save-btn:hover{
    background:#2563eb;
}

table{
    width:100%;
    border-collapse:collapse;
}

td,th{
    padding:8px;
    border-bottom:1px solid #333;
}

/* 人数为0红色 */
.zero{
    background:#3b0d0d;
}

input{
    width:90px;
    padding:4px;
    background:#1f2937;
    color:#fff;
    border:1px solid #333;
    border-radius:5px;
}

#log{
    background:#000;
    height:300px;
    overflow:auto;
    font-family:monospace;
    font-size:12px;
    padding:10px;
}
</style>
</head>

<body>

<h2>🚀 Telegram 同步系统（含手动修改）</h2>

<div class="card">
    <button onclick="start()">开始批量同步</button>
</div>

<div class="card">
<table>
<tr>
    <th>ID</th>
    <th>名称</th>
    <th>用户名</th>
    <th>人数</th>
    <th>操作</th>
</tr>

<?php
$list = $pdo->query("SELECT * FROM keywords ORDER BY id DESC")->fetchAll();

foreach ($list as $r):

$zero = ($r['member_count'] == 0) ? 'zero' : '';
?>
<tr class="<?= $zero ?>">
    <td><?= $r['id'] ?></td>
    <td><?= htmlspecialchars($r['keyword']) ?></td>
    <td>@<?= htmlspecialchars($r['channel_username']) ?></td>

    <td>
        <input id="input_<?= $r['id'] ?>" value="<?= $r['member_count'] ?>">
    </td>

    <td>
        <button onclick="updateOne(<?= $r['id'] ?>)">更新</button>
        <button class="save-btn" onclick="saveCount(<?= $r['id'] ?>)">保存</button>
    </td>
</tr>
<?php endforeach; ?>
</table>
</div>

<div class="card">
<div id="log"></div>
</div>

<script>

function log(t){
    let box = document.getElementById('log');
    box.innerHTML += t + "<br>";
    box.scrollTop = box.scrollHeight;
}

// ================= 单个API更新 =================
async function updateOne(id){
    let res = await fetch("?ajax=1&single_id="+id);
    let data = await res.json();

    log(data.msg);

    if(data.success){
        document.getElementById("input_"+id).value = data.count;
    }
}

// ================= 🆕 手动保存 =================
async function saveCount(id){

    let count = document.getElementById("input_"+id).value;

    let form = new FormData();
    form.append("count", count);

    let res = await fetch("?ajax=1&update_count="+id,{
        method:"POST",
        body:form
    });

    let data = await res.json();

    log(data.msg);

    if(data.success){
        document.getElementById("input_"+id).value = data.count;
    }
}

// ================= 批量 =================
let running = false;

async function run(page){

    let res = await fetch("?ajax=1&page="+page);
    let data = await res.json();

    log("===== 第 "+page+" 页 =====");

    data.logs.forEach(l => log(l));

    if(data.next){
        await new Promise(r=>setTimeout(r,500));
        run(data.next);
    }else{
        log("✅ 完成");
        running = false;
    }
}

function start(){
    if(running) return;
    running = true;
    log("开始...");
    run(1);
}

</script>

</body>
</html>
