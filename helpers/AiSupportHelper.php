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
        if ($type !== 'guest_admin' && $type !== 'student_teacher') {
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
        $courseId = (int)($threadInfo['course_id'] ?? 0);
        return self::analyzeAndReply($db, (int)$threadId, (string)$senderName, $customerPhone, $cleanText, true, $courseId);
    }

    public static function analyzeAndReply(PDO $db, $threadId, $customerName, $customerPhone, $messageText, $saveToDb = true, $courseId = 0) {
        self::ensureSchema($db);
        $kb = self::loadKnowledgeBase();
        $history = ($threadId > 0) ? self::getRecentMessages($db, (int)$threadId, 6) : [];
        $coursesCatalog = self::getPublishedCoursesSummary($db, 30);
        $courseLessonCtx = ($courseId > 0) ? self::getCourseLessonContext($db, (int)$courseId, $messageText) : null;

        $analysis = self::callGeminiClassifier($kb, $coursesCatalog, $courseLessonCtx, $history, $customerName, $messageText);
        $usedFallback = false;
        if (!$analysis) {
            $usedFallback = true;
            $analysis = self::fallbackAnalyze($kb, $coursesCatalog, $courseLessonCtx, $messageText, (int)$courseId);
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

    public static function getPublishedCoursesSummary(PDO $db, $limit = 30) {
        $limit = max(1, min(60, (int)$limit));
        $courses = [];
        try {
            $stmt = $db->query("
                SELECT c.id, c.title, c.slug, c.description, c.price, c.original_price, c.is_pinned,
                       (
                           SELECT COUNT(*)
                           FROM course_lessons cl
                           JOIN course_chapters cc ON cl.chapter_id = cc.id
                           JOIN course_parts cp ON cc.part_id = cp.id
                           WHERE cp.course_id = c.id
                       ) as total_lessons
                FROM courses c
                WHERE c.status = 'published'
                ORDER BY c.is_pinned DESC, c.price DESC, c.id DESC
                LIMIT {$limit}
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                $title = (string)($r['title'] ?? '');
                $slug = (string)($r['slug'] ?? '');
                $price = (float)($r['price'] ?? 0);
                $isPinned = !empty($r['is_pinned']);
                $lower = function_exists('mb_strtolower') ? mb_strtolower($title . ' ' . $slug, 'UTF-8') : strtolower($title . ' ' . $slug);
                $isOffline = (strpos($lower, 'offline') !== false);
                $isOnlinePaid = (!$isOffline && $price > 0);
                $matchesOnlineSkill = false;
                foreach (['mos', 'word', 'excel', 'powerpoint', 'python', 'ai', 'cntt', 'tin-hoc', 'tin học', 'lap-trinh', 'lập trình'] as $kw) {
                    if (strpos($lower, $kw) !== false) {
                        $matchesOnlineSkill = true;
                        break;
                    }
                }
                $isPriorityPromo = $isPinned || ($isOnlinePaid && $matchesOnlineSkill);
                $plainDesc = trim(preg_replace('/\s+/', ' ', strip_tags((string)($r['description'] ?? ''))));
                if (function_exists('mb_substr')) {
                    $plainDesc = mb_substr($plainDesc, 0, 220, 'UTF-8');
                } else {
                    $plainDesc = substr($plainDesc, 0, 220);
                }

                $courses[] = [
                    'id' => (int)$r['id'],
                    'title' => $title,
                    'slug' => $slug,
                    'price' => (int)$price,
                    'original_price' => $r['original_price'] !== null ? (int)$r['original_price'] : null,
                    'is_pinned' => $isPinned,
                    'total_lessons' => (int)($r['total_lessons'] ?? 0),
                    'description_excerpt' => $plainDesc,
                    'url' => (defined('APP_URL') ? rtrim(APP_URL, '/') : 'https://ntkntk.com') . '/course?slug=' . $slug,
                    'is_offline' => $isOffline,
                    'is_online_paid' => $isOnlinePaid,
                    'is_priority_promo' => $isPriorityPromo
                ];
            }
            usort($courses, function ($a, $b) {
                if ($a['is_pinned'] !== $b['is_pinned']) {
                    return $a['is_pinned'] ? -1 : 1;
                }
                if ($a['is_priority_promo'] !== $b['is_priority_promo']) {
                    return $a['is_priority_promo'] ? -1 : 1;
                }
                if ($a['price'] !== $b['price']) {
                    return $b['price'] <=> $a['price'];
                }
                return $b['id'] <=> $a['id'];
            });
        } catch (Throwable $e) {
            error_log('AiSupportHelper getPublishedCoursesSummary error: ' . $e->getMessage());
        }
        return $courses;
    }

    public static function getCourseLessonContext(PDO $db, $courseId, $questionText = '') {
        $courseId = (int)$courseId;
        if ($courseId <= 0) {
            return null;
        }
        try {
            $stmtC = $db->prepare("SELECT id, title, slug, description, price FROM courses WHERE id = ? LIMIT 1");
            $stmtC->execute([$courseId]);
            $course = $stmtC->fetch(PDO::FETCH_ASSOC);
            if (!$course) {
                return null;
            }

            $stmtSyllabus = $db->prepare("
                SELECT cp.title as part_title, cc.title as chapter_title, cl.id as lesson_id, cl.title as lesson_title
                FROM course_parts cp
                JOIN course_chapters cc ON cc.part_id = cp.id
                JOIN course_lessons cl ON cl.chapter_id = cc.id
                WHERE cp.course_id = ?
                ORDER BY cp.sort_order ASC, cp.id ASC, cc.sort_order ASC, cc.id ASC, cl.sort_order ASC, cl.id ASC
            ");
            $stmtSyllabus->execute([$courseId]);
            $lessons = $stmtSyllabus->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $lessonIds = array_map(function ($row) { return (int)$row['lesson_id']; }, $lessons);
            $itemsByLesson = [];
            if (!empty($lessonIds)) {
                $placeholders = implode(',', array_fill(0, count($lessonIds), '?'));
                $stmtItems = $db->prepare("
                    SELECT lesson_id, type, content
                    FROM lesson_items
                    WHERE lesson_id IN ({$placeholders}) AND type IN ('text', 'quiz')
                    ORDER BY sort_order ASC, id ASC
                ");
                $stmtItems->execute($lessonIds);
                while ($it = $stmtItems->fetch(PDO::FETCH_ASSOC)) {
                    $lid = (int)$it['lesson_id'];
                    if ($it['type'] === 'text') {
                        $plain = trim(preg_replace('/\s+/', ' ', strip_tags((string)$it['content'])));
                        if ($plain !== '') {
                            $itemsByLesson[$lid][] = $plain;
                        }
                    }
                }
            }

            $lowerQ = function_exists('mb_strtolower') ? mb_strtolower($questionText, 'UTF-8') : strtolower($questionText);
            $tokens = array_filter(preg_split('/[\s,\.\?\!\:\;\(\)]+/', $lowerQ), function ($t) {
                $len = function_exists('mb_strlen') ? mb_strlen($t, 'UTF-8') : strlen($t);
                return $len >= 2;
            });

            $scoredLessons = [];
            $syllabusLines = [];
            foreach ($lessons as $idx => $l) {
                $lid = (int)$l['lesson_id'];
                $syllabusLines[] = ($idx + 1) . ". [{$l['part_title']} > {$l['chapter_title']}] {$l['lesson_title']}";
                $textJoined = isset($itemsByLesson[$lid]) ? implode("\n", $itemsByLesson[$lid]) : '';
                $haystack = function_exists('mb_strtolower') ? mb_strtolower($l['lesson_title'] . ' ' . $textJoined, 'UTF-8') : strtolower($l['lesson_title'] . ' ' . $textJoined);
                $score = 0;
                foreach ($tokens as $tok) {
                    if (strpos($haystack, $tok) !== false) {
                        $score += 1;
                    }
                }
                if ($textJoined !== '') {
                    $scoredLessons[] = [
                        'lesson_title' => $l['lesson_title'],
                        'score' => $score,
                        'order' => $idx,
                        'text' => $textJoined
                    ];
                }
            }

            usort($scoredLessons, function ($a, $b) {
                if ($a['score'] !== $b['score']) {
                    return $b['score'] <=> $a['score'];
                }
                return $a['order'] <=> $b['order'];
            });

            $excerpts = [];
            $totalChars = 0;
            foreach (array_slice($scoredLessons, 0, 5) as $sl) {
                $chunk = function_exists('mb_substr') ? mb_substr($sl['text'], 0, 850, 'UTF-8') : substr($sl['text'], 0, 850);
                if ($totalChars + strlen($chunk) > 3800) {
                    break;
                }
                $excerpts[] = ['lesson' => $sl['lesson_title'], 'content' => $chunk];
                $totalChars += strlen($chunk);
            }

            $descPlain = trim(preg_replace('/\s+/', ' ', strip_tags((string)($course['description'] ?? ''))));
            return [
                'course_id' => (int)$course['id'],
                'title' => (string)$course['title'],
                'slug' => (string)$course['slug'],
                'price' => (int)$course['price'],
                'url' => (defined('APP_URL') ? rtrim(APP_URL, '/') : 'https://ntkntk.com') . '/course?slug=' . $course['slug'],
                'description' => function_exists('mb_substr') ? mb_substr($descPlain, 0, 500, 'UTF-8') : substr($descPlain, 0, 500),
                'total_lessons' => count($lessons),
                'syllabus' => array_slice($syllabusLines, 0, 35),
                'relevant_lesson_excerpts' => $excerpts
            ];
        } catch (Throwable $e) {
            error_log('AiSupportHelper getCourseLessonContext error: ' . $e->getMessage());
            return null;
        }
    }

    private static function callGeminiClassifier(array $kb, array $coursesCatalog, $courseLessonCtx, array $history, $customerName, $messageText) {
        $apiKey = defined('GEMINI_API_KEY') ? trim((string)GEMINI_API_KEY) : '';
        if ($apiKey === '') {
            $envKey = getenv('GEMINI_API_KEY');
            $apiKey = $envKey !== false ? trim((string)$envKey) : '';
        }
        if ($apiKey === '' || !function_exists('curl_init')) {
            return null;
        }

        $kbJson = json_encode($kb, JSON_UNESCAPED_UNICODE);
        $compactCourses = array_map(function ($c) {
            return [
                'id' => $c['id'],
                'title' => $c['title'],
                'price' => $c['price'],
                'total_lessons' => $c['total_lessons'],
                'is_offline' => $c['is_offline'],
                'url' => $c['url']
            ];
        }, array_slice($coursesCatalog, 0, 28));
        $coursesJson = json_encode($compactCourses, JSON_UNESCAPED_UNICODE);

        $historyText = '';
        foreach ($history as $m) {
            $who = !empty($m['sender_name']) ? $m['sender_name'] : 'Khách';
            $historyText .= "- {$who}: " . trim((string)($m['message_text'] ?? '')) . "\n";
        }

        if ($courseLessonCtx) {
            $courseCtxJson = json_encode($courseLessonCtx, JSON_UNESCAPED_UNICODE);
            $cid = (int)$courseLessonCtx['course_id'];
            $prompt = "Bạn là Trợ Lý Gia Sư AI 24/7 của Trung tâm NTKNTK (Thầy Nguyễn Minh Tuấn), đang hỗ trợ học viên trong khóa học #{$cid}: \"{$courseLessonCtx['title']}\".\n"
                . "Nhiệm vụ:\n"
                . "1. Dựa vào NỘI DUNG & ĐỀ CƯƠNG KHÓA HỌC bên dưới để giải đáp rõ ràng, dễ hiểu bằng tiếng Việt (is_hard_case=false, category='lesson_qa', product_code='COURSE_{$cid}') cho các câu hỏi về nội dung bài học, khái niệm, công thức, các bước thực hành, cấu trúc bài giảng.\n"
                . "2. Đánh dấu is_hard_case=true (product_code='COURSE_{$cid}') khi:\n"
                . "   - Học viên nhờ chấm/sửa bài tập nộp riêng, lỗi file thực hành cá nhân.\n"
                . "   - Báo lỗi kỹ thuật phòng học (video không phát, thiếu tài liệu đính kèm, lỗi bài kiểm tra, chưa mở được bài học).\n"
                . "   - Câu hỏi nâng cao nằm ngoài nội dung bài học hiện có mà bạn không chắc chắn.\n"
                . "   - Khi is_hard_case=true, trong 'reply' hãy trấn an lịch sự: xác nhận đã ghi nhận chi tiết câu hỏi/bài làm và chuyển ngay cho Thầy Nguyễn Minh Tuấn kiểm tra, phản hồi sớm nhất tại đây (cần gấp nhắn Zalo 0979 875 712).\n\n"
                . "CHI TIẾT KHÓA HỌC & BÀI HỌC:\n{$courseCtxJson}\n\n"
                . "LỊCH SỬ GẦN ĐÂY:\n{$historyText}\n"
                . "CÂU HỎI TỪ HỌC VIÊN ({$customerName}):\n{$messageText}\n\n"
                . "Trả về DUY NHẤT JSON hợp lệ gồm: reply (string), is_hard_case (boolean), category (string: lesson_qa|lesson_hard|bug|course_consult), product_code (string: COURSE_{$cid}), reason (string ngắn gọn).";
        } else {
            $prompt = "Bạn là Trợ Lý Tư Vấn & CSKH Tầng 1 trực 24/7 của Trung tâm NTKNTK (Thầy Nguyễn Minh Tuấn).\n"
                . "Nhiệm vụ:\n"
                . "1. Dựa vào KHO TRI THỨC PHẦN MỀM và DANH SÁCH KHÓA HỌC LIVE bên dưới để trả lời thân thiện, ngắn gọn, chính xác bằng tiếng Việt.\n"
                . "2. Chỉ trả lời trực tiếp (is_hard_case=false) với các câu hỏi rõ ràng về:\n"
                . "   - Phần mềm: giá bán, tính năng, link tải dùng thử 7 ngày, VietQR nhận key 3 giây, cài đặt cơ bản.\n"
                . "   - Khóa học: học phí, số bài học, giới thiệu khóa phù hợp, link xem chi tiết & đăng ký (/course?slug=...).\n"
                . "3. Đánh dấu is_hard_case=true nếu:\n"
                . "   - Khách gặp lỗi kỹ thuật sâu (crash, lỗi mạng LAN, không mở được app, lỗi kích hoạt), đã chuyển khoản chưa thấy key/chưa mở lớp.\n"
                . "   - Yêu cầu sửa tính năng riêng, xin báo giá/hóa đơn/ưu đãi nhóm/trường học, hỏi lịch khai giảng lớp offline cụ thể, phàn nàn/hoàn tiền, hoặc hỏi sâu nội dung bài học chưa rõ khóa nào.\n"
                . "   - Khi is_hard_case=true, trong 'reply' hãy trấn an lịch sự: xác nhận đã ghi nhận thông tin chi tiết và chuyển ngay vào hàng đợi ưu tiên để bộ phận kỹ thuật / Thầy Nguyễn Minh Tuấn kiểm tra và phản hồi sớm nhất (kèm Zalo hỗ trợ gấp 0979 875 712).\n\n"
                . "KHO TRI THỨC PHẦN MỀM:\n{$kbJson}\n\n"
                . "DANH SÁCH KHÓA HỌC LIVE:\n{$coursesJson}\n\n"
                . "LỊCH SỬ GẦN ĐÂY:\n{$historyText}\n"
                . "TIN NHẮN MỚI TỪ KHÁCH ({$customerName}):\n{$messageText}\n\n"
                . "Trả về DUY NHẤT JSON hợp lệ gồm các khóa: reply (string), is_hard_case (boolean), category (string: pricing|trial|install|course_info|course_consult|payment_issue|bug|custom_request|complaint|general), product_code (string: SP01|SP02|COMBO_EDU|SP03|SP04|SP04_PRO|SP04_GROUP5|SP04_GROUP10|COURSE_<id>|GENERAL), reason (string ngắn gọn lý do phân loại).";
        }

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

    private static function fallbackAnalyze(array $kb, array $coursesCatalog, $courseLessonCtx, $messageText, $courseId = 0) {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($messageText, 'UTF-8') : strtolower($messageText);
        if ($courseId > 0 && $courseLessonCtx) {
            return [
                'reply' => "Dạ em đã ghi nhận câu hỏi của bạn trong khóa học \"{$courseLessonCtx['title']}\" và chuyển ngay tới Thầy Nguyễn Minh Tuấn để giải đáp chi tiết cho bạn ạ (cần gấp vui lòng nhắn Zalo 0979 875 712).",
                'is_hard_case' => true,
                'category' => 'lesson_hard',
                'product_code' => 'COURSE_' . (int)$courseId,
                'reason' => 'Fallback chuyển câu hỏi bài học về Tầng 2.'
            ];
        }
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
