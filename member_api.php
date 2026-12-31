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

/* -------------------------------------------------------------------------
   Member Self-Service PDF Receipt Download (Strict IDOR Protected)
------------------------------------------------------------------------- */
if ($action === "receipt_pdf") {
    if (!isset($_SESSION["member_app_id"])) {
        http_response_code(401);
        exit('Member login required.');
    }
    $memberId = (int)$_SESSION["member_app_id"];
    $paymentId = (int)($_GET["id"] ?? 0);
    if ($paymentId <= 0) {
        http_response_code(400);
        exit('Invalid receipt ID.');
    }

    // Strict IDOR protection: only allow receipts belonging to the logged-in member
    $stmt = $conn->prepare(
        "SELECT p.*, m.name, m.phone, m.shift, m.membership_plan,
           (SELECT ms.seat_no FROM member_seats ms WHERE ms.member_id = m.id AND ms.status = 'Assigned' AND (ms.end_date IS NULL OR ms.end_date >= CURDATE()) ORDER BY ms.id DESC LIMIT 1) AS seat_no
         FROM payments p
         INNER JOIN members m ON m.id = p.member_id
         WHERE p.id = ? AND p.member_id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        http_response_code(500);
        exit('Could not load receipt.');
    }
    $stmt->bind_param('ii', $paymentId, $memberId);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$p) {
        http_response_code(403);
        exit('Receipt not found or access denied.');
    }

    $p['phone'] = ar_decrypt_phone((string)($p['phone'] ?? ''));
    $amountPaid = (float)($p['amount'] ?? 0);
    $feeAmount = (float)($p['fee_amount'] ?? $amountPaid);
    $additionalCharges = (float)($p['additional_charges'] ?? 0);

    $balanceDue = 0.0;
    $dueStmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS balance_due FROM member_fees WHERE member_id = ? AND status = 'Pending'");
    if ($dueStmt) {
        $dueStmt->bind_param('i', $memberId);
        $dueStmt->execute();
        $dueRow = $dueStmt->get_result()->fetch_assoc();
        $balanceDue = (float)($dueRow['balance_due'] ?? 0);
        $dueStmt->close();
    }

    $libraryName = (string)get_setting('library_name', 'AR LIBRARY');
    $libraryAddress = (string)get_setting('address', 'Ward No. 15, Sarkari Hospital ke Samane, Baikunthpur, Rewa, Madhya Pradesh - 486441');
    $libraryPhone = (string)get_setting('phone', '');
    $safeReceiptNo = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($p['receipt_no'] ?? 'receipt'));
    $pdfFilename = 'AR-Library-Receipt-' . $safeReceiptNo . '.pdf';

    $cleanText = static function (string $text): string {
        $text = str_replace(['₹', '—', '–', '•'], ['Rs. ', '-', '-', '*'], $text);
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        return $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', '', $text);
    };
    $pdfAscii = static fn(string $t): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $cleanText($t));
    $centerX = static function (string $t, float $fs, bool $bold = false) use ($cleanText): string {
        $c = $cleanText($t);
        $u = 0;
        for ($i = 0; $i < strlen($c); $i++) {
            $ch = $c[$i];
            if ($ch === ' ') $u += 278;
            elseif (strpos('ilI.,:;\'!|', $ch) !== false) $u += 260;
            elseif (strpos('fjrt()-[]', $ch) !== false) $u += 340;
            elseif (strpos('mwMW@%', $ch) !== false) $u += 830;
            elseif ($ch >= 'A' && $ch <= 'Z') $u += $bold ? 710 : 665;
            elseif ($ch >= '0' && $ch <= '9') $u += 556;
            else $u += $bold ? 545 : 515;
        }
        return number_format(max(48.0, 297.5 - ((($u / 1000.0) * $fs) / 2.0)), 2, '.', '');
    };

    $ops = [];
    $ops[] = "0.85 0.87 0.92 RG 1.2 w 40 120 515 685 re S";
    $ops[] = "0.15 0.21 0.36 rg 40 676 515 129 re f";
    $ops[] = "0.06 0.12 0.22 rg 0.85 0.68 0.28 RG 1.8 w";
    $ops[] = "297.5 796 m 310.8 796 321.5 785.3 321.5 772 c 321.5 758.7 310.8 748 297.5 748 c 284.2 748 273.5 758.7 273.5 772 c 273.5 785.3 284.2 796 297.5 796 c B";
    $ops[] = "0.93 0.76 0.34 rg BT /F2 16 Tf " . $centerX('AR', 16.0, true) . " 766 Td (AR) Tj ET";

    $titleText = strtoupper($libraryName);
    $subText = 'OFFICIAL FEE RECEIPT';
    $ops[] = "1 1 1 rg BT /F2 20 Tf " . $centerX($titleText, 20.0, true) . " 720 Td (" . $pdfAscii($titleText) . ") Tj ET";
    $ops[] = "0.85 0.90 1 rg BT /F1 10.5 Tf " . $centerX($subText, 10.5, false) . " 700 Td (" . $pdfAscii($subText) . ") Tj ET";

    $y = 648;
    $rows = [
        ['Receipt No.', (string)($p['receipt_no'] ?? '-')],
        ['Payment Date', (string)($p['payment_date'] ?? '-')],
        ['Member ID & Name', (string)($p['member_code'] ?? '-') . ' - ' . (string)($p['name'] ?? '-')],
        ['Mobile Number', (string)($p['phone'] ?: '-')],
        ['Shift', (string)($p['shift'] ?? '-')],
        ['Seat No.', (string)($p['seat_no'] ?? '-')],
        ['Membership Plan', (string)($p['plan'] ?: ($p['membership_plan'] ?? '-'))],
        ['Payment Method', (string)($p['payment_method'] ?? '-')],
        ['Fee Paid', 'Rs. ' . number_format($feeAmount, 2)],
    ];
    if ($additionalCharges > 0) {
        $rows[] = ['Additional Charges', 'Rs. ' . number_format($additionalCharges, 2)];
    }

    foreach ($rows as $row) {
        $ops[] = "0.15 0.21 0.36 rg BT /F2 11 Tf 62 {$y} Td (" . $pdfAscii($row[0]) . ") Tj ET";
        $ops[] = "0.20 0.25 0.35 rg BT /F1 11 Tf 250 {$y} Td (" . $pdfAscii($row[1]) . ") Tj ET";
        $lineY = $y - 8;
        $ops[] = "0.88 0.90 0.94 RG 0.6 w 62 {$lineY} m 533 {$lineY} l S";
        $y -= 27;
    }

    $y -= 5;
    $boxY = $y - 10;
    $ops[] = "0.93 0.96 1.00 rg 62 {$boxY} 471 32 re f";
    $ops[] = "0.18 0.50 0.93 rg BT /F2 13 Tf 74 {$y} Td (TOTAL AMOUNT PAID) Tj ET";
    $ops[] = "0.18 0.50 0.93 rg BT /F2 14 Tf 370 {$y} Td (Rs. " . $pdfAscii(number_format($amountPaid, 2)) . ") Tj ET";

    $y -= 42;
    $balBoxY = $y - 10;
    $isClear = ($balanceDue <= 0.009);
    if ($isClear) {
        $ops[] = "0.91 0.97 0.93 rg 62 {$balBoxY} 471 32 re f";
        $ops[] = "0.15 0.47 0.31 rg BT /F2 12 Tf 74 {$y} Td (FEE BALANCE) Tj ET";
        $ops[] = "0.15 0.47 0.31 rg BT /F2 13 Tf 370 {$y} Td (Rs. 0.00 (PAID IN FULL)) Tj ET";
    } else {
        $ops[] = "1.00 0.96 0.86 rg 62 {$balBoxY} 471 32 re f";
        $ops[] = "0.54 0.36 0.00 rg BT /F2 12 Tf 74 {$y} Td (REMAINING / DUE BALANCE) Tj ET";
        $ops[] = "0.54 0.36 0.00 rg BT /F2 13 Tf 370 {$y} Td (Rs. " . $pdfAscii(number_format(max(0, $balanceDue), 2)) . ") Tj ET";
    }

    $ops[] = "0.40 0.45 0.55 RG 0.8 w 395 203 m 533 203 l S";
    $ops[] = "0.15 0.21 0.36 rg BT /F2 10 Tf 412 190 Td (Authorized Signature) Tj ET";
    $ops[] = "0.85 0.87 0.92 RG 0.8 w 62 174 m 533 174 l S";

    $footerStatus = $isClear
        ? 'Fee fully paid. Thank you for choosing ' . $libraryName . '!'
        : 'Remaining fee is due. Please clear the balance at the earliest.';
    $ops[] = "0.15 0.21 0.36 rg BT /F2 10 Tf " . $centerX($footerStatus, 10.0, true) . " 158 Td (" . $pdfAscii($footerStatus) . ") Tj ET";

    $addrLines = explode("\n", wordwrap(trim(preg_replace('/\s+/', ' ', $cleanText($libraryAddress . ($libraryPhone !== '' ? ' | Ph: ' . $libraryPhone : '')))), 78, "\n", true));
    $fy = 143;
    foreach (array_slice($addrLines, 0, 2) as $al) {
        if ($al === '') continue;
        $ops[] = "0.42 0.46 0.55 rg BT /F1 9 Tf " . $centerX($al, 9.0, false) . " {$fy} Td (" . $pdfAscii($al) . ") Tj ET";
        $fy -= 12;
    }

    $stream = implode("\n", $ops);
    $objects = [
        1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        2 => "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        3 => "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>\nendobj\n",
        4 => "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
        5 => "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        6 => "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $idx => $obj) {
        $offsets[$idx] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 7\n0000000000 65535 f \n";
    for ($i = 1; $i <= 6; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";

    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $pdfFilename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo $pdf;
    exit;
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

    $member["phone"] = ar_decrypt_phone((string)($member["phone"] ?? ""));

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
        "SELECT id, receipt_no, amount, payment_date, payment_method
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
