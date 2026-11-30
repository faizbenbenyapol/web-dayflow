<?php
// =====================================================
// tests/fake-google/router.php — Google ปลอมสำหรับทดสอบ Google Sign-In ห้ามใช้ใน production
//
// รันด้วย PHP built-in server: service fake-google ใน docker-compose.override.yml (พอร์ต 8090)
// จำลองเฉพาะ /tokeninfo ที่ controllers/AuthController.php ใช้ตรวจ id_token ของปุ่ม Google
// credential อยู่ในรูป fake|client_id|email โดย client_id ต้องตรงกับ GOOGLE_CLIENT_ID ของแอป
// =====================================================

declare(strict_types=1);

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);

/** ตอบ JSON แล้วจบคำขอ (ใช้รูปแบบเดียวกับ Google จริงเท่าที่แอปอ่าน) */
function reply(int $status, array $body): never
{
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if ($path === '/tokeninfo' && $method === 'GET') {
    $credential = (string)($query['id_token'] ?? '');
    $parts = explode('|', $credential, 3);
    $aud = count($parts) === 3 ? $parts[1] : '';
    $email = count($parts) === 3 ? $parts[2] : 'tester@example.com';
    reply(200, [
        'aud' => $aud,
        'sub' => 'fake-' . substr(hash('sha256', $email), 0, 16),
        'email' => $email,
        'email_verified' => true,
        'name' => 'Google Tester',
        'picture' => '',
    ]);
}

reply(404, ['error' => ['code' => 404, 'message' => "No fake route for {$method} {$path}"]]);
