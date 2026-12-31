<?php
/**
 * General View, Formatting, Validation & Upload Helpers
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/crypto.php';

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function e_pii(?string $stored): string
{
    return htmlspecialchars(pii_decrypt($stored), ENT_QUOTES, 'UTF-8');
}

function user_initials(string $fullName): string
{
    $fullName = pii_decrypt($fullName);
    $parts = preg_split('/\s+/', trim($fullName)) ?: [];
    $initials = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        if ($p !== '') {
            $initials .= mb_strtoupper(mb_substr($p, 0, 1));
        }
    }
    return $initials !== '' ? $initials : 'U';
}

function format_kes(float|int|string $amount): string
{
    return 'KES ' . number_format((float)$amount, 0, '.', ',');
}

/**
 * Parses a database timestamp (stored in UTC) into a Unix timestamp reliably regardless of PHP display timezone.
 */
function db_timestamp(string $datetime): int|false
{
    $datetime = trim($datetime);
    if ($datetime === '') {
        return false;
    }
    if (preg_match('/(?:Z|[+\-]\d{2}:?\d{2})$/i', $datetime)) {
        return strtotime($datetime);
    }
    try {
        $dt = new DateTimeImmutable($datetime, new DateTimeZone('UTC'));
        return $dt->getTimestamp();
    } catch (Throwable $e) {
        return strtotime($datetime);
    }
}

function format_local_time(string $datetime): string
{
    $ts = db_timestamp($datetime);
    return $ts === false ? '' : date('g:i A', $ts);
}

function time_ago(string $datetime): string
{
    $timestamp = db_timestamp($datetime);
    if ($timestamp === false) {
        return $datetime;
    }
    $diff = max(0, time() - $timestamp);
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        $mins = (int)floor($diff / 60);
        return $mins . ' min' . ($mins === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 86400) {
        $hrs = (int)floor($diff / 3600);
        return $hrs . ' hr' . ($hrs === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 604800) {
        $days = (int)floor($diff / 86400);
        return $days . ' day' . ($days === 1 ? '' : 's') . ' ago';
    }
    return date('M j, Y', $timestamp);
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'available', 'active', 'resolved' => 'badge-success',
        'reserved', 'pending', 'open', 'reviewed' => 'badge-warning',
        'sold', 'responded', 'closed' => 'badge-info',
        'removed', 'suspended', 'dismissed' => 'badge-danger',
        default => 'badge-neutral',
    };
}

function handle_product_image_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null];
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Image upload failed or exceeded the server upload size limit (8 MB max).'];
    }

    if (($file['size'] ?? 0) > UPLOAD_MAX_BYTES) {
        return ['ok' => false, 'error' => 'Image must be 8 MB or smaller.'];
    }

    $tmpName = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmpName)) {
        return ['ok' => false, 'error' => 'Invalid upload source.'];
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false || empty($imgInfo[2])) {
        return ['ok' => false, 'error' => 'Uploaded file is not a valid image.'];
    }

    $width = (int)($imgInfo[0] ?? 0);
    $height = (int)($imgInfo[1] ?? 0);
    if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000) {
        return ['ok' => false, 'error' => 'Image dimensions must be between 1x1 and 6000x6000 pixels.'];
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    $mime = image_type_to_mime_type((int)$imgInfo[2]);
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($tmpName);
        if (is_string($detected) && $detected !== '') {
            $mime = $detected;
        }
    }

    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Only valid JPG, PNG, WebP, or GIF images are allowed.'];
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }

    $ext = $allowed[$mime];
    $filename = 'item_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = UPLOAD_DIR . DIRECTORY_SEPARATOR . $filename;

    // Re-encode via GD when available to strip EXIF/GPS metadata and any embedded polyglot payloads
    $reencoded = false;
    if (extension_loaded('gd')) {
        $srcImg = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmpName),
            'image/png'  => @imagecreatefrompng($tmpName),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpName) : false,
            'image/gif'  => @imagecreatefromgif($tmpName),
            default      => false,
        };
        if ($srcImg !== false) {
            if ($mime === 'image/png') {
                imagealphablending($srcImg, false);
                imagesavealpha($srcImg, true);
                $reencoded = imagepng($srcImg, $dest, 6);
            } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
                $reencoded = imagewebp($srcImg, $dest, 85);
            } elseif ($mime === 'image/gif') {
                $reencoded = imagegif($srcImg, $dest);
            } else {
                $reencoded = imagejpeg($srcImg, $dest, 85);
            }
            imagedestroy($srcImg);
        }
    }

    if (!$reencoded && !move_uploaded_file($tmpName, $dest)) {
        return ['ok' => false, 'error' => 'Could not save uploaded image.'];
    }

    @chmod($dest, 0644);

    return ['ok' => true, 'path' => 'uploads/' . $filename];
}

function product_image_url(?string $imagePath): string
{
    if (!empty($imagePath)) {
        $fullPath = __DIR__ . '/../public/' . ltrim($imagePath, '/');
        if (file_exists($fullPath)) {
            return $imagePath;
        }
    }
    return 'assets/img/placeholder-item.png';
}

/**
 * Handles multi-photo uploads (`name="images[]"`) with the same GD/dimension security checks.
 */
