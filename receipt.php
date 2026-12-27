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

/**
 * Pure-PHP PNG & JPEG Parser for PDF XObject (works without PHP GD extension!)
 */
function pdf_parse_image_xobject(string $path): ?array {
    if (!is_file($path)) return null;
    $bin = @file_get_contents($path);
    if (!is_string($bin) || strlen($bin) < 24) return null;

    // 1. Check PNG signature
    if (substr($bin, 0, 8) === "\x89PNG\r\n\x1a\n") {
        $pos = 8;
        $len = strlen($bin);
        $w = 0; $h = 0; $bpc = 8; $ct = 0;
        $idat = '';
        while ($pos + 8 <= $len) {
            $chunkLen = unpack('N', substr($bin, $pos, 4))[1];
            $chunkType = substr($bin, $pos + 4, 4);
            $chunkData = substr($bin, $pos + 8, $chunkLen);
            $pos += 12 + $chunkLen;
            if ($chunkType === 'IHDR' && strlen($chunkData) >= 13) {
                $ihdr = unpack('Nw/Nh/Cbpc/Cct', $chunkData);
                $w = (int)$ihdr['w'];
                $h = (int)$ihdr['h'];
                $bpc = (int)$ihdr['bpc'];
                $ct = (int)$ihdr['ct'];
            } elseif ($chunkType === 'IDAT') {
                $idat .= $chunkData;
            } elseif ($chunkType === 'IEND') {
                break;
            }
        }
        if ($w <= 0 || $h <= 0 || $idat === '') return null;

        // If RGBA (ct=6) or Gray+Alpha (ct=4) and zlib is available, separate RGB & Alpha
        if (($ct === 6 || $ct === 4) && function_exists('gzuncompress') && function_exists('gzcompress')) {
            $raw = @gzuncompress($idat);
            if ($raw !== false) {
                $channels = ($ct === 6) ? 4 : 2;
                $bpp = $channels;
                $stride = $w * $bpp;
                $rgb = '';
                $alpha = '';
                $prev = str_repeat("\x00", $stride);
                $offset = 0;
                for ($y = 0; $y < $h; $y++) {
                    if ($offset >= strlen($raw)) break;
                    $filter = ord($raw[$offset]);
                    $line = substr($raw, $offset + 1, $stride);
                    $offset += 1 + $stride;
                    if (strlen($line) < $stride) break;
                    $recon = '';
                    for ($i = 0; $i < $stride; $i++) {
                        $x = ord($line[$i]);
                        $a = ($i >= $bpp) ? ord($recon[$i - $bpp]) : 0;
                        $b = ord($prev[$i]);
                        $c = ($i >= $bpp) ? ord($prev[$i - $bpp]) : 0;
                        if ($filter === 1) $val = ($x + $a) & 0xFF;
                        elseif ($filter === 2) $val = ($x + $b) & 0xFF;
                        elseif ($filter === 3) $val = ($x + (($a + $b) >> 1)) & 0xFF;
                        elseif ($filter === 4) {
                            $p = $a + $b - $c;
                            $pa = abs($p - $a); $pb = abs($p - $b); $pc = abs($p - $c);
                            $pr = ($pa <= $pb && $pa <= $pc) ? $a : (($pb <= $pc) ? $b : $c);
                            $val = ($x + $pr) & 0xFF;
                        } else {
                            $val = $x;
                        }
                        $recon .= chr($val);
                    }
                    $prev = $recon;
                    if ($ct === 6) {
                        for ($x = 0; $x < $w; $x++) {
                            $p4 = $x * 4;
                            $rgb .= $recon[$p4] . $recon[$p4 + 1] . $recon[$p4 + 2];
                            $alpha .= $recon[$p4 + 3];
                        }
                    } else {
                        for ($x = 0; $x < $w; $x++) {
                            $p2 = $x * 2;
                            $rgb .= $recon[$p2];
                            $alpha .= $recon[$p2 + 1];
                        }
                    }
                }
                return [
                    'type' => 'png_alpha',
                    'width' => $w,
                    'height' => $h,
                    'bpc' => $bpc,
                    'cs' => ($ct === 6 ? '/DeviceRGB' : '/DeviceGray'),
                    'data' => gzcompress($rgb),
                    'smask' => gzcompress($alpha),
                ];
            }
        }

        if ($ct === 2 || $ct === 0) {
            return [
                'type' => 'png_raw',
                'width' => $w,
                'height' => $h,
                'bpc' => $bpc,
                'cs' => ($ct === 2 ? '/DeviceRGB' : '/DeviceGray'),
                'colors' => ($ct === 2 ? 3 : 1),
                'data' => $idat,
            ];
        }
    }

    // 2. Check JPEG signature
    if (substr($bin, 0, 2) === "\xFF\xD8") {
        $info = @getimagesizefromstring($bin);
        if ($info && $info[0] > 0 && $info[1] > 0) {
            return [
                'type' => 'jpeg',
                'width' => (int)$info[0],
                'height' => (int)$info[1],
                'data' => $bin,
            ];
        }
    }
    return null;
}

