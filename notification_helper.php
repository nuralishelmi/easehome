
<?php

/**
 * Create a notification for a user.
 *
 * @param mysqli $conn
 * @param int $user_id
 * @param string $title
 * @param string $message
 * @param string $type
 * @param int|null $related_id
 *
 * @return bool
 */

function createNotification(
    $conn,
    $user_id,
    $title,
    $message,
    $type,
    $related_id = null
) {

    $sql = "
        INSERT INTO notifications
        (user_id, title, message, type, related_id)
        VALUES (?, ?, ?, ?, ?)
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param(
        "isssi",
        $user_id,
        $title,
        $message,
        $type,
        $related_id
    );

    $success = $stmt->execute();

    $stmt->close();

    return $success;
}


/**
 * Get unread notification count.
 */

function getUnreadNotificationCount($conn, $user_id) {

    $stmt = $conn->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = ?
        AND is_read = 0
    ");

    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param("i", $user_id);
    $stmt->execute();

    $count = (int)$stmt->get_result()->fetch_row()[0];

    $stmt->close();

    return $count;
}

?>
