<?php
/**
 * UCMS In-App Notification Bell & Dropdown Component
 * Pure PHP & HTML5, Vanilla JavaScript driven
 */

if (!isset($inAppNotifications)) {
    $uid  = (int)($user['id'] ?? 0);
    $role = $user['role'] ?? 'student';
    $did  = $user['department_id'] ?? null;

    try {
        $nStmt = $pdo->prepare("
            SELECT n.*, 
                   COALESCE(nr.id IS NOT NULL OR n.is_read = 1, 0) AS is_user_read
            FROM notifications n
            LEFT JOIN notification_reads nr ON n.id = nr.notification_id AND nr.user_id = :uid
            WHERE (n.user_id = :uid)
               OR (n.user_id IS NULL AND (n.role = 'all' OR n.role = :role) 
                   AND (n.department_id IS NULL OR n.department_id = :did))
            ORDER BY n.created_at DESC
            LIMIT 25
        ");
        $nStmt->execute([':uid' => $uid, ':role' => $role, ':did' => $did]);
        $inAppNotifications = $nStmt->fetchAll();

        $inAppUnreadCount = 0;
        foreach ($inAppNotifications as $notif) {
            if (!$notif['is_user_read']) $inAppUnreadCount++;
        }
    } catch (Exception $e) {
        $inAppNotifications = [];
        $inAppUnreadCount = 0;
    }
}
?>
<meta name="csrf-token" content="<?= htmlspecialchars(getCsrfToken()); ?>">
<div class="relative inline-block text-left" id="ucms-notifications-wrapper">
  <button type="button" onclick="toggleNotificationDropdown(event)" id="notif-bell-btn" class="relative p-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 hover:text-blue-900 transition-colors cursor-pointer shadow-2xs" aria-label="Notifications" title="Notifications">
    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>
    <span id="notif-unread-badge" class="<?= ($inAppUnreadCount > 0) ? '' : 'hidden'; ?> absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-600 text-white text-[10px] font-black flex items-center justify-center border-2 border-white animate-pulse">
      <?= $inAppUnreadCount; ?>
    </span>
  </button>

  <div id="notifications-dropdown" class="hidden absolute right-0 mt-2 w-80 sm:w-96 bg-white rounded-2xl shadow-xl border border-slate-200 z-50 overflow-hidden" onclick="event.stopPropagation()">
    <div class="px-4 py-3 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
      <div class="flex items-center gap-2">
        <span class="text-xs font-black text-slate-800 uppercase tracking-wider">Campus Alerts</span>
        <span id="notif-header-count" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-900"><?= $inAppUnreadCount; ?> unread</span>
      </div>
      <button type="button" onclick="markAllNotificationsRead()" class="text-[11px] font-bold text-blue-900 hover:text-blue-950 hover:underline cursor-pointer">
        Mark all as read
      </button>
    </div>
    <div id="notifications-list" class="max-h-80 overflow-y-auto divide-y divide-slate-100">
      <?php if (empty($inAppNotifications)): ?>
        <div class="py-8 px-4 text-center text-xs text-slate-500 font-medium">
          No notifications right now.
        </div>
      <?php else: ?>
        <?php foreach ($inAppNotifications as $notif): ?>
          <div class="p-3.5 hover:bg-slate-50 transition-colors cursor-pointer notif-row <?= empty($notif['is_user_read']) ? 'bg-blue-50/50' : ''; ?>" data-id="<?= (int)$notif['id']; ?>" onclick="markNotificationRead(<?= (int)$notif['id']; ?>, '<?= htmlspecialchars($notif['link_url'] ?? '', ENT_QUOTES); ?>')">
            <div class="flex items-start justify-between gap-2">
              <span class="text-xs font-bold text-slate-900 leading-snug"><?= htmlspecialchars($notif['title']); ?></span>
              <?php if (empty($notif['is_user_read'])): ?>
                <span class="w-2 h-2 rounded-full bg-blue-600 shrink-0 mt-1"></span>
              <?php endif; ?>
            </div>
            <p class="text-[11px] text-slate-600 mt-1 line-clamp-2"><?= htmlspecialchars($notif['message']); ?></p>
            <div class="flex items-center justify-between mt-2 pt-1">
              <span class="text-[9.5px] font-bold uppercase tracking-wider px-1.5 py-0.2 rounded bg-slate-100 text-slate-600"><?= htmlspecialchars($notif['type']); ?></span>
              <span class="text-[10px] text-slate-400 font-mono"><?= date('M d, H:i', strtotime($notif['created_at'])); ?></span>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

