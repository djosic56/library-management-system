<?php

namespace App\Helpers;

use App\Database\Database;
use App\Logging\Logger;
use PDOException;

/**
 * Log Helper
 * User action logging
 */
class LogHelper
{
    /**
     * Write a user action to the database; throws when it fails, so that a transaction can include it
     */
    public static function recordAction(int $userId, string $action, string $ip, ?string $details = null): void
    {
        $stmt = Database::getInstance()->getConnection()
            ->prepare("INSERT INTO user_log (user_id, action, ip, details) VALUES (?, ?, ?, ?)");
        $stmt->execute([$userId, $action, $ip, $details]);
    }

    /**
     * Log user action; a failure never stops the action itself
     */
    public static function logAction(int $userId, string $action, string $ip, ?string $details = null): void
    {
        try {
            self::recordAction($userId, $action, $ip, $details);

            // Also log to application log
            Logger::info("User action: {$action}", [
                'user_id' => $userId,
                'ip' => $ip,
                'details' => $details
            ]);
        } catch (PDOException $e) {
            Logger::error("Failed to log action to database: " . $e->getMessage(), [
                'user_id' => $userId,
                'action' => $action
            ]);
        }
    }
}
