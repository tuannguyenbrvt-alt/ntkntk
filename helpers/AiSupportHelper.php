<?php
/**
 * AiSupportHelper - Tầng 1 CSKH AI 24/7 trên hosting ntkntk.com
 * Trả lời nhanh câu hỏi phổ thông bằng Gemini API + Kho tri thức,
 * và tự động đẩy các Ca Khó vào bảng ai_escalation_queue để máy cá nhân xử lý.
 */
class AiSupportHelper {

    public static function ensureSchema(PDO $db) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS ai_escalation_queue (
                id INT AUTO_INCREMENT PRIMARY KEY,
                thread_id INT NOT NULL DEFAULT 0,
                customer_name VARCHAR(150) NOT NULL DEFAULT '',
                customer_phone VARCHAR(50) NOT NULL DEFAULT '',
                product_code VARCHAR(50) NOT NULL DEFAULT 'GENERAL',
                category VARCHAR(80) NOT NULL DEFAULT 'technical',
                customer_message TEXT NOT NULL,
                ai_tier1_reply TEXT NULL,
                escalation_reason VARCHAR(500) NOT NULL DEFAULT '',
                context_json LONGTEXT NULL,
                status ENUM('pending', 'in_progress', 'resolved', 'dismissed') NOT NULL DEFAULT 'pending',
                resolved_reply TEXT NULL,
                internal_note TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                resolved_at DATETIME NULL,
                INDEX idx_ai_esc_status (status, created_at),
                INDEX idx_ai_esc_thread (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public static function getOrCreateAiUserId(PDO $db) {
        $username = 'N_M_T_AI';
        $stmt = $db->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['id'])) {
            return (int)$row['id'];
        }

        $randomPassword = bin2hex(random_bytes(8));
        $hashed = password_hash($randomPassword, PASSWORD_DEFAULT);
        $stmtIns = $db->prepare("
            INSERT INTO users (username, password, email, full_name, role)
            VALUES (?, ?, 'nmt_ai@ntkntk.com', 'Trợ Lý AI NTKNTK', 'admin')
        ");
        $stmtIns->execute([$username, $hashed]);
        return (int)$db->lastInsertId();
    }

    public static function shouldAutoReply(PDO $db, $threadId, $threadInfo) {
        if (defined('AI_SUPPORT_ENABLED') && !AI_SUPPORT_ENABLED) {
            return false;
        }
        if (!$threadInfo) {
            return false;
        }
        $type = $threadInfo['type'] ?? '';
        if ($type !== 'guest_admin' && !($type === 'student_teacher' && empty($threadInfo['course_id']))) {
            return false;
        }

        $aiUserId = self::getOrCreateAiUserId($db);
        $threadStudentId = (int)($threadInfo['student_id'] ?? 0);
        $activeWindow = defined('AI_SUPPORT_ADMIN_ACTIVE_WINDOW') ? (int)AI_SUPPORT_ADMIN_ACTIVE_WINDOW : 300;
        $stmtRecent = $db->prepare("
            SELECT m.id, m.created_at
            FROM chat_messages m
            JOIN users u ON u.id = m.sender_id
            WHERE m.thread_id = ?
              AND m.sender_id IS NOT NULL
              AND m.sender_id != ?
              AND m.sender_id != ?
              AND u.role IN ('admin', 'super_admin', 'teacher')
              AND m.is_recalled = 0
            ORDER BY m.id DESC
            LIMIT 1
        ");
        $stmtRecent->execute([(int)$threadId, $aiUserId, $threadStudentId]);
        $lastHuman = $stmtRecent->fetch(PDO::FETCH_ASSOC);
        if ($lastHuman && !empty($lastHuman['created_at'])) {
            $elapsed = time() - strtotime($lastHuman['created_at']);
            if ($elapsed >= 0 && $elapsed < $activeWindow) {
                return false;
            }
        }
        return true;
    }

    public static function handleGuestChatMessage(PDO $db, $threadId, $threadInfo, $senderName, $messageText) {
        $cleanText = trim((string)$messageText);
        if ($cleanText === '') {
            return ['ai_replied' => false, 'ai_escalated' => false];
        }
        if (!self::shouldAutoReply($db, (int)$threadId, $threadInfo)) {
            return ['ai_replied' => false, 'ai_escalated' => false];
        }
        $customerPhone = trim((string)($threadInfo['guest_phone'] ?? ''));
        if ($customerPhone === '' && !empty($threadInfo['student_id'])) {
            try {
                $stmtP = $db->prepare("SELECT phone FROM users WHERE id = ? LIMIT 1");
                $stmtP->execute([(int)$threadInfo['student_id']]);
                $pRow = $stmtP->fetch(PDO::FETCH_ASSOC);
                if ($pRow && !empty($pRow['phone'])) {
                    $customerPhone = trim((string)$pRow['phone']);
                }
            } catch (Throwable $e) {
                // Ignore optional phone lookup errors
            }
        }
        return self::analyzeAndReply($db, (int)$threadId, (string)$senderName, $customerPhone, $cleanText, true);
    }

    public static function analyzeAndReply(PDO $db, $threadId, $customerName, $customerPhone, $messageText, $saveToDb = true) {
        self::ensureSchema($db);
        $kb = self::loadKnowledgeBase();
        $history = ($threadId > 0) ? self::getRecentMessages($db, (int)$threadId, 6) : [];

        $analysis = self::callGeminiClassifier($kb, $history, $customerName, $messageText);
        $usedFallback = false;
        if (!$analysis) {
            $usedFallback = true;
            $analysis = self::fallbackAnalyze($kb, $messageText);
        }

        $replyText = trim((string)($analysis['reply'] ?? ''));
        if ($replyText === '') {
            $replyText = "Cảm ơn anh/chị đã nhắn tin cho NTKNTK! Hệ thống đã ghi nhận yêu cầu và chuyển tới bộ phận kỹ thuật của Thầy Nguyễn Minh Tuấn để kiểm tra chi tiết. Anh/chị cần gấp vui lòng nhắn Zalo 0979 875 712 ạ.";
        }

        $isHardCase = !empty($analysis['is_hard_case']);
        $category = substr((string)($analysis['category'] ?? 'general'), 0, 80);
        $productCode = substr((string)($analysis['product_code'] ?? 'GENERAL'), 0, 50);
        $reason = substr((string)($analysis['reason'] ?? ''), 0, 500);

        $escalationId = null;
        if ($saveToDb && $threadId > 0) {
            $aiUserId = self::getOrCreateAiUserId($db);
            $stmtMsg = $db->prepare("
                INSERT INTO chat_messages (thread_id, sender_id, sender_name, message_text, is_read)
                VALUES (?, ?, 'Trợ Lý AI NTKNTK', ?, 0)
            ");
            $stmtMsg->execute([(int)$threadId, $aiUserId, $replyText]);
            $db->prepare("UPDATE chat_threads SET updated_at = NOW() WHERE id = ?")->execute([(int)$threadId]);

            if ($isHardCase) {
                $contextJson = json_encode([
                    'recent_messages' => $history,
                    'used_fallback' => $usedFallback
                ], JSON_UNESCAPED_UNICODE);

                $stmtEsc = $db->prepare("
                    INSERT INTO ai_escalation_queue
                    (thread_id, customer_name, customer_phone, product_code, category, customer_message, ai_tier1_reply, escalation_reason, context_json, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
                ");
                $stmtEsc->execute([
                    (int)$threadId,
                    (string)$customerName,
                    (string)$customerPhone,
                    $productCode,
                    $category,
                    $messageText,
                    $replyText,
                    $reason,
                    $contextJson
                ]);
                $escalationId = (int)$db->lastInsertId();
            }
        }

        return [
            'ai_replied' => true,
            'ai_escalated' => $isHardCase,
            'escalation_id' => $escalationId,
            'reply_text' => $replyText,
            'category' => $category,
            'product_code' => $productCode,
            'reason' => $reason,
            'used_fallback' => $usedFallback
        ];
    }

    private static function loadKnowledgeBase() {
        $path = ROOT_PATH . '/config/ai_knowledge_base.json';
        if (!file_exists($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function getRecentMessages(PDO $db, $threadId, $limit = 6) {
        $limit = max(1, min(20, (int)$limit));
        $stmt = $db->prepare("
            SELECT sender_id, sender_name, message_text, created_at
            FROM chat_messages
            WHERE thread_id = ? AND is_recalled = 0
            ORDER BY id DESC
            LIMIT {$limit}
        ");
        $stmt->execute([(int)$threadId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_reverse($rows ?: []);
    }

    private static function callGeminiClassifier(array $kb, array $history, $customerName, $messageText) {
        $apiKey = defined('GEMINI_API_KEY') ? trim((string)GEMINI_API_KEY) : '';
        if ($apiKey === '') {
            $envKey = getenv('GEMINI_API_KEY');
            $apiKey = $envKey !== false ? trim((string)$envKey) : '';
        }
        if ($apiKey === '' || !function_exists('curl_init')) {
            return null;
        }

        $kbJson = json_encode($kb, JSON_UNESCAPED_UNICODE);
        $historyText = '';
        foreach ($history as $m) {
            $who = !empty($m['sender_name']) ? $m['sender_name'] : 'Khách';
            $historyText .= "- {$who}: " . trim((string)($m['message_text'] ?? '')) . "\n";
        }

        $prompt = "Bạn là Trợ Lý CSKH Tầng 1 trực 24/7 của Trung tâm NTKNTK (Thầy Nguyễn Minh Tuấn).\n"
            . "Nhiệm vụ:\n"
            . "1. Dựa vào KHO TRI THỨC JSON bên dưới để trả lời thân thiện, ngắn gọn, chính xác bằng tiếng Việt.\n"
            . "2. Chỉ trả lời trực tiếp (is_hard_case=false) với các câu hỏi rõ ràng về: giá bán, thông tin sản phẩm, link tải dùng thử 7 ngày, cách thanh toán VietQR nhận key tự động, hướng dẫn cài đặt cơ bản.\n"
            . "3. Đánh dấu is_hard_case=true nếu khách gặp lỗi kỹ thuật sâu (crash, lỗi mạng LAN, không mở được app, lỗi kích hoạt), đã chuyển khoản chưa thấy key, yêu cầu sửa tính năng riêng, xin báo giá/hóa đơn số lượng lớn, phàn nàn/hoàn tiền, hoặc câu hỏi không có trong Kho tri thức.\n"
            . "   - Khi is_hard_case=true, trong 'reply' hãy trấn an lịch sự: xác nhận đã ghi nhận thông tin chi tiết và chuyển ngay vào hàng đợi ưu tiên để bộ phận kỹ thuật của Thầy Nguyễn Minh Tuấn kiểm tra và phản hồi sớm nhất (kèm Zalo hỗ trợ gấp 0979 875 712).\n\n"
            . "KHO TRI THỨC:\n{$kbJson}\n\n"
            . "LỊCH SỬ GẦN ĐÂY:\n{$historyText}\n"
            . "TIN NHẮN MỚI TỪ KHÁCH ({$customerName}):\n{$messageText}\n\n"
            . "Trả về DUY NHẤT JSON hợp lệ gồm các khóa: reply (string), is_hard_case (boolean), category (string: pricing|trial|install|payment_issue|bug|custom_request|complaint|general), product_code (string: SP01|SP02|COMBO_EDU|SP03|SP04|SP04_PRO|SP04_GROUP5|SP04_GROUP10|GENERAL), reason (string ngắn gọn lý do phân loại).";

        $primaryModel = defined('GEMINI_MODEL') && GEMINI_MODEL !== '' ? GEMINI_MODEL : 'gemini-2.5-flash';
        $models = array_values(array_unique([$primaryModel, 'gemini-2.0-flash']));

        foreach ($models as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/" . urlencode($model) . ":generateContent?key=" . urlencode($apiKey);
            $payload = json_encode([
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'temperature' => 0.3
                ]
            ], JSON_UNESCAPED_UNICODE);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12
            ]);
            $resp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode !== 200 || !$resp) {
                continue;
            }
            $decoded = json_decode($resp, true);
            $rawText = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
            if ($rawText === '') {
                continue;
            }
            $parsed = json_decode($rawText, true);
            if (is_array($parsed) && isset($parsed['reply'])) {
                return $parsed;
            }
        }
        return null;
    }

    private static function fallbackAnalyze(array $kb, $messageText) {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($messageText, 'UTF-8') : strtolower($messageText);
        $productCode = self::detectProductCode($lower);

        $hardKeywords = [
            'lỗi', 'loi ', 'không mở được', 'khong mo duoc', 'crash', 'exception',
            'hoàn tiền', 'hoan tien', 'khiếu nại', 'khieu nai', 'chưa nhận được key',
            'chuyen khoan roi', 'chuyển khoản rồi', 'sửa code', 'tùy chỉnh', 'tuy chinh',
            'hóa đơn', 'hoa don', 'báo giá trường', 'bao gia truong', 'không chạy', 'khong chay'
        ];
        foreach ($hardKeywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                return [
                    'reply' => "Dạ em đã ghi nhận tình trạng anh/chị đang gặp phải" . ($productCode !== 'GENERAL' ? " với gói {$productCode}" : "") . ". Yêu cầu đã được chuyển vào hàng đợi kỹ thuật ưu tiên để Thầy Nguyễn Minh Tuấn kiểm tra chi tiết và phản hồi sớm nhất ngay tại đây (nếu cần gấp anh/chị nhắn Zalo 0979 875 712 ạ).",
                    'is_hard_case' => true,
                    'category' => 'bug',
                    'product_code' => $productCode,
                    'reason' => 'Fallback phát hiện từ khóa cần kỹ thuật kiểm tra chuyên sâu.'
                ];
            }
        }

        $storeUrl = $kb['store']['store_url'] ?? 'https://ntkntk.com/post?slug=phan-mem';
        $easyKeywords = ['giá', 'bao nhiêu', 'dùng thử', 'dung thu', 'tải', 'tai ', 'mua', 'vietqr', 'sp01', 'sp02', 'sp03', 'sp04', 'combo', 'kho', 'gõ phím', 'soạn giảng'];
        foreach ($easyKeywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                $matched = null;
                foreach (($kb['products'] ?? []) as $p) {
                    if (strtoupper($p['code'] ?? '') === $productCode) {
                        $matched = $p;
                        break;
                    }
                }
                if ($matched) {
                    $priceStr = number_format((int)$matched['price_vnd'], 0, ',', '.') . 'đ';
                    return [
                        'reply' => "Dạ sản phẩm **{$matched['name']}** ({$matched['code']}) hiện có giá bản quyền {$priceStr} ({$matched['billing']}).\n"
                            . "• Điểm nổi bật: {$matched['summary']}\n"
                            . "• Link tải dùng thử 7 ngày miễn phí: {$matched['trial_url']}\n"
                            . "• Mua bản quyền VietQR nhận key tự động trong 3 giây tại: {$storeUrl}\n"
                            . "Nếu cần hỗ trợ thêm, anh/chị nhắn tiếp tại đây hoặc Zalo 0979 875 712 ạ!",
                        'is_hard_case' => false,
                        'category' => 'pricing',
                        'product_code' => $productCode,
                        'reason' => 'Fallback trả lời thông tin sản phẩm từ kho tri thức.'
                    ];
                }
                return [
                    'reply' => "Dạ toàn bộ bảng giá, link tải dùng thử 7 ngày và cổng thanh toán VietQR tự động cấp License Key trong 3 giây đều có tại: {$storeUrl}\n"
                        . "• Combo Phòng Máy LAN: 690.000đ | WebTrợGiảng (SP01): 490.000đ | SpaceTyper (SP02): 390.000đ\n"
                        . "• Quản lý kho SmartWarehouse (SP03): 990.000đ | Trợ Lý Soạn Giảng AI (SP04): từ 590.000đ\n"
                        . "Anh/chị đang quan tâm cụ thể sản phẩm nào để em gửi link tải dùng thử ạ?",
                    'is_hard_case' => false,
                    'category' => 'pricing',
                    'product_code' => $productCode,
                    'reason' => 'Fallback cung cấp bảng giá tổng hợp.'
                ];
            }
        }

        return [
            'reply' => "Dạ cảm ơn anh/chị đã liên hệ NTKNTK! Hệ thống đã lưu lại nội dung trao đổi và chuyển cho Thầy Nguyễn Minh Tuấn kiểm tra để trả lời chính xác nhất. Trong lúc chờ, anh/chị có thể xem bảng giá & bản dùng thử 7 ngày tại {$storeUrl} hoặc nhắn Zalo 0979 875 712 ạ.",
            'is_hard_case' => true,
            'category' => 'general',
            'product_code' => $productCode,
            'reason' => 'Fallback chuyển ca chưa khớp kịch bản phổ thông về hàng đợi xử lý.'
        ];
    }

    private static function detectProductCode($lower) {
        if (strpos($lower, 'pro') !== false && (strpos($lower, 'soạn') !== false || strpos($lower, 'sp04') !== false)) {
            return 'SP04_PRO';
        }
        if (strpos($lower, 'sp04') !== false || strpos($lower, 'soạn giảng') !== false || strpos($lower, '5512') !== false || strpos($lower, 'slide') !== false) {
            return 'SP04';
        }
        if (strpos($lower, 'sp03') !== false || strpos($lower, 'kho') !== false || strpos($lower, 'smartwarehouse') !== false) {
            return 'SP03';
        }
        if (strpos($lower, 'combo') !== false || strpos($lower, 'phòng máy') !== false) {
            return 'COMBO_EDU';
        }
        if (strpos($lower, 'sp01') !== false || strpos($lower, 'trợ giảng') !== false || strpos($lower, 'trắc nghiệm') !== false) {
            return 'SP01';
        }
        if (strpos($lower, 'sp02') !== false || strpos($lower, 'gõ') !== false || strpos($lower, 'spacetyper') !== false) {
            return 'SP02';
        }
        return 'GENERAL';
    }
}
