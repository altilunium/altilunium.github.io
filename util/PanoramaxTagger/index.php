<?php
declare(strict_types=1);
session_start();

/**
 * Flat-file persistence in ./data/
 */

// ============================================================================
// CONFIGURATION (Set via environment variables or edit directly)
// ============================================================================
define('OSM_CLIENT_ID', getenv('OSM_CLIENT_ID') ?: 'nyehehe');
define('OSM_CLIENT_SECRET', getenv('OSM_CLIENT_SECRET') ?: 'nyehehe');
define('OSM_AUTH_URL', 'https://www.openstreetmap.org/oauth2/authorize');
define('OSM_TOKEN_URL', 'https://www.openstreetmap.org/oauth2/token');
define('OSM_USER_API', 'https://api.openstreetmap.org/api/0.6/user/details.json');
define('PANORAMAX_API', 'https://api.panoramax.xyz/api');
define('DATA_DIR', __DIR__ . '/data');

// Hardcoded callback URL
define('OSM_REDIRECT_URI', 'https://cyllchuesnconii.rf.gd/ptg/index.php?action=oauth_callback');

// ============================================================================
// FLAT-FILE STORAGE INITIALIZATION & HELPERS
// ============================================================================
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0775, true);
}

$ANNOTATIONS_FILE = DATA_DIR . '/annotations.jsonl';
$USERS_FILE = DATA_DIR . '/users.json';

if (!file_exists($ANNOTATIONS_FILE)) {
    file_put_contents($ANNOTATIONS_FILE, '');
}
if (!file_exists($USERS_FILE)) {
    file_put_contents($USERS_FILE, json_encode(new stdClass(), JSON_PRETTY_PRINT));
}

