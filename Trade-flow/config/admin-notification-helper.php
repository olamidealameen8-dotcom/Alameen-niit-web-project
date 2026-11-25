<?php
// Centralized Admin Notification Helper for TradeFlow

function ensureAdminNotificationsTable($conn) {
    $createTableQuery = "CREATE TABLE IF NOT EXISTS `admin_notifications` (
      `id` INT AUTO_INCREMENT PRIMARY KEY,
      `notification_id` VARCHAR(50) NOT NULL UNIQUE,
      `type` ENUM('order', 'stock_out', 'stock_low', 'user', 'support') NOT NULL,
      `category` ENUM('orders', 'stock', 'users', 'support') NOT NULL,
      `title` VARCHAR(255) NOT NULL,
      `message` TEXT NOT NULL,
      `severity` ENUM('info', 'warning', 'danger', 'success') DEFAULT 'info',
      `entity_id` VARCHAR(100) NULL COMMENT 'order_id, product_id, customer_id, or ticket_id',
      `action_link` VARCHAR(255) NOT NULL,
      `action_text` VARCHAR(50) NOT NULL DEFAULT 'View Details',
      `is_read` TINYINT(1) DEFAULT 0,
      `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
      INDEX `idx_category` (`category`),
      INDEX `idx_is_read` (`is_read`),
      INDEX `idx_created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    @mysqli_query($conn, $createTableQuery);
}

function createAdminNotification($conn, $type, $category, $title, $message, $severity = 'info', $entityId = null, $actionLink = '', $actionText = 'View Details') {
    ensureAdminNotificationsTable($conn);

    $notificationId = 'NOTIF-' . strtoupper(substr($type, 0, 3)) . '-' . time() . '-' . rand(10, 99);
    $safeNotifId = mysqli_real_escape_string($conn, $notificationId);
    $safeType = mysqli_real_escape_string($conn, $type);
    $safeCat = mysqli_real_escape_string($conn, $category);
    $safeTitle = mysqli_real_escape_string($conn, $title);
    $safeMsg = mysqli_real_escape_string($conn, $message);
    $safeSeverity = mysqli_real_escape_string($conn, $severity);
    $safeEntityId = !empty($entityId) ? "'" . mysqli_real_escape_string($conn, $entityId) . "'" : "NULL";
    $safeLink = mysqli_real_escape_string($conn, $actionLink);
    $safeText = mysqli_real_escape_string($conn, $actionText);

    $sql = "INSERT INTO `admin_notifications` 
        (`notification_id`, `type`, `category`, `title`, `message`, `severity`, `entity_id`, `action_link`, `action_text`, `is_read`, `created_at`) 
        VALUES 
        ('$safeNotifId', '$safeType', '$safeCat', '$safeTitle', '$safeMsg', '$safeSeverity', $safeEntityId, '$safeLink', '$safeText', 0, NOW())";

    return mysqli_query($conn, $sql);
}

function formatNotificationTimeAgo($datetime) {
    $time = strtotime($datetime);
    if (!$time) return 'Recently';

    $diff = time() - $time;

    if ($diff < 60) {
        return 'Just now';
    } elseif ($diff < 3600) {
        $mins = max(1, floor($diff / 60));
        return $mins . ($mins == 1 ? ' minute ago' : ' minutes ago');
    } elseif ($diff < 86400) {
        $hours = floor($diff / 3600);
        return $hours . ($hours == 1 ? ' hour ago' : ' hours ago');
    } elseif ($diff < 172800) {
        return 'Yesterday';
    } elseif ($diff < 604800) {
        $days = floor($diff / 86400);
        return $days . ' days ago';
    } else {
        return date("M j, Y", $time);
    }
}
?>
