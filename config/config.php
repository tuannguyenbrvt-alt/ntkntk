<?php
// config/config.php

// Thông tin chung của ứng dụng
define('APP_NAME', 'Trung Tâm Ngoại Ngữ Tin Học Nguyễn Minh');
define('APP_URL', 'https://ntkntk.com'); // Thay đổi khi deploy: https://ntkntk.com

// Nạp các cấu hình bảo mật / bí mật từ file secrets.php (không tracked bởi Git) nếu có
if (file_exists(__DIR__ . '/secrets.php')) {
    include_once __DIR__ . '/secrets.php';
}

// Cấu hình Google Drive Folder ID cho Chat trực tuyến
define('CHAT_DRIVE_FOLDER_ID', '1ZYASrXxviVSU5DOWPuAXIOhlyqSFhQ97');

// Cấu hình Google Login OAuth2 mặc định (Thay thế bằng Client ID / Secret thật trong secrets.php)
if (!defined('GOOGLE_CLIENT_ID')) {
    define('GOOGLE_CLIENT_ID', 'YOUR_GOOGLE_CLIENT_ID_PLACEHOLDER');
}
if (!defined('GOOGLE_CLIENT_SECRET')) {
    define('GOOGLE_CLIENT_SECRET', 'YOUR_GOOGLE_CLIENT_SECRET_PLACEHOLDER');
}
if (!defined('GOOGLE_REDIRECT_URI')) {
    define('GOOGLE_REDIRECT_URI', APP_URL . '/auth/google/callback');
}

// Cấu hình Cloudflare Turnstile (Bảo vệ chống bot / Spam đăng ký)
if (!defined('TURNSTILE_ENABLED')) {
    define('TURNSTILE_ENABLED', true);
}
// Mặc định dùng Dummy/Test Key của Cloudflare (luôn pass) nếu chưa khai báo key thật trong secrets.php
if (!defined('TURNSTILE_SITE_KEY')) {
    define('TURNSTILE_SITE_KEY', '1x00000000000000000000AA');
}
if (!defined('TURNSTILE_SECRET_KEY')) {
    define('TURNSTILE_SECRET_KEY', '1x0000000000000000000000000000000AA');
}

// Cấu hình gửi Email qua SMTP (Gmail tuannguyen.brvt@gmail.com)
if (!defined('SMTP_ENABLED')) {
    define('SMTP_ENABLED', true);
}
if (!defined('SMTP_HOST')) {
    define('SMTP_HOST', 'smtp.gmail.com');
}
if (!defined('SMTP_PORT')) {
    define('SMTP_PORT', 465); // 465 (SSL) hoặc 587 (TLS)
}
if (!defined('SMTP_USER')) {
    define('SMTP_USER', 'tuannguyen.brvt@gmail.com');
}
if (!defined('SMTP_PASS')) {
    define('SMTP_PASS', ''); // Cấu hình App Password trong secrets.php
}
if (!defined('SMTP_FROM_NAME')) {
    define('SMTP_FROM_NAME', APP_NAME);
}

// Cấu hình Database
define('DB_HOST', 'localhost');
define('DB_NAME', 'ntknt9be30ca_ntkntk');
define('DB_USER', 'ntknt9be30ca_nmt');
define('DB_PASS', '123451212');
define('DB_CHARSET', 'utf8mb4');

// Cấu hình mã bảo mật API để đăng bài tự động
define('API_SECRET_KEY', 'ntkntk_secure_api_key_8b9f1a2c3d4e5f6a');

// Cấu hình đường dẫn hệ thống
define('ROOT_PATH', dirname(__DIR__));
define('UPLOAD_PATH', ROOT_PATH . '/uploads');
define('UPLOAD_URL', APP_URL . '/uploads');

// Cấu hình Múi giờ
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Cấu hình thông báo nâng cao khi offline (giây)
define('CHAT_OFFLINE_THRESHOLD', 300); // 5 phút (học viên/admin không hoạt động sẽ coi là offline)
define('CHAT_NOTIFICATION_COOLDOWN', 3600); // 1 giờ (tránh gửi spam liên tục trên cùng 1 thread)

// Cấu hình Zalo OA ZNS (Zalo Notification Service)
define('ZALO_ZNS_ENABLED', false); // Đổi sang true trên production sau khi cấu hình access token
define('ZALO_ACCESS_TOKEN', 'YOUR_ZALO_ACCESS_TOKEN_HERE');
define('ZALO_OA_ID', 'YOUR_ZALO_OA_ID_HERE');
define('ZALO_TEMPLATE_ID', 'YOUR_ZALO_TEMPLATE_ID_HERE');

// Cấu hình CSKH AI Tầng 1 (24/7 trên hosting - điền GEMINI_API_KEY thật trong config/secrets.php)
if (!defined('AI_SUPPORT_ENABLED')) {
    define('AI_SUPPORT_ENABLED', true);
}
if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', '');
}
if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-2.5-flash');
}
if (!defined('AI_SUPPORT_ADMIN_ACTIVE_WINDOW')) {
    define('AI_SUPPORT_ADMIN_ACTIVE_WINDOW', 300);
}

// Bật hiển thị lỗi CHỈ trong môi trường DEV (Tắt khi lên Production)
// Để tắt lỗi production: đổi thành: define('APP_ENV', 'production');
define('APP_ENV', 'production');
if (APP_ENV === 'development') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(0);
    // Ghi lỗi ra file log (cPanel > Error Logs)
    ini_set('log_errors', 1);
}