function read_users(): array {
    global $USERS_FILE;
    $raw = @file_get_contents($USERS_FILE);
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

function write_users(array $users): void {
    global $USERS_FILE;
    $fp = fopen($USERS_FILE, 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        ftruncate($fp, 0);
        fwrite($fp, json_encode($users, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function read_annotations(): array {
    global $ANNOTATIONS_FILE;
    $lines = @file($ANNOTATIONS_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) return [];
    $items = [];
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $items[] = $decoded;
        }
    }
    return $items;
}

function append_annotation(array $record): void {
    global $ANNOTATIONS_FILE;
    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    file_put_contents($ANNOTATIONS_FILE, $line, FILE_APPEND | LOCK_EX);
}

function current_user(): ?array {
    return $_SESSION['osm_user'] ?? null;
}

function json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function http_request(string $url, string $method = 'GET', ?array $postFields = null, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    $headers[] = 'User-Agent: PanoraScrollCatalog/1.0 (https://panoramax.xyz)';
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($postFields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        }
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'error' => $err];
}

// ============================================================================
// OAUTH 2.0 FLOW (OPENSTREETMAP)
// ============================================================================
$action = $_GET['action'] ?? '';

if ($action === 'login') {
    if (OSM_CLIENT_ID === 'YOUR_OSM_OAUTH2_CLIENT_ID') {
        die('Configure OSM_CLIENT_ID and OSM_CLIENT_SECRET at the top of index.php first.');
    }
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $state;
    $params = http_build_query([
        'client_id' => OSM_CLIENT_ID,
        'redirect_uri' => OSM_REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'read_prefs',
        'state' => $state,
    ]);
    header('Location: ' . OSM_AUTH_URL . '?' . $params);
    exit;
}

if ($action === 'logout') {
    unset($_SESSION['osm_user']);
    header('Location: ' . strtok(OSM_REDIRECT_URI, '?'));
    exit;
}

if (isset($_GET['code'], $_GET['state'])) {
    if (!hash_equals($_SESSION['oauth_state'] ?? '', (string)$_GET['state'])) {
        die('Invalid OAuth state.');
    }
    unset($_SESSION['oauth_state']);

    $tokenRes = http_request(OSM_TOKEN_URL, 'POST', [
        'grant_type' => 'authorization_code',
        'code' => (string)$_GET['code'],
        'redirect_uri' => OSM_REDIRECT_URI,
        'client_id' => OSM_CLIENT_ID,
        'client_secret' => OSM_CLIENT_SECRET,
    ]);

    $tokenData = json_decode((string)$tokenRes['body'], true);
    $accessToken = $tokenData['access_token'] ?? null;
    if (!$accessToken) {
        die('Failed to obtain OSM access token: ' . htmlspecialchars((string)$tokenRes['body']));
    }

    $userRes = http_request(OSM_USER_API, 'GET', null, [
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json',
    ]);
    $userJson = json_decode((string)$userRes['body'], true);
    $u = $userJson['user'] ?? null;
    if (!$u || !isset($u['id'], $u['display_name'])) {
        die('Failed to fetch OSM user details.');
    }

    $userObj = [
        'id' => (int)$u['id'],
        'username' => (string)$u['display_name'],
        'avatar' => $u['img']['href'] ?? '',
    ];
    $_SESSION['osm_user'] = $userObj;

    $users = read_users();
    $uname = $userObj['username'];
    if (!isset($users[$uname])) {
        $users[$uname] = [
            'id' => $userObj['id'],
            'username' => $uname,
            'avatar' => $userObj['avatar'],
            'joined_at' => gmdate('c'),
            'folders' => ['Favorites', 'Road Signs', 'Infrastructure', 'Interesting Places'],
            'seen_ids' => [],
        ];
    } else {
        $users[$uname]['avatar'] = $userObj['avatar'];
    }
    write_users($users);

    header('Location: ' . strtok(OSM_REDIRECT_URI, '?'));
    exit;
}

// ============================================================================
// INTERNAL JSON API ENDPOINTS
// ============================================================================
if ($action === 'api_annotations') {
    $annotations = read_annotations();
    $byPhoto = [];
    foreach ($annotations as $ann) {
        $pid = $ann['photo_id'] ?? '';
        if ($pid !== '') {
            $byPhoto[$pid][] = $ann;
        }
    }
    json_response(['ok' => true, 'by_photo' => $byPhoto]);
}

if ($action === 'api_annotate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = current_user();
    if (!$user) {
        json_response(['ok' => false, 'error' => 'Authentication required (Login with OpenStreetMap).'], 401);
    }

    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        json_response(['ok' => false, 'error' => 'Invalid JSON payload.'], 400);
    }

    $photoId = trim((string)($payload['photo_id'] ?? ''));
    if ($photoId === '') {
        json_response(['ok' => false, 'error' => 'Missing photo_id.'], 400);
    }

    $comment = trim((string)($payload['comment'] ?? ''));
    $folder = trim((string)($payload['folder'] ?? ''));
    $tags = $payload['tags'] ?? [];
    if (!is_array($tags)) $tags = [];

    $cleanTags = [];
    foreach ($tags as $t) {
        $qid = strtoupper(trim((string)($t['qid'] ?? '')));
        $label = trim((string)($t['label'] ?? $qid));
        $desc = trim((string)($t['description'] ?? ''));
        if (preg_match('/^Q\d+$/', $qid)) {
            $cleanTags[] = [
                'qid' => $qid,
                'label' => $label !== '' ? $label : $qid,
                'description' => $desc,
            ];
        }
    }

    if ($comment === '' && $folder === '' && empty($cleanTags)) {
        json_response(['ok' => false, 'error' => 'Provide at least a comment, Wikidata tag, or folder.'], 400);
    }

    $record = [
        'entry_id' => bin2hex(random_bytes(8)),
        'created_at' => gmdate('c'),
        'username' => $user['username'],
        'user_id' => $user['id'],
        'photo_id' => $photoId,
        'thumb_url' => (string)($payload['thumb_url'] ?? ''),
        'hd_url' => (string)($payload['hd_url'] ?? ''),
        'viewer_url' => (string)($payload['viewer_url'] ?? ('https://api.panoramax.xyz/#focus=pic&pic=' . rawurlencode($photoId))),
        'lat' => (float)($payload['lat'] ?? 0),
        'lon' => (float)($payload['lon'] ?? 0),
        'uploader' => (string)($payload['uploader'] ?? ''),
        'instance' => (string)($payload['instance'] ?? ''),
        'photo_datetime' => (string)($payload['photo_datetime'] ?? ''),
        'comment' => $comment,
        'folder' => $folder,
        'tags' => $cleanTags,
    ];

    append_annotation($record);

    if ($folder !== '') {
        $users = read_users();
        $uname = $user['username'];
        if (!isset($users[$uname])) {
            $users[$uname] = ['id' => $user['id'], 'username' => $uname, 'folders' => [], 'seen_ids' => []];
        }
        if (!in_array($folder, $users[$uname]['folders'] ?? [], true)) {
            $users[$uname]['folders'][] = $folder;
            write_users($users);
        }
    }

    json_response(['ok' => true, 'record' => $record]);
}

if ($action === 'api_sync_seen' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = current_user();
    if (!$user) {
        json_response(['ok' => true, 'synced' => false]);
    }
    $payload = json_decode((string)file_get_contents('php://input'), true);
    $ids = $payload['seen_ids'] ?? [];
    if (!is_array($ids)) $ids = [];

    $users = read_users();
    $uname = $user['username'];
    if (!isset($users[$uname])) {
        $users[$uname] = ['id' => $user['id'], 'username' => $uname, 'folders' => ['Favorites'], 'seen_ids' => []];
    }
    $merged = array_values(array_unique(array_merge($users[$uname]['seen_ids'] ?? [], array_filter($ids, 'is_string'))));
    if (count($merged) > 20000) {
        $merged = array_slice($merged, -20000);
    }
    $users[$uname]['seen_ids'] = $merged;
    write_users($users);

    json_response(['ok' => true, 'synced' => true, 'total_seen' => count($merged)]);
}

// ============================================================================
// SERVER-SIDE DATA PREPARATION FOR VIEWS (FEED, TIMELINE, TAGS, PROFILE)
// ============================================================================
$view = $_GET['view'] ?? 'feed';
$profileUser = trim((string)($_GET['u'] ?? ''));
$filterTag = strtoupper(trim((string)($_GET['tag'] ?? '')));

if ($profileUser !== '') {
    $view = 'profile';
} elseif ($filterTag !== '' && $view !== 'feed') {
    $view = 'tags';
}

$allAnnotations = read_annotations();
$allAnnotationsRev = array_reverse($allAnnotations);
$allUsers = read_users();
$me = current_user();
$myFolders = ($me && isset($allUsers[$me['username']]['folders']))
    ? $allUsers[$me['username']]['folders']
    : ['Favorites', 'Road Signs', 'Infrastructure', 'Interesting Places'];
$myServerSeen = ($me && isset($allUsers[$me['username']]['seen_ids']))
    ? $allUsers[$me['username']]['seen_ids']
    : [];

$tagStats = [];
foreach ($allAnnotationsRev as $ann) {
    foreach ($ann['tags'] ?? [] as $t) {
        $qid = $t['qid'];
        if (!isset($tagStats[$qid])) {
            $tagStats[$qid] = [
                'qid' => $qid,
                'label' => $t['label'] ?: $qid,
                'description' => $t['description'] ?? '',
                'count' => 0,
                'photos' => [],
            ];
        }
        $tagStats[$qid]['count']++;
        $tagStats[$qid]['photos'][] = $ann;
    }
}
uasort($tagStats, fn($a, $b) => $b['count'] <=> $a['count']);

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PanoramaxTagger</title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<link rel="icon" href="https://altilunium.github.io/LocationPad/altilunium.png">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<style>
:root {
  --bg: #0d1117;
  --surface: #161b22;
  --surface-2: #1f2630;
  --border: #30363d;
  --text: #e6edf3;
  --muted: #8b949e;
  --accent: #3fb950;
  --accent-2: #58a6ff;
  --tag-bg: #1f3a5f;
  --tag-border: #388bfd;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: var(--bg);
  color: var(--text);
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  font-size: 13px;
  line-height: 1.4;
}
a { color: var(--accent-2); text-decoration: none; }
a:hover { text-decoration: underline; }

header {
  position: sticky;
  top: 0;
  z-index: 500;
  background: rgba(13, 17, 23, 0.94);
  backdrop-filter: blur(8px);
  border-bottom: 1px solid var(--border);
  padding: 6px 12px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.brand {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 700;
  font-size: 14px;
}
.brand span.sub {
  font-weight: 400;
  color: var(--muted);
  font-size: 12px;
}
nav {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-wrap: wrap;
}
nav a, .btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 9px;
  border-radius: 5px;
  border: 1px solid var(--border);
  background: var(--surface);
  color: var(--text);
  font-size: 12px;
  cursor: pointer;
  text-decoration: none;
}
nav a.active {
  background: var(--accent-2);
  color: #0d1117;
  border-color: var(--accent-2);
  font-weight: 600;
}
.btn-primary {
  background: var(--accent);
  color: #0d1117;
  border-color: var(--accent);
  font-weight: 600;
}
.btn-sm { padding: 2px 7px; font-size: 11px; }
.btn:hover { filter: brightness(1.12); text-decoration: none; }

.stats-bar {
  background: var(--surface);
  border-bottom: 1px solid var(--border);
  padding: 5px 12px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 12px;
  color: var(--muted);
}
.stats-bar strong { color: var(--text); }
.pill {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 999px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  font-size: 11px;
  color: var(--text);
}
.tag-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 7px;
  border-radius: 4px;
  background: var(--tag-bg);
  border: 1px solid var(--tag-border);
  color: #cce5ff;
  font-size: 11px;
  margin: 2px 3px 2px 0;
}
.tag-pill small { opacity: 0.75; font-family: monospace; }