function handle_product_images_upload(array $files, int $maxCount = UPLOAD_MAX_FILES): array
{
    if (!isset($files['name']) || !is_array($files['name'])) {
        return ['ok' => true, 'paths' => []];
    }

    $paths = [];
    $errors = [];
    $total = count($files['name']);

    for ($i = 0; $i < $total; $i++) {
        $err = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if (count($paths) >= $maxCount) {
            $errors[] = "You can upload up to {$maxCount} photos per listing.";
            break;
        }
        $single = [
            'name'     => $files['name'][$i] ?? '',
            'type'     => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error'    => $err,
            'size'     => (int)($files['size'][$i] ?? 0),
        ];
        $res = handle_product_image_upload($single);
        if (!$res['ok']) {
            $errors[] = $res['error'];
        } elseif ($res['path'] !== null) {
            $paths[] = $res['path'];
        }
    }

    if (!empty($errors)) {
        return ['ok' => false, 'error' => implode(' ', array_unique($errors)), 'paths' => $paths];
    }

    return ['ok' => true, 'paths' => $paths];
}

/**
 * Returns all valid image paths for a product (gallery table + primary fallback).
 */
function get_product_images(PDO $pdo, int $productId, ?string $primaryPath = null): array
{
    $stmt = $pdo->prepare('SELECT image_path FROM product_images WHERE product_id = ? ORDER BY sort_order ASC, image_id ASC');
    $stmt->execute([$productId]);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $paths = [];
    foreach ($rows as $p) {
        if (is_string($p) && $p !== '' && !in_array($p, $paths, true)) {
            $full = __DIR__ . '/../public/' . ltrim($p, '/');
            if (file_exists($full)) {
                $paths[] = $p;
            }
        }
    }

    if (!empty($primaryPath) && !in_array($primaryPath, $paths, true)) {
        $full = __DIR__ . '/../public/' . ltrim($primaryPath, '/');
        if (file_exists($full)) {
            array_unshift($paths, $primaryPath);
        }
    }

    if (empty($paths)) {
        $paths[] = 'assets/img/placeholder-item.png';
    }

    return $paths;
}

/**
 * Masks a phone number for pre-payment privacy (e.g. 0712 345 678 -> 0712 *** *78).
 */
function mask_phone_number(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) < 6) {
        return 'Hidden until paid';
    }
    return substr($digits, 0, 4) . ' *** ' . substr($digits, -2);
}

/**
 * Checks whether two users have at least one paid order (optionally for a specific product).
 */
function has_paid_order_between(PDO $pdo, int $userA, int $userB, ?int $productId = null): bool
{
    $sql = "SELECT COUNT(*) FROM orders
            WHERE payment_status = 'paid'
              AND ((buyer_id = ? AND seller_id = ?) OR (buyer_id = ? AND seller_id = ?))";
    $params = [$userA, $userB, $userB, $userA];
    if ($productId !== null && $productId > 0) {
        $sql .= ' AND product_id = ?';
        $params[] = $productId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Normalizes invisible characters and fancy Unicode digits so obfuscated numbers cannot bypass chat filters.
 */
function normalize_contact_scan_text(string $message): string
{
    $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}\x{20E3}\x{FE0E}\x{FE0F}]/u', '', $message);
    if (!is_string($cleaned)) {
        $cleaned = $message;
    }

    static $digitMap = null;
    if ($digitMap === null) {
        $digitMap = [];
        $ranges = [
            0xFF10, // Fullwidth 0-9
            0x1D7CE, // Math bold 0-9
            0x1D7D8, // Math double-struck 0-9
            0x1D7E2, // Math sans-serif 0-9
            0x1D7EC, // Math sans-serif bold 0-9
            0x1D7F6, // Math monospace 0-9
        ];
        foreach ($ranges as $base) {
            for ($d = 0; $d <= 9; $d++) {
                $digitMap[mb_chr($base + $d, 'UTF-8')] = (string)$d;
            }
        }
        $extraDigits = [
            '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4', '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9',
            '₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4', '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
            '⓪' => '0', '①' => '1', '②' => '2', '③' => '3', '④' => '4', '⑤' => '5', '⑥' => '6', '⑦' => '7', '⑧' => '8', '⑨' => '9',
            '❶' => '1', '❷' => '2', '❸' => '3', '❹' => '4', '❺' => '5', '❻' => '6', '❼' => '7', '❽' => '8', '❾' => '9',
        ];
        $digitMap = array_merge($digitMap, $extraDigits);
    }

    return strtr($cleaned, $digitMap);
}

/**
 * Masks all numbers (digits, obfuscated alphanumeric numbers, and spelled-out numbers)
 * plus external chat/contact links in messages until an order is paid on-platform.
 */
