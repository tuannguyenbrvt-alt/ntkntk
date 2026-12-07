<?php
// controllers/WebmasterApiController.php

class WebmasterApiController extends Controller {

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

    private function getOrCreateAiAuthor($db) {
        $authorUsername = 'N_M_T_AI';
        $stmtUser = $db->prepare("SELECT id FROM users WHERE username = ?");
        $stmtUser->execute([$authorUsername]);
        $user = $stmtUser->fetch();
        if ($user) {
            return (int)$user['id'];
        }
        $randomPassword = bin2hex(random_bytes(8));
        $hashedPassword = password_hash($randomPassword, PASSWORD_DEFAULT);
        $stmtCreateUser = $db->prepare("INSERT INTO users (username, password, email, full_name, role) VALUES (?, ?, ?, ?, ?)");
        $stmtCreateUser->execute([$authorUsername, $hashedPassword, 'nmt_ai@ntkntk.com', 'Trợ Lý Viết Bài AI', 'admin']);
        return (int)$db->lastInsertId();
    }

    private function saveBase64Thumbnail($base64Data, $relativeFolder) {
        if (empty($base64Data)) {
            return null;
        }
        $absFolder = ROOT_PATH . '/' . trim($relativeFolder, '/') . '/';
        if (!is_dir($absFolder)) {
            mkdir($absFolder, 0755, true);
        }
        $imageType = 'jpg';
        if (preg_match('/^data:image\/(\w+);base64,/', $base64Data, $m)) {
            $imageType = strtolower($m[1]);
            if ($imageType === 'jpeg') {
                $imageType = 'jpg';
            }
            $base64Data = substr($base64Data, strpos($base64Data, ',') + 1);
        }
        if (!in_array($imageType, ['jpg', 'png', 'webp', 'gif'])) {
            $imageType = 'jpg';
        }
        $decoded = base64_decode($base64Data);
        if ($decoded === false || strlen($decoded) < 100) {
            return null;
        }
        $filename = uniqid('wm_') . '-' . time() . '.' . $imageType;
        if (file_put_contents($absFolder . $filename, $decoded)) {
            return trim($relativeFolder, '/') . '/' . $filename;
        }
        return null;
    }