main {
  max-width: 780px;
  margin: 0 auto;
  padding: 10px 10px 60px;
}

.card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 8px;
  margin-bottom: 12px;
  overflow: hidden;
}
.card-head {
  padding: 7px 10px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  border-bottom: 1px solid var(--border);
  font-size: 12px;
}
.card-meta-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.card-media-grid {
  display: grid;
  grid-template-columns: 1fr 185px;
  background: #05070a;
  border-bottom: 1px solid var(--border);
}
@media (max-width: 560px) {
  .card-media-grid {
    grid-template-columns: 1fr 135px;
  }
}
.card-img-wrap {
  position: relative;
  display: flex;
  justify-content: center;
  align-items: center;
  min-height: 170px;
  max-height: 290px;
  overflow: hidden;
  background: #080b10;
}
.card-img-wrap img {
  width: 100%;
  height: 100%;
  max-height: 290px;
  object-fit: cover;
  display: block;
}
.minimap-wrap {
  position: relative;
  border-left: 1px solid var(--border);
  background: #0d131a;
  min-height: 170px;
}
.minimap-box {
  width: 100%;
  height: 100%;
  min-height: 170px;
  z-index: 1;
}
.leaflet-control-attribution {
  display: none !important;
}

.img-badges {
  position: absolute;
  top: 6px;
  left: 6px;
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
  z-index: 10;
}
.badge-dark {
  background: rgba(13, 17, 23, 0.82);
  border: 1px solid rgba(255,255,255,0.16);
  color: #fff;
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 11px;
}
.card-body {
  padding: 8px 10px;
}
.card-desc {
  margin: 0 0 6px;
  color: var(--text);
}
.card-links {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  padding-top: 6px;
  border-top: 1px solid var(--border);
  font-size: 12px;
}
.ann-list {
  margin-top: 6px;
  padding: 6px 8px;
  background: var(--surface-2);
  border-radius: 5px;
  border: 1px solid var(--border);
  font-size: 12px;
}
.ann-item {
  padding: 4px 0;
  border-bottom: 1px dashed var(--border);
}
.ann-item:last-child { border-bottom: none; }

dialog {
  background: var(--surface);
  color: var(--text);
  border: 1px solid var(--border);
  border-radius: 8px;
  width: min(500px, 95vw);
  padding: 14px;
}
dialog::backdrop {
  background: rgba(0, 0, 0, 0.72);
}
.field { margin-bottom: 10px; }
.field label {
  display: block;
  font-weight: 600;
  margin-bottom: 3px;
  font-size: 12px;
}
input[type="text"], textarea, select {
  width: 100%;
  background: var(--bg);
  color: var(--text);
  border: 1px solid var(--border);
  border-radius: 5px;
  padding: 6px 8px;
  font-size: 12px;
  font-family: inherit;
}
.wd-results {
  max-height: 150px;
  overflow-y: auto;
  border: 1px solid var(--border);
  border-radius: 5px;
  margin-top: 4px;
  background: var(--bg);
  display: none;
}
.wd-option {
  padding: 5px 8px;
  cursor: pointer;
  border-bottom: 1px solid var(--border);
}
.wd-option:hover { background: var(--surface-2); }
.selected-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 5px;
}

table {
  width: 100%;
  border-collapse: collapse;
  background: var(--surface);
  border: 1px solid var(--border);
  font-size: 12px;
}
th, td {
  padding: 7px 9px;
  border-bottom: 1px solid var(--border);
  text-align: left;
}
th { background: var(--surface-2); }
.folder-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin-bottom: 10px;
}
.empty-box {
  text-align: center;
  padding: 28px 16px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 8px;
  color: var(--muted);
}
</style>
</head>
<body>

<header>
  <div class="brand">
    <a href="?view=feed" style="color:var(--text);text-decoration:none;">PanoramaxTagger</a>
    <span class="sub">Discover, explore, and collect interesting Panoramax photos.</span>
  </div>
  <nav>
    <a href="?view=feed" class="<?= $view === 'feed' ? 'active' : '' ?>">Feed</a>
    <a href="?view=timeline" class="<?= $view === 'timeline' ? 'active' : '' ?>">Global Timeline (<?= count($allAnnotations) ?>)</a>
    <a href="?view=tags" class="<?= $view === 'tags' ? 'active' : '' ?>">Tag Statistics (<?= count($tagStats) ?>)</a>
    <?php if ($me): ?>
      <a href="?u=<?= urlencode($me['username']) ?>" class="<?= ($view === 'profile' && $profileUser === $me['username']) ? 'active' : '' ?>">
        @<?= h($me['username']) ?>
      </a>
      <a href="?action=logout" class="btn-sm" title="Logout">Logout</a>
    <?php else: ?>
      <a href="?action=login" class="btn-primary">Login with OpenStreetMap</a>
    <?php endif; ?>
  </nav>
</header>

<?php if ($view === 'feed'): ?>
<div class="stats-bar" id="statsBar">
  <div>
    Slice: <strong id="statWindow">0h – 24h</strong> &middot;
    Unseen in batch: <strong id="statBatch">0</strong> &middot;
    Seen total: <strong id="statSeen">0</strong>
  </div>
  <div style="display:flex;gap:5px;align-items:center;">
    <button class="btn btn-sm" id="btnExpandWindow">+24h Older Slice</button>
    <button class="btn btn-sm" id="btnResetSeen" title="Clear local seen history">Reset Seen</button>
  </div>
</div>

<main>
  <div id="feedContainer"></div>
  <div id="feedStatus" class="empty-box">Loading fresh street views from api.panoramax.xyz...</div>
</main>