function sanitize_offplatform_contact(string $message, bool $allowContacts): array
{
    if ($allowContacts) {
        return ['text' => $message, 'redacted' => false];
    }

    $placeholder = '[contact hidden until order paid]';
    $redacted = false;
    $sanitized = normalize_contact_scan_text($message);

    $replaceWith = static function (string $pattern, string $subject, callable $callback = null) use (&$redacted, $placeholder): string {
        $next = preg_replace_callback(
            $pattern,
            static function (array $m) use (&$redacted, $placeholder, $callback): string {
                if ($callback !== null) {
                    return $callback($m);
                }
                $redacted = true;
                return $placeholder;
            },
            $subject
        );
        return is_string($next) ? $next : $subject;
    };

    // 1. External links, emails, and chat handles
    $linkPatterns = [
        '/(?:https?:\/\/|www\.)\S+/i',
        '/(?:wa\.me|api\.whatsapp\.com|chat\.whatsapp\.com|t\.me|telegram\.me|instagram\.com|ig\.me|fb\.me|m\.me)\S*/i',
        '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i',
        '/(?:^|(?<=\s))@[A-Za-z0-9_]{3,}\b/',
    ];
    foreach ($linkPatterns as $pat) {
        $sanitized = $replaceWith($pat, $sanitized);
    }

    // 2. Any numeric digits or mixed digit-letter obfuscations (e.g. 07s200bd84nfd300, 0720084300, 3, +254...)
    $sanitized = $replaceWith(
        '/(?:\+\s*)?(?:[^\s()\[\]"\'<>.,!?;:]+\.)*[^\s()\[\]"\'<>.,!?;:]*\d(?:[^\s()\[\]"\'<>.,!?;:]|\.(?=[^\s.,!?;:]))*/',
        $sanitized
    );

    // 3. Spelled-out number words (English, Swahili, and common phonetic variants)
    $numberWords = [
        'zero', 'nought', 'naught', 'nil', 'zilch',
        'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
        'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
        'twenty', 'thirty', 'forty', 'fourty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety',
        'hundred', 'thousand', 'million', 'billion',
        'sifuri', 'sufuri', 'moja', 'mbili', 'tatu', 'nne', 'tano', 'sita', 'saba', 'nane', 'tisa', 'kumi',
        'ishirini', 'thelathini', 'arobaini', 'hamsini', 'sitini', 'sabini', 'themanini', 'tisini', 'mia', 'elfu', 'milioni',
        'wun', 'tuu', 'thrii', 'fow', 'faiv', 'siks', 'sevn', 'seve', 'eit', 'nain',
    ];
    $wordUnion = implode('|', $numberWords);
    $gluedUnion = $wordUnion . '|oh|o';

    // Spaced/punctuated single-letter number spellings (e.g. "z e r o", "s.e.v.e.n", "t-w-o")
    $sanitized = $replaceWith(
        '/\b[A-Za-z](?:[\s.\-_]+[A-Za-z]){2,}\b/',
        $sanitized,
        static function (array $m) use (&$redacted, $placeholder, $gluedUnion): string {
            $compact = strtolower(preg_replace('/[\s.\-_]+/', '', $m[0]) ?? '');
            if ($compact !== '' && preg_match('/^(?:' . $gluedUnion . ')+$/', $compact) === 1) {
                $redacted = true;
                return $placeholder;
            }
            return $m[0];
        }
    );

    // Glued multi-number spellings inside one token (e.g. "zeroseventwo", "ohsevenone", "twentyfive")
    $sanitized = $replaceWith(
        '/\b[A-Za-z]{5,}\b/',
        $sanitized,
        static function (array $m) use (&$redacted, $placeholder, $gluedUnion): string {
            if (preg_match('/^(?:' . $gluedUnion . '){2,}$/i', $m[0]) === 1) {
                $redacted = true;
                return $placeholder;
            }
            return $m[0];
        }
    );

    // Context-aware number dictation helpers ("oh seven", "o seven", "double zero", "triple five", "seven oh two")
    $sanitized = $replaceWith(
        '/\b(?:oh|o|double|triple)\b(?=[\s\-_]+(?:' . $wordUnion . '\b|\[contact hidden until order paid\]))/i',
        $sanitized
    );
    $sanitized = $replaceWith(
        '/(?:(?:' . $wordUnion . ')\b|\[contact hidden until order paid\])[\s\-_]+\K\b(?:oh|o)\b/i',
        $sanitized
    );

    // Standalone spelled-out number words
    $sanitized = $replaceWith('/\b(?:' . $wordUnion . ')\b/i', $sanitized);

    // Collapse consecutive placeholders cleanly while keeping surrounding spaces intact
    $collapsed = preg_replace(
        '/\[contact hidden until order paid\](?:[\s,;:\-\/]*\[contact hidden until order paid\])+/',
        $placeholder,
        $sanitized
    );
    if (is_string($collapsed)) {
        $sanitized = $collapsed;
    }

    return ['text' => $sanitized, 'redacted' => $redacted];
}

/**
 * Computes a detailed Trust Score breakdown and final 35-100 score for display on listings and storefronts.
 */
