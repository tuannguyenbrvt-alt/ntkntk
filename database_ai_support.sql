-- Bảng hàng đợi Ca Khó CSKH AI 2 Tầng (Giai đoạn B)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