<?php elseif ($view === 'timeline'): ?>
<main>
  <h3 style="margin:6px 0 10px;">Global Cataloging & Tagging Timeline</h3>
  <?php if (empty($allAnnotationsRev)): ?>
    <div class="empty-box">No photos have been cataloged or tagged yet. Be the first from the <a href="?view=feed">Feed</a>!</div>
  <?php else: ?>
    <?php foreach ($allAnnotationsRev as $ann): ?>
      <div class="card">
        <div class="card-head">
          <div class="card-meta-left">
            <a href="?u=<?= urlencode($ann['username']) ?>"><strong>@<?= h($ann['username']) ?></strong></a>
            <span style="color:var(--muted);">cataloged a photo</span>
            <?php if (!empty($ann['folder'])): ?>
              <span class="pill">📁 <?= h($ann['folder']) ?></span>
            <?php endif; ?>
          </div>
          <span style="color:var(--muted);"><?= h($ann['created_at']) ?></span>
        </div>
        <div class="card-media-grid">
          <div class="card-img-wrap">
            <?php if (!empty($ann['thumb_url'])): ?>
              <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener" style="width:100%;height:100%;display:block;">
                <img src="<?= h($ann['thumb_url']) ?>" loading="lazy" alt="Preview">
              </a>
            <?php endif; ?>
          </div>
          <div class="minimap-wrap">
            <div class="minimap-box static-minimap" data-lat="<?= (float)$ann['lat'] ?>" data-lon="<?= (float)$ann['lon'] ?>"></div>
          </div>
        </div>
        <div class="card-body">
          <?php if (!empty($ann['comment'])): ?>
            <p class="card-desc"><?= nl2br(h($ann['comment'])) ?></p>
          <?php endif; ?>
          <?php if (!empty($ann['tags'])): ?>
            <div style="margin-bottom:6px;">
              <?php foreach ($ann['tags'] as $t): ?>
                <a class="tag-pill" href="?view=tags&tag=<?= urlencode($t['qid']) ?>">
                  <?= h($t['label']) ?> <small>(<?= h($t['qid']) ?>)</small>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <div class="card-links">
            <span style="color:var(--muted);">Photo by <strong><?= h($ann['uploader'] ?: 'Unknown') ?></strong></span>
            <div style="display:flex;gap:8px;">
              <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener">Open in Panoramax ↗</a>
              <?php if (!empty($ann['hd_url'])): ?>
                <a href="<?= h($ann['hd_url']) ?>" target="_blank" rel="noopener">HD ↗</a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</main>

<?php elseif ($view === 'tags'): ?>
<main>
  <h3 style="margin:6px 0 10px;">
    Wikidata Tag Statistics
    <?php if ($filterTag !== ''): ?>
      — Filtered by <span class="tag-pill"><?= h($tagStats[$filterTag]['label'] ?? $filterTag) ?> <small>(<?= h($filterTag) ?>)</small></span>
      <a href="?view=tags" class="btn btn-sm" style="margin-left:6px;">Show All Tags</a>
    <?php endif; ?>
  </h3>

  <?php if ($filterTag !== ''): ?>
    <?php $matched = $tagStats[$filterTag]['photos'] ?? []; ?>
    <?php if (empty($matched)): ?>
      <div class="empty-box">No photos tagged with <?= h($filterTag) ?> yet.</div>
    <?php else: ?>
      <p style="color:var(--muted);margin-top:0;">
        Showing <?= count($matched) ?> catalog entry(s) tagged with
        <a href="https://www.wikidata.org/wiki/<?= urlencode($filterTag) ?>" target="_blank" rel="noopener"><?= h($filterTag) ?> ↗</a>
      </p>
      <?php foreach ($matched as $ann): ?>
        <div class="card">
          <div class="card-head">
            <div>
              Tagged by <a href="?u=<?= urlencode($ann['username']) ?>"><strong>@<?= h($ann['username']) ?></strong></a>
              <?php if (!empty($ann['folder'])): ?>
                &middot; <span class="pill">📁 <?= h($ann['folder']) ?></span>
              <?php endif; ?>
            </div>
            <span style="color:var(--muted);"><?= h($ann['created_at']) ?></span>
          </div>
          <div class="card-media-grid">
            <div class="card-img-wrap">
              <?php if (!empty($ann['thumb_url'])): ?>
                <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener" style="width:100%;height:100%;display:block;">
                  <img src="<?= h($ann['thumb_url']) ?>" loading="lazy" alt="Tagged Street View">
                </a>
              <?php endif; ?>
            </div>
            <div class="minimap-wrap">
              <div class="minimap-box static-minimap" data-lat="<?= (float)$ann['lat'] ?>" data-lon="<?= (float)$ann['lon'] ?>"></div>
            </div>
          </div>
          <div class="card-body">
            <?php if (!empty($ann['comment'])): ?>
              <p class="card-desc"><?= nl2br(h($ann['comment'])) ?></p>
            <?php endif; ?>
            <div>
              <?php foreach ($ann['tags'] as $t): ?>
                <a class="tag-pill" href="?view=tags&tag=<?= urlencode($t['qid']) ?>">
                  <?= h($t['label']) ?> <small>(<?= h($t['qid']) ?>)</small>
                </a>
              <?php endforeach; ?>
            </div>
            <div class="card-links" style="margin-top:6px;">
              <span style="color:var(--muted);">By <?= h($ann['uploader'] ?: 'Unknown') ?></span>
              <div style="display:flex;gap:8px;">
                <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener">Open in Panoramax ↗</a>
                <?php if (!empty($ann['hd_url'])): ?>
                  <a href="<?= h($ann['hd_url']) ?>" target="_blank" rel="noopener">HD ↗</a>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php else: ?>
    <?php if (empty($tagStats)): ?>
      <div class="empty-box">No Wikidata tags recorded yet.</div>
    <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Wikidata Item</th>
            <th>Description</th>
            <th>Photos Tagged</th>
            <th>Browse</th>
          </tr>
        </thead>
        <tbody>
          <?php $rank = 1; foreach ($tagStats as $st): ?>
            <tr>
              <td><?= $rank++ ?></td>
              <td>
                <a href="?view=tags&tag=<?= urlencode($st['qid']) ?>"><strong><?= h($st['label']) ?></strong></a>
                <a href="https://www.wikidata.org/wiki/<?= urlencode($st['qid']) ?>" target="_blank" rel="noopener" style="color:var(--muted);font-family:monospace;margin-left:4px;">(<?= h($st['qid']) ?> ↗)</a>
              </td>
              <td style="color:var(--muted);"><?= h($st['description']) ?></td>
              <td><strong><?= (int)$st['count'] ?></strong></td>
              <td><a class="btn btn-sm" href="?view=tags&tag=<?= urlencode($st['qid']) ?>">View Photos</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  <?php endif; ?>
</main>

<?php elseif ($view === 'profile'): ?>
<?php
  $targetUser = $profileUser;
  $userMeta = $allUsers[$targetUser] ?? null;
  $userAnns = array_values(array_filter($allAnnotationsRev, fn($a) => ($a['username'] ?? '') === $targetUser));
  $selectedFolder = trim((string)($_GET['folder'] ?? ''));
  $foldersMap = [];
  foreach ($userAnns as $ua) {
      if (!empty($ua['folder'])) {
          $foldersMap[$ua['folder']] = ($foldersMap[$ua['folder']] ?? 0) + 1;
      }
  }
  if ($selectedFolder !== '') {
      $userAnns = array_values(array_filter($userAnns, fn($a) => ($a['folder'] ?? '') === $selectedFolder));
  }
