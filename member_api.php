<?php
require_once __DIR__ . "/security.php";
require_once __DIR__ . "/db.php";
header("Content-Type: application/json; charset=utf-8");

function json_response($success, $message = "", $extra = [], $status = 200) {
    if ($success && isset($GLOBALS['conn']) && is_object($GLOBALS['conn']) && method_exists($GLOBALS['conn'], 'syncNow')) {
        try { $GLOBALS['conn']->syncNow(); }
        catch (Throwable $syncError) {
            error_log('Member API response blocked by MongoDB sync failure: ' . $syncError->getMessage());
            $success = false;
            $message = 'Database synchronization failed. Please refresh and verify the result before retrying.';
            $extra = [];
            $status = 500;
        }
    }
    http_response_code((int)$status);
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    echo json_encode(array_merge([
        "success" => $success,
        "message" => $message
    ], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function require_member() {
    if (!isset($_SESSION["member_app_id"])) {
        json_response(false, "Member login required", [], 401);
    }
}

$action = $_GET["action"] ?? "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verify_state_change();
    require_csrf();
}

if ($action === "login" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $memberId = trim((string)($_POST["member_id"] ?? ""));
    $phone = trim((string)($_POST["phone"] ?? ""));

    if ($memberId === "" || $phone === "") {
        json_response(false, "Member ID and phone number are required", [], 422);
    }

    if (ar_rate_limit_check('member_login', $memberId)) {
        json_response(false, "Too many login attempts. Please try again after 15 minutes.", [], 429);
    }

    $stmt = $conn->prepare(
        "SELECT id, member_id, name, phone, email, course, address, date_of_birth, membership_plan,
                shift, joining_date, validity_date, status
         FROM members
         WHERE member_id = ?
         LIMIT 1"
    );

    if (!$stmt) json_response(false, "Database error", [], 500);
    $stmt->bind_param("s", $memberId);
    $stmt->execute();
    $result = $stmt->get_result();
    $member = $result->fetch_assoc();
    $stmt->close();

    if (!$member || !ar_phone_matches((string)($member["phone"] ?? ""), $phone)) {
        ar_rate_limit_check('member_login', $memberId, true);
        json_response(false, "Member ID or phone number is incorrect", [], 401);
    }

    if (strtolower((string)$member["status"]) !== "active") {
        json_response(false, "Your membership is not active", [], 403);
    }
    if (!empty($member["validity_date"]) && $member["validity_date"] < date("Y-m-d")) {
        json_response(false, "Your membership has expired", [], 403);
    }

    // Automatically upgrade legacy plaintext phone number to AES-256-GCM on login.
    $storedPhone = trim((string)($member["phone"] ?? ""));
    if ($storedPhone !== "" && !str_starts_with($storedPhone, "enc:v1:")) {
        $encPhone = ar_encrypt_phone($storedPhone);
        $up = $conn->prepare("UPDATE members SET phone = ? WHERE id = ?");
        if ($up) {
            $midInt = (int)$member["id"];
            $up->bind_param("si", $encPhone, $midInt);
            $up->execute();
            $up->close();
        }
    }

    ar_rate_limit_reset('member_login', $memberId);
    session_regenerate_id(true);
    $_SESSION["member_app_id"] = (int)$member["id"];
    $_SESSION["member_app_member_id"] = $member["member_id"];

    unset($member["phone"]);
    json_response(true, "Login successful", ["member" => $member]);
}

if ($action === "profile_update" && $_SERVER["REQUEST_METHOD"] === "POST") {
    require_member();
    $id = (int)$_SESSION["member_app_id"];
    $birthday = trim((string)($_POST["date_of_birth"] ?? ""));
    $address = trim((string)($_POST["address"] ?? ""));

    if ($birthday !== "") {
        $date = DateTime::createFromFormat('!Y-m-d', $birthday);
        if (!$date || $date->format('Y-m-d') !== $birthday) {
            json_response(false, "Please enter a valid birthday.", [], 422);
        }
        if ($birthday > date('Y-m-d')) {
            json_response(false, "Birthday cannot be in the future.", [], 422);
        }
    }
    if (strlen($address) > 500) {
        json_response(false, "Address must be 500 characters or fewer.", [], 422);
    }

    $stmt = $conn->prepare("UPDATE members SET date_of_birth = NULLIF(?, ''), address = ? WHERE id = ?");
    if (!$stmt) json_response(false, "Could not prepare profile update.", [], 500);
    $stmt->bind_param("ssi", $birthday, $address, $id);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) json_response(false, "Could not update profile. Please try again.", [], 500);
    json_response(true, "Profile updated successfully.");
}

if ($action === "notifications") {
    require_member();
    $id = (int)$_SESSION["member_app_id"];
    $notifications = [];
    $today = new DateTimeImmutable(date("Y-m-d"));

    $msgStmt = $conn->query("SELECT title,message,created_at FROM member_messages WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY id DESC LIMIT 10");
    if ($msgStmt) {
        while ($notice = $msgStmt->fetch_assoc()) {
            $notifications[] = [
                "type"=>"library_notice",
                "icon"=>"📢",
                "title"=>$notice["title"] ?: "Important Notice",
                "message"=>$notice["message"],
                "priority"=>0,
                "created_at"=>$notice["created_at"]
            ];
        }
        $msgStmt->free();
    }

    $stmt = $conn->prepare("SELECT name, validity_date FROM members WHERE id = ? LIMIT 1");
    if (!$stmt) json_response(false, "Database error", [], 500);
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) json_response(false, "Member not found", [], 404);

    $validity = trim((string)($member["validity_date"] ?? ""));
    if ($validity !== "") {
        try {
            $expiry = new DateTimeImmutable($validity);
            $days = (int)$today->diff($expiry)->format("%r%a");
            if ($days < 0) {
                $notifications[] = ["type"=>"expired","icon"=>"🔴","title"=>"Membership Expired","message"=>"Your membership expired on " . $expiry->format("d M Y") . ". Please renew your membership.","priority"=>1];
            } elseif ($days === 0) {
                $notifications[] = ["type"=>"expiry","icon"=>"🔴","title"=>"Membership Expires Today","message"=>"Your membership expires today. Please renew it to continue using the library.","priority"=>1];
            } elseif ($days <= 3) {
                $notifications[] = ["type"=>"expiry","icon"=>"🟠","title"=>"Membership Expiring Soon","message"=>"Your membership expires in " . $days . " day" . ($days === 1 ? "" : "s") . " (" . $expiry->format("d M Y") . ").","priority"=>2];
            } elseif ($days <= 7) {
                $notifications[] = ["type"=>"expiry","icon"=>"🟡","title"=>"Membership Expiring Soon","message"=>"Your membership expires in " . $days . " days (" . $expiry->format("d M Y") . ").","priority"=>3];
            }
        } catch (Throwable $e) {}
    }

    $feeStmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS due_amount FROM member_fees WHERE member_id = ? AND status = 'Pending'");
    if ($feeStmt) {
        $feeStmt->bind_param("i", $id);
        $feeStmt->execute();
        $due = (float)(($feeStmt->get_result()->fetch_assoc())["due_amount"] ?? 0);
        $feeStmt->close();
        if ($due > 0) {
            $notifications[] = ["type"=>"fee_due","icon"=>"🔴","title"=>"Payment Pending","message"=>"₹" . number_format($due, 0, ".", ",") . " payment is pending. Please clear your dues.","priority"=>1];
        }
    }

    $payStmt = $conn->prepare("SELECT receipt_no, amount, payment_date FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 1");
    if ($payStmt) {
        $payStmt->bind_param("i", $id);
        $payStmt->execute();
        $pay = $payStmt->get_result()->fetch_assoc();
        $payStmt->close();
        if ($pay) {
            try {
                $payDate = new DateTimeImmutable((string)$pay["payment_date"]);
                $age = (int)$today->diff($payDate)->format("%r%a");
                if ($age >= -30 && $age <= 30) {
                    $notifications[] = ["type"=>"payment_received","icon"=>"🟢","title"=>"Payment Received","message"=>"₹" . number_format((float)$pay["amount"], 0, ".", ",") . " received on " . $payDate->format("d M Y") . ". Receipt: " . ($pay["receipt_no"] ?: "—"),"priority"=>4];
                }
            } catch (Throwable $e) {}
        }
    }

    $seatStmt = $conn->prepare("SELECT seat_no, shift FROM member_seats WHERE member_id = ? AND status = 'Assigned' AND (end_date IS NULL OR end_date >= CURDATE()) ORDER BY id DESC LIMIT 1");
    if ($seatStmt) {
        $seatStmt->bind_param("i", $id);
        $seatStmt->execute();
        $seat = $seatStmt->get_result()->fetch_assoc();
        $seatStmt->close();
        if ($seat && !empty($seat["seat_no"])) {
            $notifications[] = ["type"=>"seat","icon"=>"🔵","title"=>"Your Seat","message"=>"Your assigned seat is " . $seat["seat_no"] . " (" . ($seat["shift"] ?: "Full Day") . ").","priority"=>5];
        }
    }

    usort($notifications, fn($a,$b)=>(int)$a["priority"] <=> (int)$b["priority"]);
    json_response(true, "", ["notifications"=>$notifications, "count"=>count($notifications)]);
}
if ($action === "logout") {
    if ($_SERVER["REQUEST_METHOD"] !== "POST") json_response(false, "Invalid logout request", [], 405);
    unset($_SESSION["member_app_id"], $_SESSION["member_app_member_id"]);
    json_response(true, "Logged out");
}

