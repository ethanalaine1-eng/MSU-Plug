<?php
/**
 * Buyer & Seller Inquiries / Threaded Messaging Center
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

// Fetch all inquiry threads involving current user (as buyer or seller)
$threadsStmt = $pdo->prepare(
    "SELECT i.inquiry_id, i.buyer_id, i.product_id, i.status AS inquiry_status, i.created_at,
            p.title AS product_title, p.price, p.status AS product_status, p.seller_id, p.image_path,
            buyer.full_name AS buyer_name, seller.full_name AS seller_name,
            (SELECT COUNT(*) FROM messages m WHERE m.inquiry_id = i.inquiry_id AND m.receiver_id = ? AND m.is_read = 0) AS unread_count,
            (SELECT m2.message_text FROM messages m2 WHERE m2.inquiry_id = i.inquiry_id ORDER BY m2.message_id DESC LIMIT 1) AS last_message
     FROM inquiries i
     JOIN products p ON i.product_id = p.product_id
     JOIN users buyer ON i.buyer_id = buyer.user_id
     JOIN users seller ON p.seller_id = seller.user_id
     WHERE i.buyer_id = ? OR p.seller_id = ?
     ORDER BY i.inquiry_id DESC"
);
$threadsStmt->execute([$userId, $userId, $userId]);
$threads = $threadsStmt->fetchAll();

$activeInquiryId = (int)($_GET['inquiry'] ?? $_POST['inquiry_id'] ?? ($threads[0]['inquiry_id'] ?? 0));
$activeThread = null;
foreach ($threads as $t) {
    if ((int)$t['inquiry_id'] === $activeInquiryId) {
        $activeThread = $t;
        break;
    }
}

// Handle sending reply or closing inquiry
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $activeThread) {
    verify_csrf();
    $action = $_POST['action'] ?? 'send_reply';

    if ($action === 'send_reply') {
        $isBuyer = ((int)$activeThread['buyer_id'] === $userId);
        $receiverId = $isBuyer ? (int)$activeThread['seller_id'] : (int)$activeThread['buyer_id'];

        $blockCheck = is_chat_blocked($pdo, $userId, $receiverId);
        if ($blockCheck['blocked']) {
            set_flash('error', $blockCheck['by_me']
                ? 'You blocked this user. Unblock them to send messages again.'
                : 'You cannot reply because the other user blocked messaging.');
            redirect_to('messages.php?inquiry=' . $activeInquiryId);
        }

        $text = trim((string)($_POST['message_text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 2000) {
            set_flash('error', 'Message must be between 1 and 2,000 characters.');
            redirect_to('messages.php?inquiry=' . $activeInquiryId);
        }

        $allowContacts = has_paid_order_between($pdo, $userId, $receiverId, (int)$activeThread['product_id']);
        $filtered = sanitize_offplatform_contact($text, $allowContacts);
        $text = $filtered['text'];

        $ins = $pdo->prepare(
            'INSERT INTO messages (inquiry_id, sender_id, receiver_id, product_id, message_text, is_read)
             VALUES (?, ?, ?, ?, ?, 0)'
        );
        $ins->execute([$activeInquiryId, $userId, $receiverId, (int)$activeThread['product_id'], $text]);

        // If seller replies, mark inquiry as responded
        if (!$isBuyer && $activeThread['inquiry_status'] === 'open') {
            $pdo->prepare("UPDATE inquiries SET status = 'responded' WHERE inquiry_id = ?")->execute([$activeInquiryId]);
        }

        if ($filtered['redacted']) {
            set_flash('warning', 'Numbers, spelled-out numbers, and external links are banned until an order is paid on MSU Plug.');
        }

        redirect_to('messages.php?inquiry=' . $activeInquiryId);
    }

    if ($action === 'close_inquiry') {
        $pdo->prepare("UPDATE inquiries SET status = 'closed' WHERE inquiry_id = ?")->execute([$activeInquiryId]);
        set_flash('info', 'Enquiry marked as closed.');
        redirect_to('messages.php?inquiry=' . $activeInquiryId);
    }

    if ($action === 'block_user') {
        $otherId = ((int)$activeThread['buyer_id'] === $userId)
            ? (int)$activeThread['seller_id']
            : (int)$activeThread['buyer_id'];
        if ($otherId > 0 && $otherId !== $userId) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
            $chk->execute([$userId, $otherId]);
            if ((int)$chk->fetchColumn() === 0) {
                $pdo->prepare('INSERT INTO user_blocks (blocker_id, blocked_id, inquiry_id, reason) VALUES (?, ?, ?, ?)')
                    ->execute([$userId, $otherId, $activeInquiryId, 'Blocked from chat']);
            }
            set_flash('info', 'Messaging with this user is now blocked.');
        }
        redirect_to('messages.php?inquiry=' . $activeInquiryId);
    }

    if ($action === 'unblock_user') {
        $otherId = ((int)$activeThread['buyer_id'] === $userId)
            ? (int)$activeThread['seller_id']
            : (int)$activeThread['buyer_id'];
        $pdo->prepare('DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?')->execute([$userId, $otherId]);
        set_flash('success', 'User unblocked. You can message each other again.');
        redirect_to('messages.php?inquiry=' . $activeInquiryId);
    }

    if ($action === 'report_chat') {
        $otherId = ((int)$activeThread['buyer_id'] === $userId)
            ? (int)$activeThread['seller_id']
            : (int)$activeThread['buyer_id'];
        $reason = trim((string)($_POST['reason'] ?? ''));
        $details = mb_substr(trim((string)($_POST['details'] ?? '')), 0, 600);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 120) {
            set_flash('error', 'Please choose a valid report reason.');
            redirect_to('messages.php?inquiry=' . $activeInquiryId);
        }
        $pdo->prepare(
            'INSERT INTO reports (reporter_id, product_id, reported_user_id, inquiry_id, reason, details, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            (int)$activeThread['product_id'],
            $otherId,
            $activeInquiryId,
            $reason,
            $details !== '' ? $details : null,
            'pending',
        ]);

        if (!empty($_POST['also_block']) && $otherId > 0 && $otherId !== $userId) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
            $chk->execute([$userId, $otherId]);
            if ((int)$chk->fetchColumn() === 0) {
                $pdo->prepare('INSERT INTO user_blocks (blocker_id, blocked_id, inquiry_id, reason) VALUES (?, ?, ?, ?)')
                    ->execute([$userId, $otherId, $activeInquiryId, mb_substr($reason, 0, 160)]);
            }
        }
        set_flash('success', 'Chat report submitted to MSU Plug moderators.');
        redirect_to('messages.php?inquiry=' . $activeInquiryId);
    }
}

$messages = [];
if ($activeThread) {
    // Mark incoming messages in this thread as read
    $pdo->prepare('UPDATE messages SET is_read = 1 WHERE inquiry_id = ? AND receiver_id = ? AND is_read = 0')
        ->execute([$activeInquiryId, $userId]);

    $msgStmt = $pdo->prepare(
        'SELECT m.*, u.full_name AS sender_name
         FROM messages m
         JOIN users u ON m.sender_id = u.user_id
         WHERE m.inquiry_id = ?
         ORDER BY m.message_id ASC'
    );
    $msgStmt->execute([$activeInquiryId]);
    $messages = $msgStmt->fetchAll();
}

$pageTitle = 'Messages & Enquiries';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>Enquiries &amp; Messages</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Item-specific conversations between Maseno buyers and sellers.</p>
        </div>
        <a href="index.php" class="btn btn-outline">Browse Listings</a>
    </div>

    <?php if (empty($threads)): ?>
        <div class="empty-state">
            <h3>No conversations yet</h3>
            <p>When you send an enquiry on a listing or a buyer contacts you, your threads will appear here.</p>
            <a href="index.php" class="btn btn-primary mt-1">Explore Marketplace</a>
        </div>
    <?php else: ?>
        <div class="messages-layout">
            <aside class="thread-list" aria-label="Conversation threads">
                <?php foreach ($threads as $t): ?>
                    <?php
                    $isActive = (int)$t['inquiry_id'] === $activeInquiryId;
                    $otherName = ((int)$t['buyer_id'] === $userId) ? pii_decrypt($t['seller_name']) : pii_decrypt($t['buyer_name']);
                    $roleTag = ((int)$t['buyer_id'] === $userId) ? 'Seller' : 'Buyer';
                    ?>
                    <a href="messages.php?inquiry=<?= (int)$t['inquiry_id'] ?>" class="thread-item <?= $isActive ? 'active' : '' ?>">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.4rem;">
                            <strong><?= e($t['product_title']) ?></strong>
                            <?php if ((int)$t['unread_count'] > 0): ?>
                                <span class="nav-pill"><?= (int)$t['unread_count'] ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="text-muted" style="font-size:0.8rem; margin:0.2rem 0;">
                            <?= e($roleTag) ?>: <?= e($otherName) ?> &bull; <?= format_kes($t['price']) ?>
                        </div>
                        <div style="font-size:0.82rem; color:var(--text-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                            <?= e($t['last_message'] ?? '') ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </aside>

            <section class="card">
                <?php if ($activeThread): ?>
                    <?php
                    $otherName = ((int)$activeThread['buyer_id'] === $userId) ? pii_decrypt($activeThread['seller_name']) : pii_decrypt($activeThread['buyer_name']);
                    $otherId = ((int)$activeThread['buyer_id'] === $userId) ? (int)$activeThread['seller_id'] : (int)$activeThread['buyer_id'];
                    $threadHasPaidOrder = has_paid_order_between($pdo, $userId, $otherId, (int)$activeThread['product_id']);
                    $blockState = is_chat_blocked($pdo, $userId, $otherId);
                    ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem; padding-bottom:0.75rem; border-bottom:1px solid var(--border);">
                        <div class="table-item">
                            <img src="<?= e(product_image_url($activeThread['image_path'])) ?>" alt="">
                            <div>
                                <a href="product.php?id=<?= (int)$activeThread['product_id'] ?>" style="font-weight:700; font-size:1.02rem; color:var(--text);">
                                    <?= e($activeThread['product_title']) ?>
                                </a>
                                <div class="text-muted" style="font-size:0.84rem;">
                                    Chat with <strong><?= e($otherName) ?></strong> &bull;
                                    <strong><?= format_kes($activeThread['price']) ?></strong> &bull;
                                    <span class="badge <?= status_badge_class($activeThread['inquiry_status']) ?>"><?= e($activeThread['inquiry_status']) ?></span>
                                </div>
                            </div>
                        </div>

                        <div style="display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
                            <button type="button" class="btn btn-sm btn-outline" data-open-modal="chatReportModal" style="color:var(--danger); border-color:#fecaca;">
                                Report
                            </button>
                            <form method="post" action="messages.php?inquiry=<?= $activeInquiryId ?>" style="margin:0;"
                                  data-confirm="<?= $blockState['by_me'] ? 'Unblock messaging with this user?' : 'Block this user from messaging you?' ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= $blockState['by_me'] ? 'unblock_user' : 'block_user' ?>">
                                <input type="hidden" name="inquiry_id" value="<?= $activeInquiryId ?>">
                                <button type="submit" class="btn btn-sm btn-outline">
                                    <?= $blockState['by_me'] ? 'Unblock' : 'Block' ?>
                                </button>
                            </form>
                            <?php if ($activeThread['inquiry_status'] !== 'closed'): ?>
                                <form method="post" action="messages.php?inquiry=<?= $activeInquiryId ?>" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="close_inquiry">
                                    <input type="hidden" name="inquiry_id" value="<?= $activeInquiryId ?>">
                                    <button type="submit" class="btn btn-sm btn-outline">Mark Closed</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!$threadHasPaidOrder): ?>
                        <div class="safety-box mt-1" style="font-size:0.8rem; padding:0.55rem 0.8rem;">
                            Keep deals on MSU Plug: numbers, spelled-out numbers, and external links are blocked until an order is paid on-platform.
                        </div>
                    <?php endif; ?>

                    <div class="chat-box" id="chatBox">
                        <?php foreach ($messages as $m): ?>
                            <?php $isMine = (int)$m['sender_id'] === $userId; ?>
                            <div class="msg-bubble <?= $isMine ? 'mine' : 'theirs' ?>">
                                <div><?= nl2br(e($m['message_text'])) ?></div>
                                <span class="msg-time">
                                    <?= $isMine ? 'You' : e_pii($m['sender_name']) ?> &bull; <?= e(time_ago($m['sent_at'])) ?> (<?= e(format_local_time($m['sent_at'])) ?>)
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($blockState['blocked']): ?>
                        <div class="alert alert-warning" style="margin:0; display:flex; justify-content:space-between; align-items:center; gap:0.6rem; flex-wrap:wrap;">
                            <span>
                                <?= $blockState['by_me']
                                    ? 'You blocked messaging with ' . e($otherName) . '.'
                                    : 'Messaging is disabled because ' . e($otherName) . ' blocked this conversation.' ?>
                            </span>
                            <?php if ($blockState['by_me']): ?>
                                <form method="post" action="messages.php?inquiry=<?= $activeInquiryId ?>" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="unblock_user">
                                    <input type="hidden" name="inquiry_id" value="<?= $activeInquiryId ?>">
                                    <button type="submit" class="btn btn-sm btn-outline">Unblock User</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <form method="post" action="messages.php?inquiry=<?= $activeInquiryId ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="send_reply">
                            <input type="hidden" name="inquiry_id" value="<?= $activeInquiryId ?>">
                            <div style="display:flex; gap:0.6rem; align-items:flex-end;">
                                <textarea name="message_text" rows="2" class="form-control" required placeholder="<?= $threadHasPaidOrder ? "Write a reply... (e.g., Let's meet at Main Gate at 3 PM)" : "Write a reply... (e.g., Let's meet at Main Gate this afternoon)" ?>"></textarea>
                                <button type="submit" class="btn btn-primary">Send</button>
                            </div>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($activeThread): ?>
            <div class="modal-backdrop" id="chatReportModal" role="dialog" aria-modal="true" aria-labelledby="chatReportTitle">
                <div class="modal-card">
                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <h3 id="chatReportTitle" style="margin:0;">Report User in Chat</h3>
                        <button type="button" class="alert-close" data-close-modal>&times;</button>
                    </div>
                    <p class="text-muted" style="font-size:0.86rem;">
                        Report suspicious messages or scam attempts by <strong><?= e($otherName) ?></strong> to MSU Plug administrators.
                    </p>
                    <form method="post" action="messages.php?inquiry=<?= $activeInquiryId ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="report_chat">
                        <input type="hidden" name="inquiry_id" value="<?= $activeInquiryId ?>">
                        <div class="form-group">
                            <label for="chatReportReason">Reason</label>
                            <select id="chatReportReason" name="reason" class="form-control" required>
                                <option value="">Select a reason...</option>
                                <option value="Off-platform scam / bypass attempt">Off-platform scam / bypass attempt</option>
                                <option value="Harassment or abusive messages">Harassment or abusive messages</option>
                                <option value="Fake payment claim or M-Pesa scam">Fake payment claim or M-Pesa scam</option>
                                <option value="No-show or unsafe meetup request">No-show or unsafe meetup request</option>
                                <option value="Other chat safety issue">Other chat safety issue</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="chatReportDetails">Additional Details</label>
                            <textarea id="chatReportDetails" name="details" rows="3" class="form-control" placeholder="Briefly describe what happened in this chat..."></textarea>
                        </div>
                        <?php if (!$blockState['by_me']): ?>
                            <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                                <input type="checkbox" id="alsoBlockUser" name="also_block" value="1" checked style="width:16px; height:16px; accent-color:var(--primary);">
                                <label for="alsoBlockUser" style="margin:0; font-weight:500; cursor:pointer;">Also block <?= e($otherName) ?> from messaging me</label>
                            </div>
                        <?php endif; ?>
                        <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                            <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                            <button type="submit" class="btn btn-danger">Submit Report</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