?>
<main>
  <div class="card" style="padding:10px 12px;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
      <div>
        <h3 style="margin:0;">@<?= h($targetUser) ?></h3>
        <div style="color:var(--muted);font-size:12px;">
          OpenStreetMap Contributor &middot;
          <a href="https://www.openstreetmap.org/user/<?= urlencode($targetUser) ?>" target="_blank" rel="noopener">OSM Profile ↗</a>
          <?php if ($userMeta && !empty($userMeta['seen_ids'])): ?>
            &middot; Seen photos synced: <strong><?= count($userMeta['seen_ids']) ?></strong>
          <?php endif; ?>
        </div>
      </div>
      <div>
        <span class="pill">Contributions: <strong><?= count($userAnns) ?></strong></span>
      </div>
    </div>
  </div>

  <?php if (!empty($foldersMap)): ?>
    <div class="folder-tabs">
      <a href="?u=<?= urlencode($targetUser) ?>" class="btn btn-sm <?= $selectedFolder === '' ? 'btn-primary' : '' ?>">All Folders</a>
      <?php foreach ($foldersMap as $fName => $fCount): ?>
        <a href="?u=<?= urlencode($targetUser) ?>&folder=<?= urlencode($fName) ?>"
           class="btn btn-sm <?= $selectedFolder === $fName ? 'btn-primary' : '' ?>">
          📁 <?= h($fName) ?> (<?= $fCount ?>)
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if (empty($userAnns)): ?>
    <div class="empty-box">No public cataloging contributions found for @<?= h($targetUser) ?>.</div>
  <?php else: ?>
    <?php foreach ($userAnns as $ann): ?>
      <div class="card">
        <div class="card-head">
          <div>
            <?php if (!empty($ann['folder'])): ?>
              <span class="pill">📁 <?= h($ann['folder']) ?></span>
            <?php endif; ?>
            <span style="color:var(--muted);margin-left:4px;"><?= h($ann['created_at']) ?></span>
          </div>
          <div style="display:flex;gap:8px;">
            <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener">Panoramax Photo ↗</a>
            <?php if (!empty($ann['hd_url'])): ?>
              <a href="<?= h($ann['hd_url']) ?>" target="_blank" rel="noopener">HD ↗</a>
            <?php endif; ?>
          </div>
        </div>
        <div class="card-media-grid">
          <div class="card-img-wrap">
            <?php if (!empty($ann['thumb_url'])): ?>
              <a href="<?= h($ann['viewer_url']) ?>" target="_blank" rel="noopener" style="width:100%;height:100%;display:block;">
                <img src="<?= h($ann['thumb_url']) ?>" loading="lazy" alt="Contribution">
              </a>
            <?php endif; ?>
          </div>
          <div class="minimap-wrap">
            <div class="minimap-box static-minimap" data-lat="<?= (float)$ann['lat'] ?>" data-lon="<?= (float)$ann['lon'] ?>"></div>
          </div>
        </div>
        <div class="card-body">
          <?php if (!empty($ann['comment'])): ?>
            <p class="card-desc"><?= nl2br(h($ann['comment'])) ?></p>
          <?php endif; ?>
          <?php if (!empty($ann['tags'])): ?>
            <div>
              <?php foreach ($ann['tags'] as $t): ?>
                <a class="tag-pill" href="?view=tags&tag=<?= urlencode($t['qid']) ?>">
                  <?= h($t['label']) ?> <small>(<?= h($t['qid']) ?>)</small>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</main>
<?php endif; ?>

<dialog id="catalogModal">
  <form method="dialog" id="catalogForm">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
      <strong>Catalog & Tag Photo</strong>
      <button type="button" class="btn btn-sm" id="closeModalBtn">✕</button>
    </div>

    <div id="modalPreviewMeta" style="font-size:11px;color:var(--muted);margin-bottom:8px;"></div>

    <div class="field">
      <label for="wdSearchInput">Wikidata Item Tag (Search by name or QID)</label>
      <input type="text" id="wdSearchInput" placeholder="e.g. traffic sign, roundabout, mosque, Q12345..." autocomplete="off">
      <div class="wd-results" id="wdResults"></div>
      <div class="selected-tags" id="selectedTags"></div>
    </div>

    <div class="field">
      <label for="folderSelect">Personal Folder</label>
      <div style="display:flex;gap:5px;">
        <select id="folderSelect">
          <option value="">-- No folder --</option>
          <?php foreach ($myFolders as $f): ?>
            <option value="<?= h($f) ?>"><?= h($f) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" id="newFolderInput" placeholder="Or new folder name...">
      </div>
    </div>

    <div class="field">
      <label for="commentInput">Personal Comment / Observation</label>
      <textarea id="commentInput" rows="3" placeholder="Notes about this location, road condition, signage, etc."></textarea>
    </div>

    <div style="display:flex;justify-content:flex-end;gap:6px;">
      <button type="button" class="btn" id="cancelModalBtn">Cancel</button>
      <button type="submit" class="btn btn-primary" id="saveCatalogBtn">Save Contribution</button>
    </div>
  </form>
</dialog>

<script>
const IS_LOGGED_IN = <?= $me ? 'true' : 'false' ?>;
const CURRENT_USER = <?= json_encode($me['username'] ?? null) ?>;
const SERVER_SEEN = <?= json_encode($myServerSeen) ?>;
const PANORAMAX_SEARCH_API = 'https://api.panoramax.xyz/api/search';

// ============================================================================
// COUNTRY-LEVEL MINIMAP RENDERER (Zero Geocoding API Calls, Zoom 4)
// ============================================================================
const COUNTRY_ZOOM = 4;

function initCountryMinimap(el, lat, lon) {
  if (!el || el.dataset.mapInit === '1') return;
  el.dataset.mapInit = '1';
  if (typeof L === 'undefined') return;

  const map = L.map(el, {
    center: [lat, lon],
    zoom: COUNTRY_ZOOM,
    zoomControl: false,
    attributionControl: false,
    dragging: true,
    scrollWheelZoom: false,
    doubleClickZoom: true,
    boxZoom: false,
    keyboard: false
  });

  L.tileLayer(
    'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}',
    {
      maxZoom: 16,
      attribution: 'Tiles © Esri'
    }
  ).addTo(map);

  L.circleMarker([lat, lon], {
    radius: 6,
    color: '#ffffff',
    weight: 2,
    fillColor: '#3fb950',
    fillOpacity: 1
  }).addTo(map);
}

