<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Services\CustomerNotificationService;

final class NotificationController extends Controller
{
    public function markRead(int $id): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $unread = CustomerNotificationService::markRead($this->db, (int)$cid, $id);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => true,
            'notification_id' => $id,
            'unread_count' => $unread,
            'csrf_token' => CSRF::token(),
        ]);
        exit;
    }

    public function markAllRead(): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        CustomerNotificationService::markAllRead($this->db, (int)$cid);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => true,
            'unread_count' => 0,
            'csrf_token' => CSRF::token(),
        ]);
        exit;
    }
}