function seller_trust_breakdown(PDO $pdo, int $sellerId): array
{
    $base = 70;
    $score = $base;

    $vStmt = $pdo->prepare('SELECT is_verified, email_verified FROM users WHERE user_id = ? LIMIT 1');
    $vStmt->execute([$sellerId]);
    $uRow = $vStmt->fetch() ?: [];
    $isVerified = ((int)($uRow['is_verified'] ?? 0)) === 1;
    $emailVerified = ((int)($uRow['email_verified'] ?? 1)) === 1;
    $verifiedPoints = $isVerified ? 15 : 0;
    $score += $verifiedPoints;

    // Only verified on-platform M-Pesa paid orders (or paid orders not marked cash_meetup) earn Trust Score points
    $ordStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM orders
         WHERE seller_id = ? AND payment_status = 'paid' AND payment_method != 'cash_meetup'"
    );
    $ordStmt->execute([$sellerId]);
    $paidOrders = (int)$ordStmt->fetchColumn();
    $paidPoints = min(10, $paidOrders * 2);
    $score += $paidPoints;

    $revStmt = $pdo->prepare(
        "SELECT AVG(r.rating) AS avg_r, COUNT(*) AS cnt
         FROM reviews r
         JOIN orders o ON r.order_id = o.order_id
         WHERE r.seller_id = ? AND o.payment_status = 'paid' AND o.payment_method != 'cash_meetup'"
    );
    $revStmt->execute([$sellerId]);
    $rev = $revStmt->fetch();
    $reviewCount = $rev ? (int)$rev['cnt'] : 0;
    $avgRating = ($reviewCount > 0) ? round((float)$rev['avg_r'], 1) : null;
    $ratingPoints = 0;
    if ($reviewCount > 0) {
        $avgRaw = (float)$rev['avg_r'];
        if ($avgRaw >= 4.0) {
            $ratingPoints = 5;
        } elseif ($avgRaw < 3.0) {
            $ratingPoints = -10;
        }
    }
    $score += $ratingPoints;

    $repStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM reports r
         JOIN products p ON r.product_id = p.product_id
         WHERE p.seller_id = ? AND r.status = 'resolved'"
    );
    $repStmt->execute([$sellerId]);
    $resolvedReports = (int)$repStmt->fetchColumn();
    $reportPoints = -($resolvedReports * 10);
    $score += $reportPoints;

    $inqStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_inq,
                SUM(CASE WHEN i.status IN ('responded', 'closed') THEN 1 ELSE 0 END) AS handled_inq
         FROM inquiries i
         JOIN products p ON i.product_id = p.product_id
         WHERE p.seller_id = ?"
    );
    $inqStmt->execute([$sellerId]);
    $inqRow = $inqStmt->fetch() ?: [];
    $totalInquiries = (int)($inqRow['total_inq'] ?? 0);
    $respondedInquiries = (int)($inqRow['handled_inq'] ?? 0);
    $responseRate = $totalInquiries > 0 ? (int)round(($respondedInquiries / $totalInquiries) * 100) : null;

    return [
        'score'               => max(35, min(100, $score)),
        'base'                => $base,
        'is_verified'         => $isVerified,
        'email_verified'      => $emailVerified,
        'verified_points'     => $verifiedPoints,
        'paid_orders'         => $paidOrders,
        'paid_points'         => $paidPoints,
        'avg_rating'          => $avgRating,
        'review_count'        => $reviewCount,
        'rating_points'       => $ratingPoints,
        'resolved_reports'    => $resolvedReports,
        'report_points'       => $reportPoints,
        'total_inquiries'     => $totalInquiries,
        'responded_inquiries' => $respondedInquiries,
        'response_rate'       => $responseRate,
    ];
}

/**
 * Computes a 0-100 Seller Trust Score from verification, M-Pesa paid orders, verified ratings, and resolved reports.
 */
function seller_trust_score(PDO $pdo, int $sellerId): int
{
    return seller_trust_breakdown($pdo, $sellerId)['score'];
}

/**
 * Renders an interactive hover/tap Trust Score pill with an itemized reliability breakdown popover.
 */
function render_trust_badge_with_breakdown(array $b): string
{
    $score = (int)($b['score'] ?? 70);
    $emailLabel = !empty($b['email_verified']) ? 'Confirmed' : 'Pending';
    $verifiedLabel = !empty($b['is_verified']) ? 'Verified (+15)' : 'Not yet (+0)';
    $ordersLabel = (int)$b['paid_orders'] . ' paid (+' . (int)$b['paid_points'] . ')';
    $ratingLabel = ($b['review_count'] ?? 0) > 0
        ? number_format((float)$b['avg_rating'], 1) . '/5 from ' . (int)$b['review_count'] . ' (' . ((int)$b['rating_points'] >= 0 ? '+' : '') . (int)$b['rating_points'] . ')'
        : 'No reviews yet (+0)';
    $reportsLabel = (int)$b['resolved_reports'] . ' (' . (int)$b['report_points'] . ')';
    $responseLabel = $b['response_rate'] !== null
        ? ((int)$b['response_rate'] . '% (' . (int)$b['responded_inquiries'] . '/' . (int)$b['total_inquiries'] . ' replied)')
        : 'New seller';

    $shieldIcon = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>';

    return '<details class="trust-popover">'
        . '<summary class="trust-badge" title="Tap for Trust Score breakdown">' . $shieldIcon . ' Trust ' . $score . '/100 <span class="trust-caret" aria-hidden="true">&#9662;</span></summary>'
        . '<div class="trust-popover-card">'
        . '<div class="trust-popover-head"><strong>Trust Score Breakdown</strong><span>' . $score . '/100</span></div>'
        . '<ul class="trust-breakdown-list">'
        . '<li><span>Base campus score</span><strong>' . (int)$b['base'] . '</strong></li>'
        . '<li><span>Student email</span><strong>' . e($emailLabel) . '</strong></li>'
        . '<li><span>Admin seller review</span><strong>' . e($verifiedLabel) . '</strong></li>'
        . '<li><span>M-Pesa completed orders</span><strong>' . e($ordersLabel) . '</strong></li>'
        . '<li><span>Verified buyer reviews</span><strong>' . e($ratingLabel) . '</strong></li>'
        . '<li><span>Chat enquiry response</span><strong>' . e($responseLabel) . '</strong></li>'
        . '<li><span>Resolved moderation flags</span><strong>' . e($reportsLabel) . '</strong></li>'
        . '</ul>'
        . '</div>'
        . '</details>';
}