    /**
     * GET /api/webmaster/posts
     */
    public function listPosts() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->authenticate()) {
            return;
        }
        $q = trim($_GET['q'] ?? '');
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
        $missingThumb = !empty($_GET['missing_thumbnail']) && $_GET['missing_thumbnail'] !== '0';

        try {
            $db = Database::getInstance()->getConnection();
            $where = [];
            $params = [];
            if ($q !== '') {
                $where[] = "(title LIKE ? OR slug LIKE ?)";
                $params[] = '%' . $q . '%';
                $params[] = '%' . $q . '%';
            }
            if ($missingThumb) {
                $where[] = "(thumbnail IS NULL OR TRIM(thumbnail) = '')";
            }
            $sql = "SELECT id, title, slug, status, type, thumbnail, is_pinned, created_at FROM posts";
            if (!empty($where)) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }
            $sql .= " ORDER BY id DESC LIMIT " . $limit;
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as &$r) {
                $r['url'] = APP_URL . '/post?slug=' . $r['slug'];
                $r['thumbnail_url'] = !empty($r['thumbnail']) ? (APP_URL . '/' . ltrim($r['thumbnail'], '/')) : null;
            }

            echo json_encode([
                'ok' => true,
                'count' => count($rows),
                'posts' => $rows,
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/webmaster/courses/create
     */
    public function createCourse() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $title = trim((string)($input['title'] ?? ''));
        if ($title === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Thiếu tiêu đề khóa học (title).'], JSON_UNESCAPED_UNICODE);
            return;
        }

        require_once ROOT_PATH . '/helpers/SlugHelper.php';
        $rawSlug = trim((string)($input['slug'] ?? ''));
        $slug = SlugHelper::generate($rawSlug !== '' ? $rawSlug : $title);
        $description = (string)($input['description'] ?? '');
        $price = (int)($input['price'] ?? 0);
        $originalPrice = isset($input['original_price']) && $input['original_price'] !== '' && $input['original_price'] !== null
            ? (int)$input['original_price']
            : null;
        $status = in_array(($input['status'] ?? 'draft'), ['draft', 'published']) ? $input['status'] : 'draft';
        $isPinned = !empty($input['is_pinned']) ? 1 : 0;
        $allowComments = isset($input['allow_comments']) ? (!empty($input['allow_comments']) ? 1 : 0) : 1;
        $curriculum = isset($input['curriculum']) && is_array($input['curriculum']) ? $input['curriculum'] : [];

        try {
            $db = Database::getInstance()->getConnection();
            $stmtCheck = $db->prepare("SELECT id FROM courses WHERE slug = ?");
            $stmtCheck->execute([$slug]);
            if ($stmtCheck->fetch()) {
                $slug .= '-' . time();
            }

            $authorId = $this->getOrCreateAiAuthor($db);
            $thumbnailPath = $this->saveBase64Thumbnail($input['thumbnail_base64'] ?? '', 'uploads/courses');

            $db->beginTransaction();

            $stmtCourse = $db->prepare("
                INSERT INTO courses (title, slug, description, thumbnail, price, original_price, status, author_id, allow_comments, is_pinned)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtCourse->execute([
                $title,
                $slug,
                $description,
                $thumbnailPath,
                $price,
                $originalPrice,
                $status,
                $authorId,
                $allowComments,
                $isPinned,
            ]);
            $courseId = (int)$db->lastInsertId();

            $counts = ['parts' => 0, 'chapters' => 0, 'lessons' => 0, 'items' => 0];
            $partsList = isset($curriculum['parts']) && is_array($curriculum['parts']) ? $curriculum['parts'] : $curriculum;

            foreach ($partsList as $pIdx => $partData) {
                if (!is_array($partData)) continue;
                $partTitle = trim((string)($partData['title'] ?? ('Phần ' . ($pIdx + 1))));
                $stmtP = $db->prepare("INSERT INTO course_parts (course_id, title, sort_order) VALUES (?, ?, ?)");
                $stmtP->execute([$courseId, $partTitle, $pIdx + 1]);
                $partId = (int)$db->lastInsertId();
                $counts['parts']++;

                $chapters = isset($partData['chapters']) && is_array($partData['chapters']) ? $partData['chapters'] : [];
                foreach ($chapters as $cIdx => $chapData) {
                    if (!is_array($chapData)) continue;
                    $chapTitle = trim((string)($chapData['title'] ?? ('Chương ' . ($cIdx + 1))));
                    $stmtC = $db->prepare("INSERT INTO course_chapters (part_id, title, sort_order) VALUES (?, ?, ?)");
                    $stmtC->execute([$partId, $chapTitle, $cIdx + 1]);
                    $chapId = (int)$db->lastInsertId();
                    $counts['chapters']++;

                    $lessons = isset($chapData['lessons']) && is_array($chapData['lessons']) ? $chapData['lessons'] : [];
                    foreach ($lessons as $lIdx => $lesData) {
                        if (!is_array($lesData)) continue;
                        $lesTitle = trim((string)($lesData['title'] ?? ('Bài ' . ($lIdx + 1))));
                        $isPreview = !empty($lesData['is_free_preview']) ? 1 : 0;
                        $stmtL = $db->prepare("
                            INSERT INTO course_lessons (chapter_id, title, is_free_preview, allow_comments, sort_order)
                            VALUES (?, ?, ?, 1, ?)
                        ");
                        $stmtL->execute([$chapId, $lesTitle, $isPreview, $lIdx + 1]);
                        $lesId = (int)$db->lastInsertId();
                        $counts['lessons']++;

                        $items = isset($lesData['items']) && is_array($lesData['items']) ? $lesData['items'] : [];
                        foreach ($items as $iIdx => $itData) {
                            if (!is_array($itData)) continue;
                            $itType = trim((string)($itData['type'] ?? 'text'));
                            $itContent = (string)($itData['content'] ?? '');
                            if ($itContent === '') continue;
                            $stmtI = $db->prepare("INSERT INTO lesson_items (lesson_id, type, content, sort_order) VALUES (?, ?, ?, ?)");
                            $stmtI->execute([$lesId, $itType, $itContent, $iIdx + 1]);
                            $counts['items']++;
                        }
                    }
                }
            }

            $db->commit();

            echo json_encode([
                'ok' => true,
                'message' => 'Đã tạo khóa học mới thành công!',
                'course' => [
                    'id' => $courseId,
                    'title' => $title,
                    'slug' => $slug,
                    'url' => APP_URL . '/course?slug=' . $slug,
                    'status' => $status,
                    'price' => $price,
                    'thumbnail' => $thumbnailPath ? (APP_URL . '/' . $thumbnailPath) : null,
                ],
                'stats' => $counts,
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/webmaster/courses/update
     */
    public function updateCourse() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $courseId = (int)($input['id'] ?? 0);
        $slug = trim((string)($input['slug'] ?? ''));
        if ($courseId <= 0 && $slug === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Cần truyền id hoặc slug khóa học.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        try {
            $db = Database::getInstance()->getConnection();
            if ($courseId > 0) {
                $stmt = $db->prepare("SELECT * FROM courses WHERE id = ? LIMIT 1");
                $stmt->execute([$courseId]);
            } else {
                $stmt = $db->prepare("SELECT * FROM courses WHERE slug = ? LIMIT 1");
                $stmt->execute([$slug]);
            }
            $course = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$course) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Không tìm thấy khóa học.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $newTitle = !empty($input['title']) ? trim((string)$input['title']) : $course['title'];
            $newDesc = array_key_exists('description', $input) ? (string)$input['description'] : $course['description'];
            $newPrice = array_key_exists('price', $input) ? (int)$input['price'] : (int)$course['price'];
            $newStatus = isset($input['status']) && in_array($input['status'], ['draft', 'published']) ? $input['status'] : $course['status'];
            $newPinned = array_key_exists('is_pinned', $input) ? (!empty($input['is_pinned']) ? 1 : 0) : (int)$course['is_pinned'];
            $newThumb = $course['thumbnail'];
            if (!empty($input['thumbnail_base64'])) {
                $savedThumb = $this->saveBase64Thumbnail($input['thumbnail_base64'], 'uploads/courses');
                if ($savedThumb) {
                    $newThumb = $savedThumb;
                }
            }

            $up = $db->prepare("
                UPDATE courses
                SET title = ?, description = ?, thumbnail = ?, price = ?, status = ?, is_pinned = ?
                WHERE id = ?
            ");
            $up->execute([$newTitle, $newDesc, $newThumb, $newPrice, $newStatus, $newPinned, (int)$course['id']]);

            echo json_encode([
                'ok' => true,
                'message' => 'Đã cập nhật khóa học!',
                'course' => [
                    'id' => (int)$course['id'],
                    'title' => $newTitle,
                    'slug' => $course['slug'],
                    'url' => APP_URL . '/course?slug=' . $course['slug'],
                    'status' => $newStatus,
                    'price' => $newPrice,
                    'thumbnail' => $newThumb ? (APP_URL . '/' . $newThumb) : null,
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/webmaster/courses/structure/add
     * target: 'part' | 'chapter' | 'lesson' | 'item'
     */
    public function addCourseStructure() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $target = strtolower(trim((string)($input['target'] ?? 'lesson')));
        try {
            $db = Database::getInstance()->getConnection();
            $db->beginTransaction();

            if ($target === 'part') {
                $courseId = (int)($input['course_id'] ?? 0);
                $title = trim((string)($input['title'] ?? ''));
                if ($courseId <= 0 || $title === '') {
                    throw new Exception('Thiếu course_id hoặc title cho phần học.');
                }
                $ord = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM course_parts WHERE course_id = " . $courseId)->fetchColumn() + 1;
                $stmt = $db->prepare("INSERT INTO course_parts (course_id, title, sort_order) VALUES (?, ?, ?)");
                $stmt->execute([$courseId, $title, $ord]);
                $id = (int)$db->lastInsertId();
                $db->commit();
                echo json_encode(['ok' => true, 'target' => 'part', 'id' => $id, 'title' => $title], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($target === 'chapter') {
                $partId = (int)($input['part_id'] ?? 0);
                $title = trim((string)($input['title'] ?? ''));
                if ($partId <= 0 || $title === '') {
                    throw new Exception('Thiếu part_id hoặc title cho chương học.');
                }
                $ord = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM course_chapters WHERE part_id = " . $partId)->fetchColumn() + 1;
                $stmt = $db->prepare("INSERT INTO course_chapters (part_id, title, sort_order) VALUES (?, ?, ?)");
                $stmt->execute([$partId, $title, $ord]);
                $id = (int)$db->lastInsertId();
                $db->commit();
                echo json_encode(['ok' => true, 'target' => 'chapter', 'id' => $id, 'title' => $title], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($target === 'lesson') {
                $chapterId = (int)($input['chapter_id'] ?? 0);
                $title = trim((string)($input['title'] ?? ''));
                if ($chapterId <= 0 || $title === '') {
                    throw new Exception('Thiếu chapter_id hoặc title cho bài học.');
                }
                $isPreview = !empty($input['is_free_preview']) ? 1 : 0;
                $ord = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM course_lessons WHERE chapter_id = " . $chapterId)->fetchColumn() + 1;
                $stmt = $db->prepare("INSERT INTO course_lessons (chapter_id, title, is_free_preview, allow_comments, sort_order) VALUES (?, ?, ?, 1, ?)");
                $stmt->execute([$chapterId, $title, $isPreview, $ord]);
                $lessonId = (int)$db->lastInsertId();

                $items = isset($input['items']) && is_array($input['items']) ? $input['items'] : [];
                $itemsCreated = 0;
                foreach ($items as $idx => $it) {
                    if (!is_array($it)) continue;
                    $itType = trim((string)($it['type'] ?? 'text'));
                    $itContent = (string)($it['content'] ?? '');
                    if ($itContent === '') continue;
                    $stmtI = $db->prepare("INSERT INTO lesson_items (lesson_id, type, content, sort_order) VALUES (?, ?, ?, ?)");
                    $stmtI->execute([$lessonId, $itType, $itContent, $idx + 1]);
                    $itemsCreated++;
                }

                $db->commit();
                echo json_encode([
                    'ok' => true,
                    'target' => 'lesson',
                    'id' => $lessonId,
                    'title' => $title,
                    'items_created' => $itemsCreated,
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($target === 'item') {
                $lessonId = (int)($input['lesson_id'] ?? 0);
                $itType = trim((string)($input['type'] ?? 'text'));
                $itContent = (string)($input['content'] ?? '');
                if ($lessonId <= 0 || $itContent === '') {
                    throw new Exception('Thiếu lesson_id hoặc content cho nội dung bài học.');
                }
                if (!in_array($itType, ['text', 'video', 'youtube', 'html'])) {
                    $itType = 'text';
                }
                $stmtOrd = $db->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM lesson_items WHERE lesson_id = ?");
                $stmtOrd->execute([$lessonId]);
                $ord = (int)$stmtOrd->fetchColumn() + 1;

                $stmtI = $db->prepare("INSERT INTO lesson_items (lesson_id, type, content, sort_order) VALUES (?, ?, ?, ?)");
                $stmtI->execute([$lessonId, $itType, $itContent, $ord]);
                $itemId = (int)$db->lastInsertId();
                $db->commit();
                echo json_encode(['ok' => true, 'target' => 'item', 'id' => $itemId, 'lesson_id' => $lessonId, 'type' => $itType], JSON_UNESCAPED_UNICODE);
                return;
            }

            throw new Exception("target không hợp lệ: {$target}");
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/webmaster/assignments/create
     */
    public function createAssignment() {
        header('Content-Type: application/json; charset=utf-8');
        $input = $this->readInput();
        if (!$this->authenticate($input)) {
            return;
        }

        $courseId = (int)($input['course_id'] ?? 0);
        $lessonId = (int)($input['lesson_id'] ?? 0);
        $title = trim((string)($input['title'] ?? ''));
        $description = (string)($input['description'] ?? '');
        $type = in_array(($input['type'] ?? 'essay'), ['essay', 'file']) ? $input['type'] : 'essay';
        $maxScore = isset($input['max_score']) ? (float)$input['max_score'] : 10.0;
        $dueDate = !empty($input['due_date']) ? trim((string)$input['due_date']) : null;
        $folderId = !empty($input['drive_folder_id']) ? trim((string)$input['drive_folder_id']) : null;

        if ($lessonId <= 0 || $title === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Thiếu lesson_id hoặc tiêu đề bài tập (title).'], JSON_UNESCAPED_UNICODE);
            return;
        }

        try {
            $db = Database::getInstance()->getConnection();

            if ($courseId > 0) {
                $chk = $db->prepare("
                    SELECT cl.id
                    FROM course_lessons cl
                    JOIN course_chapters cc ON cl.chapter_id = cc.id
                    JOIN course_parts cp ON cc.part_id = cp.id
                    WHERE cl.id = ? AND cp.course_id = ?
                ");
                $chk->execute([$lessonId, $courseId]);
                if (!$chk->fetch()) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => "Bài học ID {$lessonId} không thuộc khóa học ID {$courseId}."], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            $db->beginTransaction();

            $stmtA = $db->prepare("
                INSERT INTO assignments (lesson_id, title, description, type, max_score, due_date, drive_folder_id)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtA->execute([$lessonId, $title, $description, $type, $maxScore, $dueDate, $folderId]);
            $asgnId = (int)$db->lastInsertId();

            $stmtOrd = $db->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM lesson_items WHERE lesson_id = ?");
            $stmtOrd->execute([$lessonId]);
            $ord = (int)$stmtOrd->fetchColumn() + 1;

            $itemType = ($type === 'essay') ? 'assignment_essay' : 'assignment_file';
            $stmtItem = $db->prepare("INSERT INTO lesson_items (lesson_id, type, content, sort_order) VALUES (?, ?, ?, ?)");
            $stmtItem->execute([$lessonId, $itemType, $asgnId, $ord]);

            $db->commit();

            echo json_encode([
                'ok' => true,
                'message' => 'Đã tạo bài tập và gắn vào bài học thành công!',
                'assignment_id' => $asgnId,
                'lesson_id' => $lessonId,
                'title' => $title,
                'type' => $type,
                'max_score' => $maxScore,
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}
