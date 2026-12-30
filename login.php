<?php
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/db.php';

header("Content-Type: application/json; charset=utf-8");

if ($_SERVER["REQUEST_METHOD"] === "GET" && ($_GET["action"] ?? "") === "csrf") {
    json_out(true, "", ["csrf_token" => csrf_token()]);
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    json_out(false, "Invalid request", [], 405);
}

verify_state_change();
require_csrf();

$staff_id = trim((string)($_POST["staff_id"] ?? ""));
$password = (string)($_POST["password"] ?? "");
$requested_role = strtolower(trim((string)($_POST["role"] ?? "staff")));
if (!in_array($requested_role, ["admin", "staff"], true)) {
    $requested_role = "staff";
}

if ($staff_id === "" || $password === "") {
    json_out(false, "Staff ID and password are required", [], 422);
}

if (ar_rate_limit_check('staff_login', $staff_id)) {
    json_out(false, "Too many failed login attempts. Please try again after 15 minutes.", [], 429);
}

$stmt = $conn->prepare(
    "SELECT id, staff_id, name, password, role, status, photo
     FROM staff
     WHERE staff_id = ?
     LIMIT 1"
);

if (!$stmt) {
    json_out(false, "Staff table is not available. Please check the database setup.", [], 500);
}

$stmt->bind_param("s", $staff_id);
if (!$stmt->execute()) {
    $stmt->close();
    json_out(false, "Unable to read staff account from database.", [], 500);
}

$result = $stmt->get_result();
if ($result->num_rows === 0) {
    $stmt->close();
    ar_rate_limit_check('staff_login', $staff_id, true);
    json_out(false, "Invalid Staff ID or password", [], 401);
}

$staff = $result->fetch_assoc();
$stmt->close();

if (strtolower((string)$staff["status"]) !== "active") {
    json_out(false, "This staff account is inactive", [], 403);
}

if (strtolower((string)$staff["role"]) !== $requested_role) {
    ar_rate_limit_check('staff_login', $staff_id, true);
    json_out(false, $requested_role === "admin"
        ? "Invalid Admin ID or password"
        : "Invalid Staff ID or password", [], 401);
}

$password_ok = password_verify($password, (string)$staff["password"]);

if (!$password_ok && hash_equals((string)$staff["password"], $password)) {
    $new_hash = password_hash($password, PASSWORD_DEFAULT);
    $update = $conn->prepare("UPDATE staff SET password = ? WHERE id = ?");
    if ($update) {
        $sidInt = (int)$staff["id"];
        $update->bind_param("si", $new_hash, $sidInt);
        $update->execute();
        $update->close();
    }
    $password_ok = true;
}

if (!$password_ok) {
    ar_rate_limit_check('staff_login', $staff_id, true);
    json_out(false, "Invalid Staff ID or password", [], 401);
}

ar_rate_limit_reset('staff_login', $staff_id);
session_regenerate_id(true);
$_SESSION["staff_id"] = $staff["staff_id"];
$_SESSION["staff_name"] = $staff["name"];
$_SESSION["staff_role"] = $staff["role"];
$_SESSION["staff_photo"] = $staff["photo"] ?? "";

json_out(true, "Login successful", [
    "name" => $staff["name"],
    "role" => $staff["role"],
    "photo" => $staff["photo"] ?? ""
]);