function mask_email_address(string $email): string
{
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return $email;
    }
    $local = $parts[0];
    $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));
    return $prefix . '***@' . $parts[1];
}

/**
 * Checks whether messaging between two users is blocked in either direction.
 */
function is_chat_blocked(PDO $pdo, int $viewerId, int $otherId): array
{
    if ($viewerId <= 0 || $otherId <= 0 || $viewerId === $otherId) {
        return ['blocked' => false, 'by_me' => false, 'by_other' => false];
    }

    $stmt = $pdo->prepare(
        'SELECT blocker_id, blocked_id FROM user_blocks
         WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)'
    );
    $stmt->execute([$viewerId, $otherId, $otherId, $viewerId]);
    $rows = $stmt->fetchAll();

    $byMe = false;
    $byOther = false;
    foreach ($rows as $row) {
        if ((int)$row['blocker_id'] === $viewerId) {
            $byMe = true;
        } else {
            $byOther = true;
        }
    }

    return [
        'blocked'  => ($byMe || $byOther),
        'by_me'    => $byMe,
        'by_other' => $byOther,
    ];
}

/**
 * Blocks another user cleanly (prevents messaging, new orders, and hides their listings in Browse).
 */
function block_user_account(PDO $pdo, int $blockerId, int $blockedId, string $reason = 'Blocked by user', ?int $inquiryId = null): array
{
    if ($blockerId <= 0 || $blockedId <= 0 || $blockerId === $blockedId) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'You cannot block your own account.'];
    }

    $chk = $pdo->prepare('SELECT COUNT(*) FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
    $chk->execute([$blockerId, $blockedId]);
    if ((int)$chk->fetchColumn() === 0) {
        $cleanReason = mb_substr(trim($reason), 0, 160);
        $pdo->prepare('INSERT INTO user_blocks (blocker_id, blocked_id, inquiry_id, reason) VALUES (?, ?, ?, ?)')
            ->execute([$blockerId, $blockedId, $inquiryId, $cleanReason !== '' ? $cleanReason : 'Blocked by user']);
    }

    return [
        'ok'         => true,
        'flash_type' => 'info',
        'message'    => 'User blocked. Their listings are hidden from you and they can no longer order or message you (manage in Settings).',
    ];
}

/**
 * Removes an existing user block created by $blockerId.
 */
function unblock_user_account(PDO $pdo, int $blockerId, int $blockedId): void
{
    if ($blockerId > 0 && $blockedId > 0) {
        $pdo->prepare('DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?')
            ->execute([$blockerId, $blockedId]);
    }
}

/**
 * Submits a safety report against a listing and/or user, optionally blocking that user at the same time.
 */
function submit_safety_report(
    PDO $pdo,
    int $reporterId,
    string $reason,
    string $details = '',
    ?int $productId = null,
    ?int $reportedUserId = null,
    ?int $inquiryId = null,
    bool $alsoBlock = false
): array {
    $reason = trim($reason);
    $details = mb_substr(trim($details), 0, 1000);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 120) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Please select a valid report reason.'];
    }
    if (($productId === null || $productId <= 0) && ($reportedUserId === null || $reportedUserId <= 0)) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Missing listing or user target for report.'];
    }
    if ($reportedUserId !== null && $reportedUserId === $reporterId) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'You cannot report your own account.'];
    }

    $pdo->prepare(
        'INSERT INTO reports (reporter_id, product_id, reported_user_id, inquiry_id, reason, details, status)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $reporterId,
        ($productId !== null && $productId > 0) ? $productId : null,
        ($reportedUserId !== null && $reportedUserId > 0) ? $reportedUserId : null,
        ($inquiryId !== null && $inquiryId > 0) ? $inquiryId : null,
        $reason,
        $details !== '' ? $details : null,
        'pending',
    ]);

    $blockedNow = false;
    if ($alsoBlock && $reportedUserId !== null && $reportedUserId > 0 && $reportedUserId !== $reporterId) {
        block_user_account($pdo, $reporterId, $reportedUserId, $reason, $inquiryId);
        $blockedNow = true;
    }

    return [
        'ok'         => true,
        'flash_type' => 'success',
        'message'    => $blockedNow
            ? 'Report submitted to moderators and user blocked.'
            : 'Report submitted to MSU Plug moderators for review.',
    ];
}

/**
 * Completes a paid meetup order and decrements product stock_qty automatically
 * (marks the listing 'sold' only once the last unit is sold).
 */