if ($action === "me") {
    require_member();
    $id = (int)$_SESSION["member_app_id"];

    $stmt = $conn->prepare(
        "SELECT id, member_id, name, phone, email, course, address, date_of_birth, membership_plan,
                shift, joining_date, validity_date, status
         FROM members WHERE id = ? LIMIT 1"
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) json_response(false, "Member not found", [], 404);

    // Decrypt stored phone for display inside the authenticated member app
    $member["phone"] = ar_decrypt_phone((string)($member["phone"] ?? ""));

    // Father names are stored in library_settings using a member-specific key.
    $fatherKey = 'member_father_' . $id;
    $fatherStmt = $conn->prepare("SELECT setting_value FROM library_settings WHERE setting_key = ? LIMIT 1");
    if ($fatherStmt) {
        $fatherStmt->bind_param("s", $fatherKey);
        if ($fatherStmt->execute()) {
            $fatherRow = $fatherStmt->get_result()->fetch_assoc();
            $member["father_name"] = (string)($fatherRow["setting_value"] ?? "");
        } else {
            $fatherStmt->close();
            json_response(false, "Could not load member profile details", [], 500);
        }
        $fatherStmt->close();
    } else {
        json_response(false, "Could not prepare member profile details", [], 500);
    }

    // Current assigned seat for this member.
    $seatNo = null;
    $seatStmt = $conn->prepare(
        "SELECT seat_no
         FROM member_seats
         WHERE member_id = ?
           AND status = 'Assigned'
           AND (end_date IS NULL OR end_date >= CURDATE())
         ORDER BY id DESC
         LIMIT 1"
    );
    if ($seatStmt) {
        $seatStmt->bind_param("i", $id);
        $seatStmt->execute();
        $seatRow = $seatStmt->get_result()->fetch_assoc();
        $seatNo = $seatRow['seat_no'] ?? null;
        $seatStmt->close();
    }

    // Current pending fee balance for the member.
    $feeDue = 0.0;
    $feeStmt = $conn->prepare(
        "SELECT COALESCE(SUM(amount), 0) AS due_amount
         FROM member_fees
         WHERE member_id = ? AND status = 'Pending'"
    );
    if ($feeStmt) {
        $feeStmt->bind_param("i", $id);
        $feeStmt->execute();
        $feeRow = $feeStmt->get_result()->fetch_assoc();
        $feeDue = (float)($feeRow['due_amount'] ?? 0);
        $feeStmt->close();
    }

    if ($feeDue <= 0) {
        $feeCountStmt = $conn->prepare(
            "SELECT COUNT(*) AS fee_count
             FROM member_fees
             WHERE member_id = ?"
        );
        $feeCount = 0;
        if ($feeCountStmt) {
            $feeCountStmt->bind_param("i", $id);
            $feeCountStmt->execute();
            $feeCountRow = $feeCountStmt->get_result()->fetch_assoc();
            $feeCount = (int)($feeCountRow['fee_count'] ?? 0);
            $feeCountStmt->close();
        }

        if ($feeCount === 0) {
            $feeSettings = [];
            $settingsResult = $conn->query("SELECT setting_key, setting_value FROM fee_settings");
            if ($settingsResult) {
                while ($setting = $settingsResult->fetch_assoc()) {
                    $feeSettings[$setting['setting_key']] = (float)$setting['setting_value'];
                }
            }

            $shift = strtolower(trim((string)($member['shift'] ?? '')));
            $plan = strtolower(trim((string)($member['membership_plan'] ?? '')));
            $isFull = strpos($shift, 'full day') !== false;
            $isReserved = strpos($shift, 'reserved') !== false;

            $duration = 1;
            if (strpos($plan, '6 month') !== false || strpos($plan, '6 months') !== false) {
                $duration = 6;
            } elseif (strpos($plan, '3 month') !== false || strpos($plan, '3 months') !== false) {
                $duration = 3;
            }

            $term = $duration === 6 ? 'six' : ($duration === 3 ? 'three' : 'one');
            $settingKey = $isFull
                ? ($isReserved ? "full_reserved_{$term}" : "full_day_{$term}")
                : ($isReserved ? "half_reserved_{$term}" : "half_day_{$term}");

            $fallbacks = [
                'full_day_one' => 1100, 'full_day_three' => 3135, 'full_day_six' => 5940,
                'full_reserved_one' => 1300, 'full_reserved_three' => 3705, 'full_reserved_six' => 7020,
                'half_day_one' => 600, 'half_day_three' => 1710, 'half_day_six' => 3240,
                'half_reserved_one' => 800, 'half_reserved_three' => 2280, 'half_reserved_six' => 4320
            ];

            $feeDue = (float)($feeSettings[$settingKey] ?? ($fallbacks[$settingKey] ?? 0));
        }
    }

    $member['seat_no'] = $seatNo;
    $member['fee_due'] = $feeDue;
    $member['fee_status'] = $feeDue > 0 ? 'Due' : 'Paid';

    $stmt = $conn->prepare(
        "SELECT id, attendance_date,
                DATE_FORMAT(check_in,'%h:%i %p') AS check_in_time,
                DATE_FORMAT(check_out,'%h:%i %p') AS check_out_time,
                status
         FROM attendance
         WHERE member_id = ?
         ORDER BY attendance_date DESC, id DESC
         LIMIT 400"
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $attendance = [];
    while ($row = $res->fetch_assoc()) $attendance[] = $row;
    $stmt->close();

    $calendarAttendance = $attendance;
    $calendarStmt = $conn->prepare(
        "SELECT attendance_date, status
         FROM attendance
         WHERE member_id = ?
         ORDER BY attendance_date ASC, id ASC"
    );
    if ($calendarStmt) {
        $calendarStmt->bind_param("i", $id);
        if ($calendarStmt->execute()) {
            $calendarResult = $calendarStmt->get_result();
            if ($calendarResult) {
                $calendarAttendance = [];
                while ($calendarRow = $calendarResult->fetch_assoc()) $calendarAttendance[] = $calendarRow;
            }
        }
        $calendarStmt->close();
    }

    $today = date("Y-m-d");
    $todayRecord = null;
    foreach ($attendance as $row) {
        if (($row["attendance_date"] ?? "") === $today) { $todayRecord = $row; break; }
    }

    $payments = [];
    $paymentStmt = $conn->prepare(
        "SELECT receipt_no, amount, payment_date, payment_method
         FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 30"
    );
    if ($paymentStmt) {
        $paymentStmt->bind_param("i", $id);
        $paymentStmt->execute();
        $paymentResult = $paymentStmt->get_result();
        while ($paymentRow = $paymentResult->fetch_assoc()) $payments[] = $paymentRow;
        $paymentStmt->close();
    }

    json_response(true, "", [
        "member" => $member,
        "attendance" => $attendance,
        "attendance_calendar" => $calendarAttendance,
        "payments" => $payments,
        "today" => $todayRecord
    ]);
}

json_response(false, "Invalid action", [], 400);
