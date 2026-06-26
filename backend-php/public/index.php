<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\FaceClient;
use App\Response;
use App\Vector;

// --- Minimal PSR-4-ish autoloader for the App\ namespace ---------------------
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (str_starts_with($class, $prefix)) {
        $rel = substr($class, strlen($prefix));
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', $rel) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri    = rtrim($uri, '/') ?: '/';

if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}

// --- Static web UI -----------------------------------------------------------
if ($uri === '/' && $method === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/ui.html');
    exit;
}

// Everything else is JSON API.
$face       = new FaceClient(Config::get('FACE_SERVICE_URL', 'http://face-service:8000'));
$threshold  = Config::float('MATCH_THRESHOLD', 0.45);
$storageDir = Config::get('STORAGE_DIR', __DIR__ . '/../storage');
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}

/** Read the uploaded image bytes from a multipart "image" field or raw body. */
function read_image_bytes(): string
{
    if (isset($_FILES['image']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
        $bytes = file_get_contents($_FILES['image']['tmp_name']);
        if ($bytes !== false && $bytes !== '') {
            return $bytes;
        }
    }
    // ESP32-CAM may POST the raw JPEG body directly.
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        return $raw;
    }
    Response::error('No image provided', 422);
}

function save_image(string $storageDir, string $bytes, string $prefix): string
{
    $name = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $path = rtrim($storageDir, '/') . '/' . $name;
    file_put_contents($path, $bytes);
    return $name; // store relative name only
}

try {
    $pdo = Database::pdo();

    // POST /api/enroll  -> register a member + face
    if ($uri === '/api/enroll' && $method === 'POST') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $memberId = isset($_POST['member_id']) ? (int) $_POST['member_id'] : 0;
        if ($name === '' && $memberId === 0) {
            Response::error('name (or member_id) is required', 422);
        }

        $bytes = read_image_bytes();
        $result = $face->embed($bytes);
        if (empty($result['found'])) {
            Response::error('No face detected in the image', 422);
        }

        if ($memberId === 0) {
            $stmt = $pdo->prepare(
                'INSERT INTO members (code, name, email, phone, note) VALUES (?,?,?,?,?)'
            );
            $stmt->execute([
                ($_POST['code']  ?? null) ?: null,
                $name,
                ($_POST['email'] ?? null) ?: null,
                ($_POST['phone'] ?? null) ?: null,
                ($_POST['note']  ?? null) ?: null,
            ]);
            $memberId = (int) $pdo->lastInsertId();
        }

        $imgName = save_image($storageDir, $bytes, 'enroll');
        $stmt = $pdo->prepare(
            'INSERT INTO face_embeddings (member_id, embedding, det_score, image_path)
             VALUES (?,?,?,?)'
        );
        $stmt->execute([
            $memberId,
            json_encode($result['embedding']),
            $result['det_score'] ?? null,
            $imgName,
        ]);

        Response::json([
            'ok'        => true,
            'member_id' => $memberId,
            'faces'     => (int) $pdo->query(
                'SELECT COUNT(*) c FROM face_embeddings WHERE member_id=' . $memberId
            )->fetch()['c'],
        ]);
    }

    // POST /api/recognize  -> identify a face (called by ESP32-CAM)
    if ($uri === '/api/recognize' && $method === 'POST') {
        $deviceId = (string) ($_POST['device_id'] ?? $_GET['device_id'] ?? 'unknown');
        $bytes = read_image_bytes();
        $result = $face->embed($bytes);

        $imgName = save_image($storageDir, $bytes, 'recog');

        if (empty($result['found'])) {
            $pdo->prepare(
                'INSERT INTO recognition_logs (member_id, device_id, similarity, matched, image_path)
                 VALUES (NULL,?,NULL,0,?)'
            )->execute([$deviceId, $imgName]);
            Response::json(['ok' => true, 'matched' => false, 'reason' => 'no_face']);
        }

        $query = $result['embedding'];
        $rows = $pdo->query(
            'SELECT fe.member_id, fe.embedding, m.name, m.code
             FROM face_embeddings fe JOIN members m ON m.id = fe.member_id'
        )->fetchAll();

        $best = null;
        $bestSim = -1.0;
        foreach ($rows as $row) {
            $emb = json_decode($row['embedding'], true);
            if (!is_array($emb)) {
                continue;
            }
            $sim = Vector::cosine($query, $emb);
            if ($sim > $bestSim) {
                $bestSim = $sim;
                $best = $row;
            }
        }

        $matched = $best !== null && $bestSim >= $threshold;
        $pdo->prepare(
            'INSERT INTO recognition_logs (member_id, device_id, similarity, matched, image_path)
             VALUES (?,?,?,?,?)'
        )->execute([
            $matched ? (int) $best['member_id'] : null,
            $deviceId,
            $bestSim >= -1.0 ? $bestSim : null,
            $matched ? 1 : 0,
            $imgName,
        ]);

        Response::json([
            'ok'         => true,
            'matched'    => $matched,
            'similarity' => round($bestSim, 4),
            'threshold'  => $threshold,
            'member'     => $matched ? [
                'id'   => (int) $best['member_id'],
                'name' => $best['name'],
                'code' => $best['code'],
            ] : null,
        ]);
    }

    // GET /api/members  -> list members (with face counts)
    if ($uri === '/api/members' && $method === 'GET') {
        $rows = $pdo->query(
            'SELECT m.*, COUNT(fe.id) AS face_count
             FROM members m LEFT JOIN face_embeddings fe ON fe.member_id = m.id
             GROUP BY m.id ORDER BY m.created_at DESC'
        )->fetchAll();
        Response::json(['ok' => true, 'members' => $rows]);
    }

    // GET /api/search?q=...  -> search members
    if ($uri === '/api/search' && $method === 'GET') {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            Response::json(['ok' => true, 'members' => []]);
        }
        $like = '%' . $q . '%';
        $stmt = $pdo->prepare(
            'SELECT m.*, COUNT(fe.id) AS face_count
             FROM members m LEFT JOIN face_embeddings fe ON fe.member_id = m.id
             WHERE m.name LIKE ? OR m.code LIKE ? OR m.email LIKE ? OR m.phone LIKE ?
             GROUP BY m.id ORDER BY m.name ASC'
        );
        $stmt->execute([$like, $like, $like, $like]);
        Response::json(['ok' => true, 'members' => $stmt->fetchAll()]);
    }

    // GET /api/logs  -> recent recognition events
    if ($uri === '/api/logs' && $method === 'GET') {
        $rows = $pdo->query(
            'SELECT rl.*, m.name AS member_name, m.code AS member_code
             FROM recognition_logs rl LEFT JOIN members m ON m.id = rl.member_id
             ORDER BY rl.created_at DESC LIMIT 100'
        )->fetchAll();
        Response::json(['ok' => true, 'logs' => $rows]);
    }

    // DELETE /api/members/{id}
    if (preg_match('#^/api/members/(\d+)$#', $uri, $mm) && $method === 'DELETE') {
        $stmt = $pdo->prepare('DELETE FROM members WHERE id = ?');
        $stmt->execute([(int) $mm[1]]);
        Response::json(['ok' => true, 'deleted' => $stmt->rowCount()]);
    }

    // GET /api/health
    if ($uri === '/api/health' && $method === 'GET') {
        Response::json(['ok' => true, 'service' => 'backend-php']);
    }

    Response::error('Not found', 404);
} catch (\Throwable $e) {
    Response::error($e->getMessage(), 500);
}