function complete_order_and_update_stock(PDO $pdo, int $orderId): array
{
    $ordStmt = $pdo->prepare(
        'SELECT o.order_id, o.product_id, o.status, p.stock_qty, p.status AS product_status
         FROM orders o
         JOIN products p ON o.product_id = p.product_id
         WHERE o.order_id = ? LIMIT 1'
    );
    $ordStmt->execute([$orderId]);
    $row = $ordStmt->fetch();
    if (!$row) {
        return ['ok' => false, 'marked_sold' => false, 'remaining_stock' => 0];
    }
    if ((string)$row['status'] === 'completed') {
        return [
            'ok' => true,
            'marked_sold' => ((string)$row['product_status'] === 'sold'),
            'remaining_stock' => max(0, (int)($row['stock_qty'] ?? 0)),
        ];
    }

    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("UPDATE orders SET status = 'completed', completed_at = COALESCE(completed_at, ?) WHERE order_id = ?")
            ->execute([gmdate('Y-m-d H:i:s'), $orderId]);

        $currentStock = max(0, (int)($row['stock_qty'] ?? 1));
        $markedSold = false;
        $remaining = 0;

        if ($currentStock > 1) {
            $remaining = $currentStock - 1;
            $pdo->prepare('UPDATE products SET stock_qty = ? WHERE product_id = ?')
                ->execute([$remaining, (int)$row['product_id']]);
        } else {
            $markedSold = true;
            $remaining = 0;
            $pdo->prepare("UPDATE products SET stock_qty = 0, status = 'sold' WHERE product_id = ? AND status != 'removed'")
                ->execute([(int)$row['product_id']]);
        }

        if (!$inTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'marked_sold' => $markedSold, 'remaining_stock' => $remaining];
    } catch (Throwable $e) {
        if (!$inTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'marked_sold' => false, 'remaining_stock' => (int)($row['stock_qty'] ?? 1)];
    }
}

/**
 * Queues a ban (suspend) or deletion request for Main Administrator review.
 * Protects the Main Administrator and fellow admins from secondary-admin moderation actions.
 */
function queue_admin_action_request(PDO $pdo, array $actor, int $targetUserId, string $actionType, string $reason = '', ?int $reportId = null): array
{
    if (!in_array($actionType, ['suspend', 'delete'], true)) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Invalid moderation action requested.'];
    }
    if ($targetUserId <= 0 || $targetUserId === (int)($actor['user_id'] ?? 0)) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'You cannot perform this action on your own account.'];
    }

    $stmt = $pdo->prepare('SELECT user_id, role, status, is_primary_admin FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([$targetUserId]);
    $target = $stmt->fetch();
    if (!$target) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Target user account not found.'];
    }
    if ((int)($target['is_primary_admin'] ?? 0) === 1 || $target['role'] === 'admin') {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the Main Administrator can manage administrator accounts.'];
    }

    $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM admin_action_requests WHERE target_user_id = ? AND action_type = ? AND status = 'pending'");
    $dupStmt->execute([$targetUserId, $actionType]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $label = $actionType === 'delete' ? 'deletion' : 'ban/suspension';
        return ['ok' => false, 'flash_type' => 'info', 'message' => "A {$label} request for this account is already waiting for Main Admin approval."];
    }

    $cleanReason = mb_substr(trim($reason), 0, 255);
    $ins = $pdo->prepare(
        "INSERT INTO admin_action_requests (target_user_id, requested_by, action_type, reason, report_id, status)
         VALUES (?, ?, ?, ?, ?, 'pending')"
    );
    $ins->execute([
        $targetUserId,
        (int)$actor['user_id'],
        $actionType,
        $cleanReason !== '' ? $cleanReason : null,
        $reportId !== null && $reportId > 0 ? $reportId : null,
    ]);

    $label = $actionType === 'delete' ? 'Account deletion' : 'Account ban';
    return ['ok' => true, 'flash_type' => 'info', 'message' => "{$label} request sent to the Main Administrator for approval."];
}

/**
 * Applies or queues admin account moderation actions with Main Administrator governance.
 */
function admin_moderate_user_account(PDO $pdo, array $actor, int $targetUserId, string $operation, array $opts = []): array
{
    $isMain = is_primary_admin($actor);
    if ($targetUserId <= 0 || $targetUserId === (int)($actor['user_id'] ?? 0)) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'You cannot modify your own administrator account here.'];
    }

    $stmt = $pdo->prepare('SELECT user_id, role, status, is_primary_admin FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([$targetUserId]);
    $target = $stmt->fetch();
    if (!$target) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'User account not found.'];
    }
    if ((int)($target['is_primary_admin'] ?? 0) === 1) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'The Main Administrator account is protected and cannot be suspended, demoted, or deleted.'];
    }

    if (in_array($operation, ['make_admin', 'remove_admin'], true)) {
        if (!$isMain) {
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the Main Administrator can grant or remove administrator privileges.'];
        }
        $newRole = $operation === 'make_admin' ? 'admin' : 'seller';
        $pdo->prepare('UPDATE users SET role = ? WHERE user_id = ? AND is_primary_admin = 0')->execute([$newRole, $targetUserId]);
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'User role updated to ' . $newRole . '.'];
    }

    if ($operation === 'activate') {
        if (!$isMain) {
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the Main Administrator can lift an account ban or suspension.'];
        }
        $pdo->prepare("UPDATE users SET status = 'active' WHERE user_id = ?")->execute([$targetUserId]);
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'User account reactivated.'];
    }

    if ($operation === 'suspend') {
        if (!$isMain) {
            return queue_admin_action_request(
                $pdo,
                $actor,
                $targetUserId,
                'suspend',
                (string)($opts['reason'] ?? 'Submitted for account suspension review'),
                isset($opts['report_id']) ? (int)$opts['report_id'] : null
            );
        }
        $pdo->prepare("UPDATE users SET status = 'suspended' WHERE user_id = ? AND is_primary_admin = 0")->execute([$targetUserId]);
        if (function_exists('revoke_all_user_remember_tokens')) {
            revoke_all_user_remember_tokens($pdo, $targetUserId);
        }
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'User account suspended.'];
    }

    if ($operation === 'delete') {
        if (!$isMain) {
            return queue_admin_action_request(
                $pdo,
                $actor,
                $targetUserId,
                'delete',
                (string)($opts['reason'] ?? 'Submitted for permanent account deletion review'),
                isset($opts['report_id']) ? (int)$opts['report_id'] : null
            );
        }
        $pdo->prepare('DELETE FROM users WHERE user_id = ? AND is_primary_admin = 0')->execute([$targetUserId]);
        if (function_exists('cleanup_orphaned_records')) {
            cleanup_orphaned_records($pdo);
        }
        return ['ok' => true, 'flash_type' => 'info', 'message' => 'User account permanently deleted.'];
    }

    return ['ok' => false, 'flash_type' => 'error', 'message' => 'Unknown moderation operation.'];
}

