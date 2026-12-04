<?php
session_start();

require_once __DIR__ . "/config/database.php";

// Revoke this browser's persistent Remember Me token, if one exists.
$cookie_name = "easehome_remember";

if (!empty($_COOKIE[$cookie_name])) {
    $parts = explode(":", $_COOKIE[$cookie_name], 2);
    $selector = $parts[0] ?? "";

    if (preg_match('/^[a-f0-9]{24}$/', $selector)) {
        $stmt = $conn->prepare("DELETE FROM remember_tokens WHERE selector = ?");

        if ($stmt) {
            $stmt->bind_param("s", $selector);
            $stmt->execute();
            $stmt->close();
        }
    }
}

// Expire the persistent cookie using the same project path.
$is_https = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off");
$cookie_path = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"])), "/");

if ($cookie_path === "" || $cookie_path === ".") {
    $cookie_path = "/";
} else {
    $cookie_path .= "/";
}

setcookie($cookie_name, "", [
    "expires" => time() - 3600,
    "path" => $cookie_path,
    "secure" => $is_https,
    "httponly" => true,
    "samesite" => "Lax"
]);

unset($_COOKIE[$cookie_name]);

// Clear all session variables and destroy the current session.
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), "", [
        "expires" => time() - 42000,
        "path" => $params["path"],
        "domain" => $params["domain"],
        "secure" => $params["secure"],
        "httponly" => $params["httponly"],
        "samesite" => "Lax"
    ]);
}
session_destroy();

$conn->close();

header("Location: login.php?logout=success");
exit();
?>