$logoImg = pdf_parse_image_xobject(__DIR__ . '/assets/ar-library-logo.png')
    ?? pdf_parse_image_xobject(__DIR__ . '/assets/ar-library-logo.jpg');
$sigImg = pdf_parse_image_xobject(__DIR__ . '/assets/abhimanyu-signature.png');
$ops = [];
// Outer Card Border (A4: 595 x 842 pt)
$ops[] = "0.85 0.87 0.92 RG 1.2 w 40 120 515 685 re S";

// Header Banner
$ops[] = "0.15 0.21 0.36 rg 40 676 515 129 re f";

// Centered Logo inside Header (uses ar-library-logo.png/jpg if present, else golden AR emblem)
if ($logoImg !== null) {
    $logoSize = 52;
    $logoX = number_format(297.5 - ($logoSize / 2.0), 2, '.', '');
    $logoY = 746;
    $ops[] = "q {$logoSize} 0 0 {$logoSize} {$logoX} {$logoY} cm /ImLogo Do Q";
} else {
    // Golden circular emblem matching AR Library branding
    $ops[] = "0.06 0.12 0.22 rg 0.85 0.68 0.28 RG 1.8 w";
    $ops[] = "297.5 796 m 310.8 796 321.5 785.3 321.5 772 c 321.5 758.7 310.8 748 297.5 748 c 284.2 748 273.5 758.7 273.5 772 c 273.5 785.3 284.2 796 297.5 796 c B";
    $ops[] = "0.93 0.76 0.34 rg BT /F2 16 Tf " . pdf_center_x('AR', 16.0, true) . " 766 Td (AR) Tj ET";
}

$titleText = strtoupper($libraryName);
$subText = 'OFFICIAL FEE RECEIPT';
$ops[] = "1 1 1 rg BT /F2 20 Tf " . pdf_center_x($titleText, 20.0, true) . " 720 Td (" . pdf_ascii($titleText) . ") Tj ET";
$ops[] = "0.85 0.90 1 rg BT /F1 10.5 Tf " . pdf_center_x($subText, 10.5, false) . " 700 Td (" . pdf_ascii($subText) . ") Tj ET";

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
    $sigH = 40.0;
    $ratio = $sigImg['width'] / max(1, $sigImg['height']);
    $sigW = min(140.0, max(65.0, $sigH * $ratio));
    $sigX = number_format(533.0 - $sigW - 4.0, 2, '.', '');
    $sigY = 205;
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

// Helper to append parsed Image XObject into PDF objects
$xObjectEntries = [];
$objects = [];
$objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
$objects[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
$objects[4] = "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n";
$objects[5] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
$objects[6] = "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";

$nextObjId = 7;
$attachPdfImage = static function (string $name, ?array $img) use (&$objects, &$xObjectEntries, &$nextObjId): void {
    if ($img === null) return;
    $imgId = $nextObjId++;
    $xObjectEntries[] = "/{$name} {$imgId} 0 R";

    if ($img['type'] === 'jpeg') {
        $objects[$imgId] = "{$imgId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($img['data']) . " >>\nstream\n" . $img['data'] . "\nendstream\nendobj\n";
    } elseif ($img['type'] === 'png_alpha') {
        $maskId = $nextObjId++;
        $objects[$maskId] = "{$maskId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} /ColorSpace /DeviceGray /BitsPerComponent {$img['bpc']} /Filter /FlateDecode /Length " . strlen($img['smask']) . " >>\nstream\n" . $img['smask'] . "\nendstream\nendobj\n";
        $objects[$imgId] = "{$imgId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} /ColorSpace {$img['cs']} /BitsPerComponent {$img['bpc']} /SMask {$maskId} 0 R /Filter /FlateDecode /Length " . strlen($img['data']) . " >>\nstream\n" . $img['data'] . "\nendstream\nendobj\n";
    } elseif ($img['type'] === 'png_raw') {
        $dp = "<< /Predictor 15 /Colors {$img['colors']} /BitsPerComponent {$img['bpc']} /Columns {$img['width']} >>";
        $objects[$imgId] = "{$imgId} 0 obj\n<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} /ColorSpace {$img['cs']} /BitsPerComponent {$img['bpc']} /Filter /FlateDecode /DecodeParms {$dp} /Length " . strlen($img['data']) . " >>\nstream\n" . $img['data'] . "\nendstream\nendobj\n";
    }
};

$attachPdfImage('ImLogo', $logoImg);
$attachPdfImage('ImSig', $sigImg);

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