/**
 * Allows the Main Administrator to approve or decline a pending ban/deletion request.
 */
function review_admin_action_request(PDO $pdo, array $actor, int $requestId, string $decision, string $note = ''): array
{
    if (!is_primary_admin($actor)) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the Main Administrator can approve or decline account bans and deletions.'];
    }
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Invalid review decision.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM admin_action_requests WHERE request_id = ? AND status = 'pending' LIMIT 1");
    $stmt->execute([$requestId]);
    $req = $stmt->fetch();
    if (!$req) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'Pending moderation request not found.'];
    }

    $targetId = (int)$req['target_user_id'];
    $nowUtc = gmdate('Y-m-d H:i:s');
    $cleanNote = mb_substr(trim($note), 0, 255);

    if ($decision === 'reject') {
        $pdo->prepare("UPDATE admin_action_requests SET status = 'rejected', reviewed_by = ?, admin_note = ?, reviewed_at = ? WHERE request_id = ?")
            ->execute([(int)$actor['user_id'], $cleanNote !== '' ? $cleanNote : null, $nowUtc, $requestId]);
        return ['ok' => true, 'flash_type' => 'info', 'message' => 'Account moderation request declined.'];
    }

    $tStmt = $pdo->prepare('SELECT user_id, is_primary_admin FROM users WHERE user_id = ? LIMIT 1');
    $tStmt->execute([$targetId]);
    $target = $tStmt->fetch();
    if (!$target || (int)($target['is_primary_admin'] ?? 0) === 1) {
        $pdo->prepare("UPDATE admin_action_requests SET status = 'rejected', reviewed_by = ?, admin_note = 'Protected or missing account', reviewed_at = ? WHERE request_id = ?")
            ->execute([(int)$actor['user_id'], $nowUtc, $requestId]);
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Target account cannot be modified.'];
    }

    $pdo->prepare("UPDATE admin_action_requests SET status = 'approved', reviewed_by = ?, admin_note = ?, reviewed_at = ? WHERE request_id = ?")
        ->execute([(int)$actor['user_id'], $cleanNote !== '' ? $cleanNote : null, $nowUtc, $requestId]);

    if ($req['action_type'] === 'suspend') {
        $pdo->prepare("UPDATE users SET status = 'suspended' WHERE user_id = ? AND is_primary_admin = 0")->execute([$targetId]);
        if (function_exists('revoke_all_user_remember_tokens')) {
            revoke_all_user_remember_tokens($pdo, $targetId);
        }
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'Approved: user account has been suspended.'];
    }

    $pdo->prepare('DELETE FROM users WHERE user_id = ? AND is_primary_admin = 0')->execute([$targetId]);
    if (function_exists('cleanup_orphaned_records')) {
        cleanup_orphaned_records($pdo);
    }
    return ['ok' => true, 'flash_type' => 'info', 'message' => 'Approved: user account has been permanently deleted.'];
}

/**
 * Formats the seller's specific pickup spot inside the university alongside its campus zone.
 */
function format_pickup_place(?string $pickupPlace, string $zone): string
{
    $place = trim((string)$pickupPlace);
    $zone = trim($zone);
    if ($place === '') {
        return $zone !== '' ? $zone : 'Main Gate / Student Center';
    }
    if ($zone !== '' && stripos($place, $zone) === false) {
        return $place . ' (' . $zone . ')';
    }
    return $place;
}

/**
 * Evaluates whether a completed paid order is still inside the 48-hour return window.
 */
function order_return_eligibility(array $order): array
{
    $hoursLimit = defined('RETURN_WINDOW_HOURS') ? (int)RETURN_WINDOW_HOURS : 48;
    $windowSeconds = $hoursLimit * 3600;
    if (($order['status'] ?? '') !== 'completed' || ($order['payment_status'] ?? 'unpaid') !== 'paid') {
        return ['eligible' => false, 'expired' => false, 'hours_left' => 0, 'minutes_left' => 0, 'deadline_ts' => 0];
    }

    $refTime = (string)($order['completed_at'] ?? '');
    if ($refTime === '') {
        $refTime = (string)($order['created_at'] ?? '');
    }
    $completedTs = db_timestamp($refTime);
    if ($completedTs === false) {
        return ['eligible' => false, 'expired' => false, 'hours_left' => 0, 'minutes_left' => 0, 'deadline_ts' => 0];
    }

    $deadlineTs = $completedTs + $windowSeconds;
    $remaining = $deadlineTs - time();
    if ($remaining <= 0) {
        return ['eligible' => false, 'expired' => true, 'hours_left' => 0, 'minutes_left' => 0, 'deadline_ts' => $deadlineTs];
    }

    return [
        'eligible'     => true,
        'expired'      => false,
        'hours_left'   => (int)floor($remaining / 3600),
        'minutes_left' => (int)floor(($remaining % 3600) / 60),
        'deadline_ts'  => $deadlineTs,
    ];
}

