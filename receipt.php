<?php
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/db.php';
require_permission('fees');

$id = (int)($_GET['id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT p.*, m.name, m.phone, m.email, m.address, m.shift, m.membership_plan,
       (SELECT ms.seat_no FROM member_seats ms WHERE ms.member_id = m.id AND ms.status = 'Assigned' AND (ms.end_date IS NULL OR ms.end_date >= CURDATE()) ORDER BY ms.id DESC LIMIT 1) AS seat_no "
    . "FROM payments p "
    . "LEFT JOIN members m ON m.id = p.member_id "
    . "WHERE p.id = ? LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    exit('Could not load receipt.');
}

$stmt->bind_param('i', $id);
$stmt->execute();
$result = $stmt->get_result();
$p = $result->fetch_assoc();
$stmt->close();

if (!$p) {
    http_response_code(404);
    exit('Receipt not found.');
}

$p['phone'] = ar_decrypt_phone((string)($p['phone'] ?? ''));

$amountPaid = (float)($p['amount'] ?? 0);
$feeAmount = (float)($p['fee_amount'] ?? $amountPaid);
$additionalCharges = (float)($p['additional_charges'] ?? 0);

$balanceDue = 0.0;
$dueStmt = $conn->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS balance_due "
    . "FROM member_fees "
    . "WHERE member_id = ? AND status = 'Pending'"
);

if ($dueStmt) {
    $memberDbId = (int)$p['member_id'];
    $dueStmt->bind_param('i', $memberDbId);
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

function pdf_clean_text(string $text): string {
    $text = str_replace(['₹', '—', '–', '•'], ['Rs. ', '-', '-', '*'], $text);
    $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
    if ($converted === false) {
        $converted = preg_replace('/[^\x20-\x7E]/', '', $text);
    }
    return $converted;
}

function pdf_ascii(string $text): string {
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], pdf_clean_text($text));
}

function pdf_text_width(string $text, float $fontSize, bool $bold = false): float {
    $clean = pdf_clean_text($text);
    $units = 0;
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $ch = $clean[$i];
        if ($ch === ' ') $units += 278;
        elseif (strpos('ilI.,:;\'!|', $ch) !== false) $units += 260;
        elseif (strpos('fjrt()-[]', $ch) !== false) $units += 340;
        elseif (strpos('mwMW@%', $ch) !== false) $units += 830;
        elseif ($ch >= 'A' && $ch <= 'Z') $units += $bold ? 710 : 665;
        elseif ($ch >= '0' && $ch <= '9') $units += 556;
        else $units += $bold ? 545 : 515;
    }
    return ($units / 1000.0) * $fontSize;
}

function pdf_center_x(string $text, float $fontSize, bool $bold = false): string {
    $w = pdf_text_width($text, $fontSize, $bold);
    $x = max(48.0, 297.5 - ($w / 2.0));
    return number_format($x, 2, '.', '');
}

function pdf_wrap_lines(string $text, int $maxChars = 76): array {
    $clean = trim(preg_replace('/\s+/', ' ', pdf_clean_text($text)));
    if ($clean === '') return [];
    return explode("\n", wordwrap($clean, $maxChars, "\n", true));
}

function pdf_prepare_jpeg_xobject(string $path, array $bgRgb): ?array {
    if (!is_file($path) || !function_exists('imagecreatetruecolor')) return null;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $src = null;
    if ($ext === 'webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($path);
    } elseif ($ext === 'png' && function_exists('imagecreatefrompng')) {
        $src = @imagecreatefrompng($path);
    } elseif (($ext === 'jpg' || $ext === 'jpeg') && function_exists('imagecreatefromjpeg')) {
        $src = @imagecreatefromjpeg($path);
    }
    if (!$src) return null;

    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= 0 || $h <= 0) {
        imagedestroy($src);
        return null;
    }

    $dst = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($dst, (int)$bgRgb[0], (int)$bgRgb[1], (int)$bgRgb[2]);
    imagefill($dst, 0, 0, $bg);
    imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
    imagedestroy($src);

    ob_start();
    imagejpeg($dst, null, 92);
    $jpegData = ob_get_clean();
    imagedestroy($dst);

    if (!is_string($jpegData) || $jpegData === '') return null;
    return ['data' => $jpegData, 'width' => $w, 'height' => $h];
}

$logoImg = pdf_prepare_jpeg_xobject(__DIR__ . '/assets/ar-library-logo.webp', [38, 54, 92]);
$sigImg = pdf_prepare_jpeg_xobject(__DIR__ . '/assets/abhimanyu-signature.png', [255, 255, 255]);
$ops = [];
// Outer Card Border (A4: 595 x 842 pt)
$ops[] = "0.85 0.87 0.92 RG 1.2 w 40 120 515 685 re S";

// Header Banner
$ops[] = "0.15 0.21 0.36 rg 40 682 515 123 re f";

// Centered Logo inside Header
if ($logoImg !== null) {
    $logoSize = 46;
    $logoX = number_format(297.5 - ($logoSize / 2.0), 2, '.', '');
    $logoY = 750;
    $ops[] = "q {$logoSize} 0 0 {$logoSize} {$logoX} {$logoY} cm /ImLogo Do Q";
    $titleY = 724;
    $subY = 704;
} else {
    $titleY = 748;
    $subY = 725;
}

$titleText = strtoupper($libraryName);
$subText = 'OFFICIAL FEE RECEIPT';
$ops[] = "1 1 1 rg BT /F2 20 Tf " . pdf_center_x($titleText, 20.0, true) . " {$titleY} Td (" . pdf_ascii($titleText) . ") Tj ET";
$ops[] = "0.85 0.90 1 rg BT /F1 10.5 Tf " . pdf_center_x($subText, 10.5, false) . " {$subY} Td (" . pdf_ascii($subText) . ") Tj ET";

