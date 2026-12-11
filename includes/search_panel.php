<?php
/**
 * UCMS Reusable Server-Side Search, Filter & Pagination Panel
 * Enforces role-based scope restrictions on both UI and server-side SQL (actions.php?action=search_records).
 * Pure HTML5, CSS3, Vanilla JavaScript & PHP 8+.
 */

$spRole = $user['role'] ?? 'student';
$spScopes = match ($spRole) {
    'student' => [
        'handouts'             => 'Course Handouts',
        'courses'              => 'Enrolled Courses',
        'assignment_deadlines' => 'Assignment Deadlines',
        'quiz_deadlines'       => 'Quiz Deadlines',
        'timetables'           => 'Timetable Slots',
        'notifications'        => 'Notifications',
    ],
    'teacher' => [
        'handouts'             => 'Uploaded Handouts',
        'courses'              => 'Assigned Courses',
        'assignment_deadlines' => 'Assignment Deadlines',
        'quiz_deadlines'       => 'Quiz Deadlines',
        'announcements'        => 'Announcements',
        'inquiries'            => 'Student Inquiries',
        'timetables'           => 'Teaching Timetable',
        'notifications'        => 'Notifications',
    ],
    'hod' => [
        'faculty'              => 'Department Faculty',
        'students'             => 'Department Students',
        'courses'              => 'Department Courses',
        'handouts'             => 'Department Handouts',
        'timetables'           => 'Department Timetable',
        'assignment_deadlines' => 'Assignment Deadlines',
        'quiz_deadlines'       => 'Quiz Deadlines',
        'announcements'        => 'Department Announcements',
        'inquiries'            => 'Student Inquiries',
        'audit_logs'           => 'Department Activity Logs',
        'notifications'        => 'Notifications',
    ],
    'admin' => [
        'users'                => 'All Users',
        'students'             => 'Students',
        'faculty'              => 'Faculty',
        'departments'          => 'Departments',
        'courses'              => 'Courses',
        'handouts'             => 'Handouts',
        'announcements'        => 'Announcements',
        'assignment_deadlines' => 'Assignment Deadlines',
        'quiz_deadlines'       => 'Quiz Deadlines',
        'timetables'           => 'Master Timetable',
        'inquiries'            => 'Student Inquiries',
        'notifications'        => 'Notifications',
        'audit_logs'           => 'System Audit Logs',
    ],
    default => ['announcements' => 'Announcements'],
};
?>
<div class="flex justify-end mb-2">
  <button type="button" onclick="document.getElementById('ucms-global-search-panel').classList.toggle('hidden')" class="px-3.5 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold shadow-2xs cursor-pointer flex items-center gap-1.5">
    <span>🔍</span>
    <span>Toggle Academic Search &amp; Filter</span>
  </button>
</div>
<section id="ucms-global-search-panel" class="hidden bg-white rounded-2xl border border-slate-200 p-5 shadow-xs space-y-4">
  <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-slate-100">
    <div>
      <span class="text-[10px] font-black uppercase tracking-wider text-blue-900 bg-blue-50 px-2 py-0.5 rounded-full border border-blue-200">Server-Side Search &amp; Filter</span>
      <h3 class="text-base font-black text-slate-900 mt-1">Academic Repository &amp; Records Explorer</h3>
    </div>
    <span id="ucms-search-count" class="text-xs font-mono font-bold text-slate-500">Ready</span>
  </div>

  <form id="ucms-server-search-form" onsubmit="ucmsRunSearch(1, event)" class="space-y-3">
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
      <div>
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Search Scope</label>
        <select id="ucms-s-scope" name="scope" onchange="ucmsRunSearch(1)" class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-slate-50">
          <?php foreach ($spScopes as $k => $label): ?>
            <option value="<?= htmlspecialchars($k); ?>"><?= htmlspecialchars($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="lg:col-span-2">
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Keyword Search</label>
        <input type="text" id="ucms-s-q" name="q" placeholder="Search by title, code, name, room, email..." class="w-full text-xs p-2.5 border border-slate-200 rounded-xl bg-slate-50">
      </div>

      <div>
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Deadline / Read Status</label>
        <select id="ucms-s-status" name="status_filter" class="w-full text-xs font-bold p-2.5 border border-slate-200 rounded-xl bg-slate-50">
          <option value="">Any Status</option>
          <option value="upcoming">Upcoming Deadlines</option>
          <option value="past">Past Deadlines</option>
          <option value="unread">Unread Notifications</option>
          <option value="read">Read Notifications</option>
          <option value="active">Active Accounts</option>
          <option value="Pending Review">Pending Inquiries</option>
          <option value="Resolved">Resolved Inquiries</option>
        </select>
      </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
      <div>
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">From Date</label>
        <input type="date" id="ucms-s-from" name="date_from" class="w-full text-xs p-2 border border-slate-200 rounded-xl bg-slate-50">
      </div>
      <div>
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">To Date</label>
        <input type="date" id="ucms-s-to" name="date_to" class="w-full text-xs p-2 border border-slate-200 rounded-xl bg-slate-50">
      </div>
      <?php if ($spRole === 'admin' && !empty($departments)): ?>
      <div>
        <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Department</label>
        <select id="ucms-s-dept" name="department_id" class="w-full text-xs font-bold p-2 border border-slate-200 rounded-xl bg-slate-50">
          <option value="0">All Departments</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id']; ?>"><?= htmlspecialchars($d['name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div class="flex items-center gap-2">
        <button type="submit" class="px-4 py-2 bg-blue-900 hover:bg-blue-950 text-white text-xs font-bold rounded-xl cursor-pointer">Search</button>
        <button type="button" onclick="ucmsResetSearch()" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold rounded-xl cursor-pointer">Reset</button>
      </div>
    </div>
  </form>

  <div id="ucms-search-results" class="overflow-x-auto border border-slate-200 rounded-xl bg-slate-50/50 p-3 text-xs text-slate-600">
    Use the search &amp; filter controls above to query authorized records from MySQL.
  </div>

  <div id="ucms-search-pagination" class="hidden flex items-center justify-between pt-2 text-xs">
    <button type="button" id="ucms-prev-page" onclick="ucmsChangeSearchPage(-1)" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white font-bold text-slate-700 cursor-pointer">← Previous</button>
    <span id="ucms-page-info" class="font-mono font-bold text-slate-600">Page 1 of 1</span>
    <button type="button" id="ucms-next-page" onclick="ucmsChangeSearchPage(1)" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white font-bold text-slate-700 cursor-pointer">Next →</button>
  </div>
</section>