document.querySelectorAll('.static-minimap').forEach(el => {
  const lat = parseFloat(el.dataset.lat || '0');
  const lon = parseFloat(el.dataset.lon || '0');
  initCountryMinimap(el, lat, lon);
});

// ============================================================================
// SEEN TRACKING (LocalStorage + Server Sync)
// ============================================================================
const SEEN_KEY = 'panorascroll_seen_ids_v1';
let seenSet = new Set(JSON.parse(localStorage.getItem(SEEN_KEY) || '[]'));
if (Array.isArray(SERVER_SEEN)) {
  SERVER_SEEN.forEach(id => seenSet.add(id));
}

function saveSeenLocal() {
  const arr = Array.from(seenSet);
  localStorage.setItem(SEEN_KEY, JSON.stringify(arr.slice(-25000)));
  updateStatsUI();
}

let syncTimer = null;
function queueServerSync() {
  if (!IS_LOGGED_IN) return;
  clearTimeout(syncTimer);
  syncTimer = setTimeout(() => {
    fetch('?action=api_sync_seen', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ seen_ids: Array.from(seenSet).slice(-5000) })
    }).catch(() => {});
  }, 2500);
}

// ============================================================================
// INFINITE DOOMSCROLL FEED (DIRECT META-CATALOG FETCH LIKE PANOSCROLL)
// ============================================================================
let prevHours = 0;
let currentHours = 24;
let unseenQueue = [];
let annotationsByPhoto = {};
let renderedCount = 0;
let isFetching = false;
let windowExhausted = false;
let activeItemForModal = null;
let selectedWdTags = [];

const feedContainer = document.getElementById('feedContainer');
const feedStatus = document.getElementById('feedStatus');

function updateStatsUI() {
  const wEl = document.getElementById('statWindow');
  const bEl = document.getElementById('statBatch');
  const sEl = document.getElementById('statSeen');
  if (wEl) wEl.textContent = `${prevHours}h – ${currentHours}h`;
  if (bEl) bEl.textContent = String(unseenQueue.length);
  if (sEl) sEl.textContent = String(seenSet.size);
}

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function formatTimeAgo(iso) {
  if (!iso) return 'Unknown time';
  const d = new Date(iso);
  if (isNaN(d.getTime())) return iso;
  const diffSec = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
  if (diffSec < 60) return `${diffSec}s ago`;
  if (diffSec < 3600) return `${Math.floor(diffSec / 60)}m ago`;
  if (diffSec < 86400) return `${Math.floor(diffSec / 3600)}h ago`;
  return `${Math.floor(diffSec / 86400)}d ago (${d.toISOString().slice(0, 10)})`;
}

function shuffleArray(arr) {
  const copy = arr.slice();
  for (let i = copy.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [copy[i], copy[j]] = [copy[j], copy[i]];
  }
  return copy;
}

async function refreshAnnotationsMap() {
  try {
    const res = await fetch('?action=api_annotations');
    const data = await res.json();
    if (data && data.ok && data.by_photo) {
      annotationsByPhoto = data.by_photo;
    }
  } catch (_) {}
}

function normalizeFeature(f) {
  const id = String(f?.id ?? '');
  if (!id) return null;

  const props = f.properties || {};
  const assets = f.assets || {};
  const coords = f.geometry?.coordinates || [0, 0];

  let instanceHost = 'api.panoramax.xyz';
  let instanceOrigin = 'https://api.panoramax.xyz';
  if (Array.isArray(f.links)) {
    for (const lnk of f.links) {
      if (lnk?.rel === 'self' && lnk?.href) {
        try {
          const parsed = new URL(lnk.href);
          instanceHost = parsed.host;
          instanceOrigin = parsed.origin;
          break;
        } catch (_) {}
      }
    }
  }

  let uploader = 'Unknown';
  if (Array.isArray(props.providers) && props.providers.length > 0) {
    const names = [...new Set(props.providers.map(p => p?.name).filter(Boolean))];
    if (names.length > 0) {
      uploader = names.join(', ');
    }
  } else if (props['geovisio:producer']) {
    uploader = String(props['geovisio:producer']);
  }

  const viewerUrl = `${instanceOrigin}/#focus=pic&pic=${encodeURIComponent(id)}`;
  const hdUrl = assets.hd?.href || `${instanceOrigin}/api/pictures/${encodeURIComponent(id)}/hd.jpg`;
  const sdUrl = assets.sd?.href || assets.visual?.href || `${instanceOrigin}/api/pictures/${encodeURIComponent(id)}/sd.jpg`;
  const thumbUrl = assets.thumb?.href || `${instanceOrigin}/api/pictures/${encodeURIComponent(id)}/thumb.jpg`;
  const seqUrl = f.collection
    ? `${instanceOrigin}/#focus=seq&seq=${encodeURIComponent(String(f.collection))}`
    : viewerUrl;

  const fov = props['pers:interior_orientation']?.field_of_view ?? 0;
  const is360 = fov >= 350 || props['geovisio:image_type'] === 'equirectangular';

  return {
    id,
    collection: f.collection || '',
    lon: coords[0] ?? 0,
    lat: coords[1] ?? 0,
    datetime: props.datetime || props.created || '',
    uploader,
    instance: instanceHost,
    description: props.description || props.title || '',
    azimuth: props['view:azimuth'] ?? null,
    is_360: is360,
    viewer_url: viewerUrl,
    hd_url: hdUrl,
    sd_url: sdUrl,
    thumb_url: thumbUrl,
    sequence_url: seqUrl,
    annotations: annotationsByPhoto[id] || [],
  };
}

function expandOlderSlice() {
  prevHours = currentHours;
  currentHours += 24;
  windowExhausted = false;
  updateStatsUI();
  fetchMorePhotos(true);
}