/**
 * Submits a buyer return request within the strict 48-hour post-completion window.
 */
function submit_order_return(PDO $pdo, array $order, int $buyerId, string $reason, string $details = ''): array
{
    if ((int)($order['buyer_id'] ?? 0) !== $buyerId) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the buyer on this order can request a return.'];
    }
    $elig = order_return_eligibility($order);
    if (!$elig['eligible']) {
        $msg = $elig['expired']
            ? 'The ' . (defined('RETURN_WINDOW_HOURS') ? RETURN_WINDOW_HOURS : 48) . '-hour return window for this order has expired.'
            : 'Returns are only available for completed paid orders.';
        return ['ok' => false, 'flash_type' => 'error', 'message' => $msg];
    }

    $reason = mb_substr(trim($reason), 0, 120);
    $details = mb_substr(trim($details), 0, 1000);
    if ($reason === '') {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Please select a valid return reason.'];
    }

    $orderId = (int)$order['order_id'];
    $dup = $pdo->prepare('SELECT COUNT(*) FROM order_returns WHERE order_id = ?');
    $dup->execute([$orderId]);
    if ((int)$dup->fetchColumn() > 0) {
        return ['ok' => false, 'flash_type' => 'warning', 'message' => 'A return request has already been submitted for this order.'];
    }

    $pickupPlace = trim((string)($order['meetup_location'] ?? ''));
    if ($pickupPlace === '') {
        $pickupPlace = 'Main Gate / Student Center';
    }

    $ins = $pdo->prepare(
        "INSERT INTO order_returns (order_id, buyer_id, seller_id, reason, details, pickup_place, status)
         VALUES (?, ?, ?, ?, ?, ?, 'requested')"
    );
    $ins->execute([
        $orderId,
        $buyerId,
        (int)$order['seller_id'],
        $reason,
        $details !== '' ? $details : null,
        mb_substr($pickupPlace, 0, 160),
    ]);

    return [
        'ok'         => true,
        'flash_type' => 'success',
        'message'    => '48-hour return request submitted for Order #' . $orderId . '. Drop-off point: ' . $pickupPlace . '.',
    ];
}

/**
 * Lets a seller (or admin) approve, decline, or finalize a return request.
 */
function process_order_return(PDO $pdo, array $actor, int $returnId, string $decision, string $responseNote = ''): array
{
    $stmt = $pdo->prepare(
        'SELECT r.*, o.product_id, o.seller_id AS order_seller_id
         FROM order_returns r
         JOIN orders o ON r.order_id = o.order_id
         WHERE r.return_id = ? LIMIT 1'
    );
    $stmt->execute([$returnId]);
    $ret = $stmt->fetch();
    if (!$ret) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Return request not found.'];
    }

    $isSeller = (int)$ret['seller_id'] === (int)($actor['user_id'] ?? 0);
    $isAdmin = ($actor['role'] ?? '') === 'admin';
    if (!$isSeller && !$isAdmin) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only the seller can process this return.'];
    }

    $nowUtc = gmdate('Y-m-d H:i:s');
    $cleanNote = mb_substr(trim($responseNote), 0, 255);
    $curStatus = (string)$ret['status'];

    if ($decision === 'approve' && $curStatus === 'requested') {
        $pdo->prepare("UPDATE order_returns SET status = 'approved', seller_response = ?, resolved_at = ? WHERE return_id = ?")
            ->execute([$cleanNote !== '' ? $cleanNote : null, $nowUtc, $returnId]);
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'Return approved! Meet the buyer at ' . $ret['pickup_place'] . ' to inspect and refund.'];
    }

    if ($decision === 'reject' && $curStatus === 'requested') {
        $pdo->prepare("UPDATE order_returns SET status = 'rejected', seller_response = ?, resolved_at = ? WHERE return_id = ?")
            ->execute([$cleanNote !== '' ? $cleanNote : null, $nowUtc, $returnId]);
        return ['ok' => true, 'flash_type' => 'info', 'message' => 'Return request declined.'];
    }

    if ($decision === 'returned' && in_array($curStatus, ['requested', 'approved'], true)) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE order_returns SET status = 'returned', seller_response = COALESCE(?, seller_response), resolved_at = ? WHERE return_id = ?")
                ->execute([$cleanNote !== '' ? $cleanNote : null, $nowUtc, $returnId]);
            $pdo->prepare("UPDATE products SET stock_qty = stock_qty + 1, status = CASE WHEN status = 'sold' THEN 'available' ELSE status END WHERE product_id = ? AND status != 'removed'")
                ->execute([(int)$ret['product_id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Could not finalize return.'];
        }
        return ['ok' => true, 'flash_type' => 'success', 'message' => 'Item return & refund confirmed for Order #' . (int)$ret['order_id'] . '. Stock restored.'];
    }

    return ['ok' => false, 'flash_type' => 'warning', 'message' => 'Return request cannot transition from ' . $curStatus . ' to ' . $decision . '.'];
}

function redirect_to(string $url): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Location: ' . $url);
    exit;
}