$y = 652;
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
    $ops[] = "0.15 0.21 0.36 rg BT /F2 11 Tf 62 {$y} Td (" . pdf_ascii($row[0]) . ") Tj ET";
    $ops[] = "0.20 0.25 0.35 rg BT /F1 11 Tf 250 {$y} Td (" . pdf_ascii($row[1]) . ") Tj ET";
    $lineY = $y - 8;
    $ops[] = "0.88 0.90 0.94 RG 0.6 w 62 {$lineY} m 533 {$lineY} l S";
    $y -= 27;
}

// Total Amount Paid Highlight Box
$y -= 5;
$boxY = $y - 10;
$ops[] = "0.93 0.96 1.00 rg 62 {$boxY} 471 32 re f";
$ops[] = "0.18 0.50 0.93 rg BT /F2 13 Tf 74 {$y} Td (TOTAL AMOUNT PAID) Tj ET";
$ops[] = "0.18 0.50 0.93 rg BT /F2 14 Tf 370 {$y} Td (Rs. " . pdf_ascii(number_format($amountPaid, 2)) . ") Tj ET";

// Balance Due Highlight Box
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
    $ops[] = "0.54 0.36 0.00 rg BT /F2 13 Tf 370 {$y} Td (Rs. " . pdf_ascii(number_format(max(0, $balanceDue), 2)) . ") Tj ET";
}

if (!empty($p['notes'])) {
    $y -= 32;
    $ops[] = "0.35 0.40 0.50 rg BT /F2 10 Tf 62 {$y} Td (Notes: ) Tj /F1 10 Tf (" . pdf_ascii(mb_substr((string)$p['notes'], 0, 85)) . ") Tj ET";
}

// Authorized Signature Image + Line (Bottom Right)
if ($sigImg !== null) {
    $sigH = 38.0;
    $ratio = $sigImg['width'] / max(1, $sigImg['height']);
    $sigW = min(135.0, max(60.0, $sigH * $ratio));
    $sigX = number_format(533.0 - $sigW - 4.0, 2, '.', '');
    $sigY = 206;
    $ops[] = "q " . number_format($sigW, 2, '.', '') . " 0 0 {$sigH} {$sigX} {$sigY} cm /ImSig Do Q";
}
$ops[] = "0.40 0.45 0.55 RG 0.8 w 395 203 m 533 203 l S";
$ops[] = "0.15 0.21 0.36 rg BT /F2 10 Tf 412 190 Td (Authorized Signature) Tj ET";

// Centered Footer
$ops[] = "0.85 0.87 0.92 RG 0.8 w 62 174 m 533 174 l S";
$footerStatus = $isClear
    ? 'Fee fully paid. Thank you for choosing ' . $libraryName . '!'
    : 'Remaining fee is due. Please clear the balance at the earliest.';
$ops[] = "0.15 0.21 0.36 rg BT /F2 10 Tf " . pdf_center_x($footerStatus, 10.0, true) . " 158 Td (" . pdf_ascii($footerStatus) . ") Tj ET";

$addrLines = pdf_wrap_lines($libraryAddress . ($libraryPhone !== '' ? ' | Ph: ' . $libraryPhone : ''), 78);
$fy = 143;
foreach (array_slice($addrLines, 0, 2) as $al) {
    $ops[] = "0.42 0.46 0.55 rg BT /F1 9 Tf " . pdf_center_x($al, 9.0, false) . " {$fy} Td (" . pdf_ascii($al) . ") Tj ET";
    $fy -= 12;
}

$stream = implode("\n", $ops);

// Assemble valid PDF 1.4 binary structure with Image XObjects
$xObjectEntries = [];
$objects = [];
$objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
$objects[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
$objects[4] = "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n";
$objects[5] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
$objects[6] = "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";

$nextObjId = 7;
if ($logoImg !== null) {
    $logoObjId = $nextObjId++;
    $xObjectEntries[] = "/ImLogo {$logoObjId} 0 R";
    $objects[$logoObjId] = "{$logoObjId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$logoImg['width']} /Height {$logoImg['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($logoImg['data']) . " >>\nstream\n" . $logoImg['data'] . "\nendstream\nendobj\n";
}
if ($sigImg !== null) {
    $sigObjId = $nextObjId++;
    $xObjectEntries[] = "/ImSig {$sigObjId} 0 R";
    $objects[$sigObjId] = "{$sigObjId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$sigImg['width']} /Height {$sigImg['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($sigImg['data']) . " >>\nstream\n" . $sigImg['data'] . "\nendstream\nendobj\n";
}

$xObjDict = !empty($xObjectEntries) ? ' /XObject << ' . implode(' ', $xObjectEntries) . ' >>' : '';
$objects[3] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >>{$xObjDict} >> >>\nendobj\n";

ksort($objects);
$pdf = "%PDF-1.4\n";
$offsets = [0];
foreach ($objects as $idx => $obj) {
    $offsets[$idx] = strlen($pdf);
    $pdf .= $obj;
}
$xrefPos = strlen($pdf);
$totalObjs = max(array_keys($objects)) + 1;
$pdf .= "xref\n0 {$totalObjs}\n";
$pdf .= "0000000000 65535 f \n";
for ($i = 1; $i < $totalObjs; $i++) {
    $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
}
$pdf .= "trailer\n<< /Size {$totalObjs} /Root 1 0 R >>\n";
$pdf .= "startxref\n" . $xrefPos . "\n%%EOF";

while (ob_get_level() > 0) {
    @ob_end_clean();
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $pdfFilename . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
echo $pdf;
exit;