async function fetchMorePhotos(force = false) {
  if (!feedContainer) return;
  if (isFetching) return;
  if (windowExhausted && !force) return;

  isFetching = true;
  windowExhausted = false;
  feedStatus.style.display = 'block';
  feedStatus.innerHTML = `Fetching street views from federated catalog for slice <strong>${prevHours}h – ${currentHours}h</strong> ago...`;

  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), 16000);

  try {
    await refreshAnnotationsMap();

    const nowMs = Date.now();
    const sinceIso = new Date(nowMs - (currentHours * 3600 * 1000)).toISOString();
    const untilIso = prevHours > 0
      ? new Date(nowMs - (prevHours * 3600 * 1000)).toISOString()
      : new Date(nowMs).toISOString();

    const searchUrl = `${PANORAMAX_SEARCH_API}?limit=200&datetime=${encodeURIComponent(`${sinceIso}/${untilIso}`)}`;
    const res = await fetch(searchUrl, {
      signal: controller.signal,
      headers: { 'Accept': 'application/geo+json, application/json' }
    });

    if (!res.ok) {
      feedStatus.innerHTML = `Failed to fetch (HTTP ${res.status}). <button class="btn btn-sm" id="retryFetchBtn">Try again</button>`;
      document.getElementById('retryFetchBtn')?.addEventListener('click', () => fetchMorePhotos(true));
      return;
    }

    const data = await res.json();
    const rawFeatures = Array.isArray(data?.features) ? data.features : [];
    const normalized = rawFeatures.map(normalizeFeature).filter(Boolean);
    const freshUnseen = shuffleArray(normalized.filter(item => !seenSet.has(item.id)));

    if (freshUnseen.length === 0) {
      windowExhausted = true;
      updateStatsUI();
      feedStatus.innerHTML = `No unseen photos in slice <strong>${prevHours}h – ${currentHours}h</strong> (${normalized.length} checked, ${seenSet.size} seen total). ` +
        `<button class="btn btn-sm btn-primary" id="expandFromEmptyBtn">Expand +24h Older Slice</button> ` +
        `<button class="btn btn-sm" id="resetFromEmptyBtn">Reset Seen</button>`;
      document.getElementById('expandFromEmptyBtn')?.addEventListener('click', expandOlderSlice);
      document.getElementById('resetFromEmptyBtn')?.addEventListener('click', resetSeenHistory);
      return;
    }

    unseenQueue.push(...freshUnseen);
    updateStatsUI();
    renderNextBatch(5);
  } catch (err) {
    const reason = err?.name === 'AbortError' ? 'Request timed out' : (err?.message || 'Network error');
    feedStatus.innerHTML = `${escapeHtml(reason)} while fetching Panoramax feed. <button class="btn btn-sm" id="retryErrBtn">Try again</button>`;
    document.getElementById('retryErrBtn')?.addEventListener('click', () => fetchMorePhotos(true));
  } finally {
    clearTimeout(timeoutId);
    isFetching = false;
  }
}

function renderAnnotationsHtml(annotations) {
  if (!annotations || annotations.length === 0) return '';
  return `<div class="ann-list">` + annotations.map(a => {
    const tagsHtml = (a.tags || []).map(t =>
      `<a class="tag-pill" href="?view=tags&tag=${encodeURIComponent(t.qid)}">${escapeHtml(t.label)} <small>(${escapeHtml(t.qid)})</small></a>`
    ).join('');
    const folderHtml = a.folder ? `<span class="pill">📁 ${escapeHtml(a.folder)}</span> ` : '';
    const commentHtml = a.comment ? `<span>${escapeHtml(a.comment)}</span>` : '';
    return `<div class="ann-item">
      <a href="?u=${encodeURIComponent(a.username)}"><strong>@${escapeHtml(a.username)}</strong></a>:
      ${folderHtml}${commentHtml}
      <div style="margin-top:2px;">${tagsHtml}</div>
    </div>`;
  }).join('') + `</div>`;
}

function renderNextBatch(count = 5) {
  if (!feedContainer) return;
  const slice = unseenQueue.splice(0, count);
  slice.forEach(item => {
    renderedCount++;
    const card = document.createElement('article');
    card.className = 'card';
    card.dataset.photoId = item.id;

    const latNum = Number(item.lat);
    const lonNum = Number(item.lon);
    const latStr = latNum.toFixed(4);
    const lonStr = lonNum.toFixed(4);
    const osmMapUrl = `https://www.openstreetmap.org/?mlat=${latStr}&mlon=${lonStr}#map=18/${latStr}/${lonStr}`;
    const headingBadge = item.azimuth !== null && item.azimuth !== undefined
      ? `<span class="badge-dark">🧭 ${Math.round(item.azimuth)}°</span>` : '';
    const panoBadge = item.is_360 ? `<span class="badge-dark">360°</span>` : '';

    const fastImgUrl = item.thumb_url || item.sd_url;

    card.innerHTML = `
      <div class="card-head">
        <div class="card-meta-left">
          <strong>${escapeHtml(item.uploader)}</strong>
          <a href="${osmMapUrl}" target="_blank" rel="noopener" title="Open exact coordinates on OpenStreetMap">${latStr}, ${lonStr}</a>
        </div>
        <span style="color:var(--muted);" title="${escapeHtml(item.datetime)}">${formatTimeAgo(item.datetime)}</span>
      </div>
      <div class="card-media-grid">
        <div class="card-img-wrap">
          <div class="img-badges">
            ${panoBadge}
            ${headingBadge}
          </div>
          <a href="${escapeHtml(item.viewer_url)}" target="_blank" rel="noopener" style="display:block;width:100%;height:100%;">
            <img src="${escapeHtml(fastImgUrl)}" loading="lazy" decoding="async" alt="Street view thumbnail ${escapeHtml(item.id)}">
          </a>
        </div>
        <div class="minimap-wrap">
          <div class="minimap-box" id="minimap-${escapeHtml(item.id)}"></div>
        </div>
      </div>
      <div class="card-body">
        ${item.description ? `<p class="card-desc">${escapeHtml(item.description)}</p>` : ''}
        <div id="ann-box-${escapeHtml(item.id)}">${renderAnnotationsHtml(item.annotations)}</div>
        <div class="card-links">
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="${escapeHtml(item.viewer_url)}" target="_blank" rel="noopener"><strong>Open Photo ↗</strong></a>
            <a href="${escapeHtml(item.hd_url)}" target="_blank" rel="noopener">HD Image ↗</a>
            <a href="${escapeHtml(item.sequence_url)}" target="_blank" rel="noopener">Sequence ↗</a>
          </div>
          <div>
            <button type="button" class="btn btn-sm btn-catalog">
              ${IS_LOGGED_IN ? '+ Tag / Comment / Folder' : 'Login to Tag'}
            </button>
          </div>
        </div>
      </div>
    `;

    card.querySelector('.btn-catalog').addEventListener('click', () => openCatalogModal(item));
    feedContainer.appendChild(card);

    const mapDiv = card.querySelector('.minimap-box');
    initCountryMinimap(mapDiv, latNum, lonNum);

    seenObserver.observe(card);
  });

  updateStatsUI();

  if (unseenQueue.length === 0 && !windowExhausted) {
    feedStatus.style.display = 'block';
    feedStatus.innerHTML = `Batch rendered. <button class="btn btn-sm" id="loadMoreBtn">Load More</button>`;
    document.getElementById('loadMoreBtn')?.addEventListener('click', () => fetchMorePhotos(true));
  } else if (unseenQueue.length > 0) {
    feedStatus.style.display = 'none';
  }
}

