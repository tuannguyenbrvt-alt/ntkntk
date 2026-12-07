<?php
require_once ROOT_PATH . '/helpers/AiSupportHelper.php';

/**
 * AiSupportApiController - API đồng bộ 2 tầng giữa hosting ntkntk.com và AI Company OS (máy cá nhân)
 */
class AiSupportApiController extends Controller {

    private function readInput() {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            $decoded = json_decode((string)$raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return $_POST;
    }

    private function authenticate(array $inputData = []) {
        $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? ($inputData['api_key'] ?? ''));
        if (empty($apiKey) || $apiKey !== API_SECRET_KEY) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'error' => 'Xác thực không hợp lệ. API Key không chính xác.'
            ], JSON_UNESCAPED_UNICODE);
            return false;
        }
        return true;
    }

    public function health() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->authenticate()) {
            return;
        }

        $db = Database::getInstance()->getConnection();
        AiSupportHelper::ensureSchema($db);

        $pending = (int)$db->query("SELECT COUNT(*) FROM ai_escalation_queue WHERE status = 'pending'")->fetchColumn();
        $resolved = (int)$db->query("SELECT COUNT(*) FROM ai_escalation_queue WHERE status = 'resolved'")->fetchColumn();

        $geminiKey = defined('GEMINI_API_KEY') ? trim((string)GEMINI_API_KEY) : '';
        if ($geminiKey === '') {
            $envKey = getenv('GEMINI_API_KEY');
            $geminiKey = $envKey !== false ? trim((string)$envKey) : '';
        }

        echo json_encode([
            'ok' => true,
            'ai_support_enabled' => defined('AI_SUPPORT_ENABLED') ? (bool)AI_SUPPORT_ENABLED : true,
            'gemini_configured' => $geminiKey !== '',
            'pending_escalations' => $pending,
            'resolved_escalations' => $resolved
        ], JSON_UNESCAPED_UNICODE);
    }

    public function queue() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->authenticate()) {
            return;
        }

        $status = $_GET['status'] ?? 'pending';
        if (!in_array($status, ['pending', 'in_progress', 'resolved', 'dismissed', 'all'], true)) {
            $status = 'pending';
        }
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

        $db = Database::getInstance()->getConnection();
        AiSupportHelper::ensureSchema($db);

        if ($status === 'all') {
            $stmt = $db->prepare("SELECT * FROM ai_escalation_queue ORDER BY id DESC LIMIT {$limit}");
            $stmt->execute();
        } else {
            $stmt = $db->prepare("SELECT * FROM ai_escalation_queue WHERE status = ? ORDER BY id ASC LIMIT {$limit}");
            $stmt->execute([$status]);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($rows as &$row) {
            $threadId = (int)($row['thread_id'] ?? 0);
            $messages = [];
            if ($threadId > 0) {
                $stmtM = $db->prepare("
                    SELECT id, sender_id, sender_name, message_text, created_at
                    FROM chat_messages
                    WHERE thread_id = ? AND is_recalled = 0
                    ORDER BY id DESC
                    LIMIT 8
                ");
                $stmtM->execute([$threadId]);
                $messages = array_reverse($stmtM->fetchAll(PDO::FETCH_ASSOC) ?: []);
            }
            $row['messages'] = $messages;

            $orders = [];
            $phone = trim((string)($row['customer_phone'] ?? ''));
            if ($phone !== '') {
                try {
                    $stmtO = $db->prepare("
                        SELECT order_code, product_code, amount, status, created_at
                        FROM software_orders
                        WHERE buyer_contact = ?
                        ORDER BY id DESC
                        LIMIT 5
                    ");
                    $stmtO->execute([$phone]);
                    $orders = $stmtO->fetchAll(PDO::FETCH_ASSOC) ?: [];
                } catch (Throwable $e) {
                    $orders = [];
                }
            }
            $row['orders'] = $orders;
        }
        unset($row);

        echo json_encode([
            'ok' => true,
            'count' => count($rows),
            'items' => $rows
        ], JSON_UNESCAPED_UNICODE);
    }

    public function resolve() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $escalationId = (int)($input['escalation_id'] ?? 0);
        $replyText = trim((string)($input['reply_text'] ?? ''));
        $internalNote = trim((string)($input['internal_note'] ?? ''));

        if ($escalationId <= 0 || $replyText === '') {
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'error' => 'Thiếu escalation_id hoặc reply_text.'
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        $db = Database::getInstance()->getConnection();
        AiSupportHelper::ensureSchema($db);

        $stmtFind = $db->prepare("SELECT * FROM ai_escalation_queue WHERE id = ? LIMIT 1");
        $stmtFind->execute([$escalationId]);
        $esc = $stmtFind->fetch(PDO::FETCH_ASSOC);

        if (!$esc) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Không tìm thấy ca khó #' . $escalationId], JSON_UNESCAPED_UNICODE);
            return;
        }

        $threadId = (int)($esc['thread_id'] ?? 0);
        $messageInserted = false;
        if ($threadId > 0) {
            $aiUserId = AiSupportHelper::getOrCreateAiUserId($db);
            $stmtMsg = $db->prepare("
                INSERT INTO chat_messages (thread_id, sender_id, sender_name, message_text, is_read)
                VALUES (?, ?, 'Hỗ Trợ Kỹ Thuật NTKNTK', ?, 0)
            ");
            $stmtMsg->execute([$threadId, $aiUserId, $replyText]);
            $db->prepare("UPDATE chat_threads SET updated_at = NOW() WHERE id = ?")->execute([$threadId]);
            $messageInserted = true;
        }

        $stmtUpd = $db->prepare("
            UPDATE ai_escalation_queue
            SET status = 'resolved',
                resolved_reply = ?,
                internal_note = ?,
                resolved_at = NOW()
            WHERE id = ?
        ");
        $stmtUpd->execute([$replyText, $internalNote, $escalationId]);

        echo json_encode([
            'ok' => true,
            'escalation_id' => $escalationId,
            'thread_id' => $threadId,
            'message_inserted' => $messageInserted
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testTier1() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $message = trim((string)($input['message'] ?? ''));
        if ($message === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Thiếu nội dung message.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $customerName = trim((string)($input['customer_name'] ?? 'Khách Test'));
        $customerPhone = trim((string)($input['customer_phone'] ?? '0900000000'));
        $saveToDb = !empty($input['save_to_db']);
        $courseId = (int)($input['course_id'] ?? 0);

        $db = Database::getInstance()->getConnection();
        $res = AiSupportHelper::analyzeAndReply($db, 0, $customerName, $customerPhone, $message, $saveToDb, $courseId);

        echo json_encode([
            'ok' => true,
            'result' => $res
        ], JSON_UNESCAPED_UNICODE);
    }

    public function courseCatalog() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->authenticate()) {
            return;
        }

        $db = Database::getInstance()->getConnection();
        $courseId = (int)($_GET['course_id'] ?? 0);
        $includeLessons = !empty($_GET['include_lessons']);
        if ($courseId > 0 && $includeLessons) {
            $question = trim((string)($_GET['question'] ?? ''));
            $detail = AiSupportHelper::getCourseLessonContext($db, $courseId, $question);
            if (!$detail) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Không tìm thấy khóa học #' . $courseId], JSON_UNESCAPED_UNICODE);
                return;
            }
            echo json_encode(['ok' => true, 'course' => $detail], JSON_UNESCAPED_UNICODE);
            return;
        }

        $limit = max(1, min(60, (int)($_GET['limit'] ?? 40)));
        $courses = AiSupportHelper::getPublishedCoursesSummary($db, $limit);
        echo json_encode([
            'ok' => true,
            'count' => count($courses),
            'courses' => $courses
        ], JSON_UNESCAPED_UNICODE);
    }

    public function opsSummary() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->authenticate()) {
            return;
        }

        $days = max(1, min(90, (int)($_GET['days'] ?? 7)));
        $db = Database::getInstance()->getConnection();
        AiSupportHelper::ensureSchema($db);

        $softwareOrders = [
            'total_orders' => 0,
            'paid_orders' => 0,
            'pending_orders' => 0,
            'total_revenue_vnd' => 0,
            'recent_paid_orders' => 0,
            'recent_revenue_vnd' => 0,
            'top_products' => []
        ];
        try {
            $rowSw = $db->query("
                SELECT
                    COUNT(*) as total_orders,
                    SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as paid_orders,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
                    COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) as total_revenue
                FROM software_orders
            ")->fetch(PDO::FETCH_ASSOC);
            if ($rowSw) {
                $softwareOrders['total_orders'] = (int)$rowSw['total_orders'];
                $softwareOrders['paid_orders'] = (int)$rowSw['paid_orders'];
                $softwareOrders['pending_orders'] = (int)$rowSw['pending_orders'];
                $softwareOrders['total_revenue_vnd'] = (int)$rowSw['total_revenue'];
            }
            $stmtSwRecent = $db->prepare("
                SELECT
                    COUNT(*) as recent_paid,
                    COALESCE(SUM(amount), 0) as recent_rev
                FROM software_orders
                WHERE status = 'paid' AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            ");
            $stmtSwRecent->execute([$days]);
            $rowSwRec = $stmtSwRecent->fetch(PDO::FETCH_ASSOC);
            if ($rowSwRec) {
                $softwareOrders['recent_paid_orders'] = (int)$rowSwRec['recent_paid'];
                $softwareOrders['recent_revenue_vnd'] = (int)$rowSwRec['recent_rev'];
            }
            $topSw = $db->query("
                SELECT product_code, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as rev
                FROM software_orders
                WHERE status = 'paid'
                GROUP BY product_code
                ORDER BY rev DESC
                LIMIT 5
            ")->fetchAll(PDO::FETCH_ASSOC);
            $softwareOrders['top_products'] = $topSw ?: [];
        } catch (Throwable $e) {
            $softwareOrders['note'] = 'software_orders chưa sẵn sàng';
        }

        $enrollments = [
            'active_total' => 0,
            'pending_total' => 0,
            'total_revenue_vnd' => 0,
            'recent_active' => 0,
            'recent_revenue_vnd' => 0
        ];
        try {
            $rowEn = $db->query("
                SELECT
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_total,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_total,
                    COALESCE(SUM(CASE WHEN status = 'active' THEN price_paid ELSE 0 END), 0) as total_rev
                FROM enrollments
            ")->fetch(PDO::FETCH_ASSOC);
            if ($rowEn) {
                $enrollments['active_total'] = (int)$rowEn['active_total'];
                $enrollments['pending_total'] = (int)$rowEn['pending_total'];
                $enrollments['total_revenue_vnd'] = (int)$rowEn['total_rev'];
            }
            $stmtEnRec = $db->prepare("
                SELECT
                    COUNT(*) as recent_active,
                    COALESCE(SUM(price_paid), 0) as recent_rev
                FROM enrollments
                WHERE status = 'active' AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            ");
            $stmtEnRec->execute([$days]);
            $rowEnRec = $stmtEnRec->fetch(PDO::FETCH_ASSOC);
            if ($rowEnRec) {
                $enrollments['recent_active'] = (int)$rowEnRec['recent_active'];
                $enrollments['recent_revenue_vnd'] = (int)$rowEnRec['recent_rev'];
            }
        } catch (Throwable $e) {
            $enrollments['note'] = 'enrollments chưa sẵn sàng';
        }

        $consultations = ['total' => 0, 'recent' => 0];
        try {
            $consultations['total'] = (int)$db->query("SELECT COUNT(*) FROM consultation_requests")->fetchColumn();
            $stmtC = $db->prepare("SELECT COUNT(*) FROM consultation_requests WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)");
            $stmtC->execute([$days]);
            $consultations['recent'] = (int)$stmtC->fetchColumn();
        } catch (Throwable $e) {
            // Optional table
        }

        $aiSupport = [
            'pending_escalations' => 0,
            'resolved_escalations' => 0,
            'top_categories' => []
        ];
        try {
            $aiSupport['pending_escalations'] = (int)$db->query("SELECT COUNT(*) FROM ai_escalation_queue WHERE status = 'pending'")->fetchColumn();
            $aiSupport['resolved_escalations'] = (int)$db->query("SELECT COUNT(*) FROM ai_escalation_queue WHERE status = 'resolved'")->fetchColumn();
            $cats = $db->query("
                SELECT category, product_code, COUNT(*) as cnt
                FROM ai_escalation_queue
                GROUP BY category, product_code
                ORDER BY cnt DESC
                LIMIT 5
            ")->fetchAll(PDO::FETCH_ASSOC);
            $aiSupport['top_categories'] = $cats ?: [];
        } catch (Throwable $e) {
            // Optional
        }

        $content = ['published_posts' => 0, 'published_courses' => 0];
        try {
            $content['published_posts'] = (int)$db->query("SELECT COUNT(*) FROM posts WHERE status = 'published'")->fetchColumn();
        } catch (Throwable $e) {}
        try {
            $content['published_courses'] = (int)$db->query("SELECT COUNT(*) FROM courses WHERE status = 'published'")->fetchColumn();
        } catch (Throwable $e) {}

        echo json_encode([
            'ok' => true,
            'days' => $days,
            'server_time' => date('Y-m-d H:i:s'),
            'software_orders' => $softwareOrders,
            'enrollments' => $enrollments,
            'consultations' => $consultations,
            'ai_support' => $aiSupport,
            'content' => $content
        ], JSON_UNESCAPED_UNICODE);
    }
}