const seenObserver = new IntersectionObserver((entries) => {
  let changed = false;
  entries.forEach(entry => {
    if (entry.isIntersecting) {
      const pid = entry.target.dataset.photoId;
      if (pid && !seenSet.has(pid)) {
        seenSet.add(pid);
        changed = true;
      }
      seenObserver.unobserve(entry.target);
    }
  });
  if (changed) {
    saveSeenLocal();
    queueServerSync();
  }
}, { threshold: 0.35 });

window.addEventListener('scroll', () => {
  if (!feedContainer || isFetching || windowExhausted) return;
  if ((window.innerHeight + window.scrollY) >= (document.body.offsetHeight - 800)) {
    if (unseenQueue.length > 0) {
      renderNextBatch(5);
    } else {
      fetchMorePhotos(false);
    }
  }
});

function resetSeenHistory() {
  if (!confirm('Reset your local seen-photo history?')) return;
  seenSet.clear();
  windowExhausted = false;
  saveSeenLocal();
  feedContainer.innerHTML = '';
  unseenQueue = [];
  prevHours = 0;
  currentHours = 24;
  updateStatsUI();
  fetchMorePhotos(true);
}

if (document.getElementById('btnExpandWindow')) {
  document.getElementById('btnExpandWindow').addEventListener('click', expandOlderSlice);
}

if (document.getElementById('btnResetSeen')) {
  document.getElementById('btnResetSeen').addEventListener('click', resetSeenHistory);
}

// ============================================================================
// CATALOG / WIKIDATA TAGGING MODAL LOGIC
// ============================================================================
const modal = document.getElementById('catalogModal');
const wdInput = document.getElementById('wdSearchInput');
const wdResults = document.getElementById('wdResults');
const selectedTagsBox = document.getElementById('selectedTags');

function openCatalogModal(item) {
  if (!IS_LOGGED_IN) {
    window.location.href = '?action=login';
    return;
  }
  activeItemForModal = item;
  selectedWdTags = [];
  renderSelectedTags();
  wdInput.value = '';
  wdResults.style.display = 'none';
  document.getElementById('commentInput').value = '';
  document.getElementById('newFolderInput').value = '';
  document.getElementById('modalPreviewMeta').textContent =
    `Photo ${item.id} • Uploaded by ${item.uploader} (${Number(item.lat).toFixed(4)}, ${Number(item.lon).toFixed(4)})`;
  modal.showModal();
}

document.getElementById('closeModalBtn').addEventListener('click', () => modal.close());
document.getElementById('cancelModalBtn').addEventListener('click', () => modal.close());

function renderSelectedTags() {
  selectedTagsBox.innerHTML = selectedWdTags.map((t, idx) => `
    <span class="tag-pill">
      ${escapeHtml(t.label)} <small>(${escapeHtml(t.qid)})</small>
      <span style="cursor:pointer;margin-left:4px;font-weight:bold;" onclick="removeWdTag(${idx})">×</span>
    </span>
  `).join('');
}

window.removeWdTag = function(idx) {
  selectedWdTags.splice(idx, 1);
  renderSelectedTags();
};

let wdDebounce = null;
wdInput.addEventListener('input', () => {
  const q = wdInput.value.trim();
  clearTimeout(wdDebounce);
  if (q.length < 2) {
    wdResults.style.display = 'none';
    return;
  }
  wdDebounce = setTimeout(async () => {
    try {
      const apiUrl = `https://www.wikidata.org/w/api.php?action=wbsearchentities&search=${encodeURIComponent(q)}&language=en&limit=8&format=json&origin=*`;
      const res = await fetch(apiUrl);
      const data = await res.json();
      const list = data.search || [];
      if (list.length === 0) {
        wdResults.innerHTML = `<div class="wd-option" style="color:var(--muted);">No Wikidata matches</div>`;
      } else {
        wdResults.innerHTML = list.map(ent => `
          <div class="wd-option" data-qid="${escapeHtml(ent.id)}" data-label="${escapeHtml(ent.label || ent.id)}" data-desc="${escapeHtml(ent.description || '')}">
            <strong>${escapeHtml(ent.label || ent.id)}</strong> <span style="font-family:monospace;color:var(--accent-2);">${escapeHtml(ent.id)}</span>
            <div style="font-size:11px;color:var(--muted);">${escapeHtml(ent.description || '')}</div>
          </div>
        `).join('');
        wdResults.querySelectorAll('.wd-option[data-qid]').forEach(el => {
          el.addEventListener('click', () => {
            const qid = el.dataset.qid;
            if (!selectedWdTags.some(x => x.qid === qid)) {
              selectedWdTags.push({
                qid,
                label: el.dataset.label,
                description: el.dataset.desc
              });
              renderSelectedTags();
            }
            wdInput.value = '';
            wdResults.style.display = 'none';
          });
        });
      }
      wdResults.style.display = 'block';
    } catch (e) {
      wdResults.style.display = 'none';
    }
  }, 280);
});

document.getElementById('catalogForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!activeItemForModal) return;

  const newFolder = document.getElementById('newFolderInput').value.trim();
  const selFolder = document.getElementById('folderSelect').value.trim();
  const folder = newFolder || selFolder;
  const comment = document.getElementById('commentInput').value.trim();

  if (!comment && !folder && selectedWdTags.length === 0) {
    alert('Please add a Wikidata tag, select/create a folder, or enter a comment.');
    return;
  }

  const saveBtn = document.getElementById('saveCatalogBtn');
  saveBtn.disabled = true;
  saveBtn.textContent = 'Saving...';

  try {
    const res = await fetch('?action=api_annotate', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        photo_id: activeItemForModal.id,
        thumb_url: activeItemForModal.thumb_url,
        hd_url: activeItemForModal.hd_url,
        viewer_url: activeItemForModal.viewer_url,
        lat: activeItemForModal.lat,
        lon: activeItemForModal.lon,
        uploader: activeItemForModal.uploader,
        instance: activeItemForModal.instance,
        photo_datetime: activeItemForModal.datetime,
        comment,
        folder,
        tags: selectedWdTags
      })
    });
    const out = await res.json();
    if (!out.ok) {
      alert(out.error || 'Failed to save contribution.');
    } else {
      activeItemForModal.annotations = activeItemForModal.annotations || [];
      activeItemForModal.annotations.push(out.record);
      const box = document.getElementById(`ann-box-${activeItemForModal.id}`);
      if (box) {
        box.innerHTML = renderAnnotationsHtml(activeItemForModal.annotations);
      }
      modal.close();
    }
  } catch (err) {
    alert('Network error saving contribution.');
  } finally {
    saveBtn.disabled = false;
    saveBtn.textContent = 'Save Contribution';
  }
});

if (feedContainer) {
  updateStatsUI();
  fetchMorePhotos(true);
}
</script>
</body>
</html>
