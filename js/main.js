/**
 * UCMS UNIFIED 5-IN-1 DIGITAL CAMPUS PORTAL - CLIENT ENGINE
 * Pure Vanilla JavaScript (Zero external dependencies)
 */

// Global CSRF Auto-Injector for all POST fetch() calls
(function () {
  const originalFetch = window.fetch;
  window.fetch = function (resource, init) {
    const meta = document.querySelector('meta[name="csrf-token"]');
    const token = meta ? meta.getAttribute('content') : '';
    if (token && init && (init.method || 'GET').toUpperCase() === 'POST') {
      init.headers = new Headers(init.headers || {});
      if (!init.headers.has('X-CSRF-Token')) {
        init.headers.set('X-CSRF-Token', token);
      }
      if (init.body instanceof FormData && !init.body.has('csrf_token')) {
        init.body.append('csrf_token', token);
      }
    }
    return originalFetch.call(this, resource, init);
  };
})();

document.addEventListener('DOMContentLoaded', () => {
  // 1. Mobile Hamburger Drawer
  const hamburger = document.getElementById('ucms-hamburger-btn');
  const mobileDrawer = document.getElementById('ucms-mobile-drawer');
  if (hamburger && mobileDrawer) {
    hamburger.addEventListener('click', () => {
      mobileDrawer.classList.toggle('open');
    });
  }

  // 2. Role Switcher Tabs & Quick Credentials
  const roleTabs = document.querySelectorAll('.role-tab-btn');
  const roleInput = document.getElementById('login-role-input');
  const usernameInput = document.getElementById('login-username');
  const passwordInput = document.getElementById('login-password');
  const roleContextText = document.getElementById('role-context-description');
  const activeRoleBadge = document.getElementById('active-role-badge');

  function selectRole(role) {
    if (!['student', 'teacher', 'hod', 'admin'].includes(role)) return;
    
    roleTabs.forEach(tab => {
      const isCurrent = tab.dataset.role === role;
      tab.classList.toggle('active', isCurrent);
      tab.style.background = isCurrent ? '#1e3a8a' : '#f1f5f9';
      tab.style.color = isCurrent ? '#ffffff' : '#334155';
    });

    if (roleInput) roleInput.value = role;
    if (activeRoleBadge) activeRoleBadge.textContent = role.toUpperCase();
  }

  roleTabs.forEach(tab => {
    tab.addEventListener('click', () => {
      selectRole(tab.dataset.role);
    });
  });

  // Direct Gateway Cards on public left hero
  document.querySelectorAll('.gateway-card').forEach(card => {
    card.addEventListener('click', () => {
      const role = card.dataset.role;
      selectRole(role);
      const loginCard = document.getElementById('institutional-login-card');
      if (loginCard) {
        loginCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    });
  });

  // Demo Pill Click Handlers - Instant Credential Filling
  document.querySelectorAll('.quick-demo-pill').forEach(pill => {
    pill.addEventListener('click', () => {
      const role = pill.dataset.role;
      selectRole(role);
      if (pill.dataset.username && usernameInput) {
        usernameInput.value = pill.dataset.username;
      }
      if (passwordInput) {
        passwordInput.value = 'password123';
      }
    });
  });

  // 3. Password Eye Toggle
  const togglePassBtn = document.getElementById('toggle-password-btn');
  if (togglePassBtn && passwordInput) {
    togglePassBtn.addEventListener('click', () => {
      const isPass = passwordInput.getAttribute('type') === 'password';
      passwordInput.setAttribute('type', isPass ? 'text' : 'password');
      togglePassBtn.textContent = isPass ? '🔒 Hide' : '👁 Show';
    });
  }

  // 4. First-Time Password Enforcement Modal
  const firstLoginModal = document.getElementById('first-login-modal');
  const passwordChangeForm = document.getElementById('password-change-form');
  if (passwordChangeForm) {
    passwordChangeForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const newPass = document.getElementById('new-password-input').value;
      const confPass = document.getElementById('confirm-password-input').value;
      const feedback = document.getElementById('password-change-feedback');

      if (newPass.length < 8) {
        if (feedback) feedback.textContent = 'Password must be at least 8 characters.';
        return;
      }
      if (newPass !== confPass) {
        if (feedback) feedback.textContent = 'Passwords do not match.';
        return;
      }

      const formData = new FormData(passwordChangeForm);
      try {
        const res = await fetch('change_password.php', {
          method: 'POST',
          body: formData,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (data.success) {
          if (firstLoginModal) firstLoginModal.classList.remove('open');
          alert('Security setup complete! Your default password has been updated.');
          window.location.reload();
        } else {
          if (feedback) feedback.textContent = data.message || 'Error updating password.';
        }
      } catch (err) {
        if (feedback) feedback.textContent = 'Failed to communicate with server.';
      }
    });
  }

  // 5. Unread Notice Center - Expanding decrements counter
  document.querySelectorAll('.announcement-card').forEach(card => {
    card.addEventListener('click', async () => {
      const isUnread = card.dataset.unread === '1';
      const content = card.querySelector('.announcement-body');
      if (content) content.classList.toggle('hidden');

      if (isUnread) {
        card.dataset.unread = '0';
        card.classList.remove('border-amber-300', 'bg-amber-50/20');
        const badge = card.querySelector('.unread-indicator');
        if (badge) badge.remove();

        const counter = document.getElementById('unread-notices-counter');
        if (counter) {
          let count = parseInt(counter.textContent || '0', 10);
          if (count > 0) counter.textContent = (count - 1).toString();
        }

        // Call backend mark read
        try {
          const body = new FormData();
          body.append('action', 'mark_read');
          body.append('announcement_id', card.dataset.id);
          fetch('actions.php', { method: 'POST', body });
        } catch (e) {}
      }
    });
  });

  // 6. Academic Issue Report (Max 3/Week Quota)
  const reportForm = document.getElementById('student-report-form');
  if (reportForm) {
    reportForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(reportForm);
      formData.append('action', 'submit_report');

      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert('Report Submitted! ' + data.message + ' Remaining weekly quota: ' + data.remaining);
          window.location.reload();
        } else {
          alert('Submission Error: ' + data.error);
        }
      } catch (err) {
        alert('Could not submit report. Network failure.');
      }
    });
  }

  // 7. Faculty Handout Upload & Replacement Engine
  const handoutForm = document.getElementById('faculty-handout-form');
  if (handoutForm) {
    handoutForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(handoutForm);
      formData.append('action', 'upload_handout');

      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert(data.message);
          window.location.reload();
        } else {
          alert('Error: ' + data.error);
        }
      } catch (e) {
        alert('Upload request failed.');
      }
    });
  }

  // 8. HOD Master Timetable Conflict Detection
  const timetableForm = document.getElementById('hod-timetable-form');
  if (timetableForm) {
    timetableForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(timetableForm);
      formData.append('action', 'add_timetable');

      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert('Schedule Validated! ' + data.message);
          window.location.reload();
        } else {
          alert('CONFLICT DETECTED!\n\n' + data.error);
        }
      } catch (e) {
        alert('Server validation error.');
      }
    });
  }

  // 9. Admin Cohort Promotion Engine
  const cohortPromoteBtn = document.getElementById('btn-promote-cohort');
  const cohortGraduateBtn = document.getElementById('btn-graduate-cohort');
  
  async function handleCohortAction(actionType) {
    const deptSelect = document.getElementById('cohort-dept-select');
    const semSelect = document.getElementById('cohort-semester-select');
    if (!deptSelect || !semSelect) return;

    const deptId = deptSelect.value;
    const sem = semSelect.value;

    const confirmMsg = actionType === 'graduate' 
      ? `Confer degrees and graduate all Semester 8 students of Department ID ${deptId} to Alumni?`
      : `Promote all active students of Department ID ${deptId} from Semester ${sem} to Semester ${parseInt(sem)+1}?`;

    if (!confirm(confirmMsg)) return;

    const body = new FormData();
    body.append('action', 'promote_cohort');
    body.append('department_id', deptId);
    body.append('semester', sem);
    body.append('action_type', actionType);

    try {
      const res = await fetch('actions.php', { method: 'POST', body });
      const data = await res.json();
      if (data.success) {
        alert(data.message);
        window.location.reload();
      } else {
        alert('Promotion error: ' + data.error);
      }
    } catch (e) {
      alert('Network error executing cohort upgrade.');
    }
  }

  if (cohortPromoteBtn) {
    cohortPromoteBtn.addEventListener('click', () => handleCohortAction('promote'));
  }
  if (cohortGraduateBtn) {
    cohortGraduateBtn.addEventListener('click', () => handleCohortAction('graduate'));
  }

  // 10. Handout Replacement Reason Dynamic Visibility Toggle
  const replaceSelect = document.getElementById('replace-handout-select');
  const replaceReasonContainer = document.getElementById('replacement-reason-container');
  if (replaceSelect && replaceReasonContainer) {
    const updateReplaceVisibility = () => {
      const isReplacing = replaceSelect.value !== '0';
      replaceReasonContainer.style.display = isReplacing ? 'block' : 'none';
      const reasonInput = replaceReasonContainer.querySelector('input[name="replacement_reason"]');
      if (reasonInput) reasonInput.required = isReplacing;
    };
    replaceSelect.addEventListener('change', updateReplaceVisibility);
    updateReplaceVisibility();
  }

  // 11. HOD Course Allocation AJAX Handler
  const allocForm = document.getElementById('hod-allocation-form');
  if (allocForm) {
    allocForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(allocForm);
      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert('Allocation Successful!\n\n' + data.message);
          window.location.reload();
        } else {
          alert('Allocation Error: ' + data.error);
        }
      } catch (err) {
        alert('Network error submitting course allocation.');
      }
    });
  }

  // 12. Admin Public CMS Settings Live Update Handler
  const cmsForm = document.getElementById('admin-cms-form');
  if (cmsForm) {
    cmsForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(cmsForm);
      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert('CMS Parameters Saved!\n\n' + data.message);
          window.location.reload();
        } else {
          alert('CMS Update Error: ' + data.error);
        }
      } catch (err) {
        alert('Network error updating CMS settings.');
      }
    });
  }

  // 13. Student Grievance / Report Status Update Handler (HOD & Admin)
  document.querySelectorAll('.report-status-update-form').forEach(form => {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(form);
      try {
        const res = await fetch('actions.php', { method: 'POST', body: formData });
        const data = await res.json();
        if (data.success) {
          alert('Grievance Status Updated!\n\n' + data.message);
          window.location.reload();
        } else {
          alert('Status Update Error: ' + data.error);
        }
      } catch (err) {
        alert('Network error updating report status.');
      }
    });
  });

  // 14. Edit Announcement Form AJAX Handler
  const editAnnForm = document.getElementById('edit-announcement-form');
  if (editAnnForm) {
    editAnnForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const res = await fetch('actions.php', { method: 'POST', body: new FormData(editAnnForm) });
        const data = await res.json();
        if (data.success) {
          alert(data.message || 'Notice updated successfully!');
          window.location.reload();
        } else {
          alert('Error: ' + (data.error || 'Failed to update circular.'));
        }
      } catch (err) {
        alert('Network error updating circular.');
      }
    });
  }

  // 15. Edit Assignment Deadline Form AJAX Handler
  const editAsgForm = document.getElementById('edit-assignment-deadline-form');
  if (editAsgForm) {
    editAsgForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const res = await fetch('actions.php', { method: 'POST', body: new FormData(editAsgForm) });
        const data = await res.json();
        if (data.success) {
          alert(data.message || 'Assignment deadline updated successfully!');
          window.location.reload();
        } else {
          alert('Error: ' + (data.error || 'Failed to update assignment deadline.'));
        }
      } catch (err) {
        alert('Network error updating deadline.');
      }
    });
  }

  // 16. Edit Quiz Deadline Form AJAX Handler
  const editQuizForm = document.getElementById('edit-quiz-deadline-form');
  if (editQuizForm) {
    editQuizForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const res = await fetch('actions.php', { method: 'POST', body: new FormData(editQuizForm) });
        const data = await res.json();
        if (data.success) {
          alert(data.message || 'Quiz schedule updated successfully!');
          window.location.reload();
        } else {
          alert('Error: ' + (data.error || 'Failed to update quiz schedule.'));
        }
      } catch (err) {
        alert('Network error updating quiz schedule.');
      }
    });
  }
});

// =====================================================================
// GLOBAL UCMS NOTIFICATIONS ENGINE (VANILLA JS)
// =====================================================================
window.toggleNotificationDropdown = function(e) {
  if (e && e.stopPropagation) e.stopPropagation();
  const dropdown = document.getElementById('notifications-dropdown');
  if (dropdown) {
    dropdown.classList.toggle('hidden');
  }
};

// Close notifications dropdown when clicking anywhere outside
document.addEventListener('click', (e) => {
  const wrapper = document.getElementById('ucms-notifications-wrapper');
  const dropdown = document.getElementById('notifications-dropdown');
  if (dropdown && !dropdown.classList.contains('hidden')) {
    if (wrapper && !wrapper.contains(e.target)) {
      dropdown.classList.add('hidden');
    }
  }
});

window.markNotificationRead = async function(notifId, linkUrl) {
  try {
    const fd = new FormData();
    fd.append('action', 'mark_notification_read');
    fd.append('notification_id', notifId);

    const res = await fetch('actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      const row = document.querySelector(`.notif-row[data-id="${notifId}"]`);
      if (row) {
        row.classList.remove('bg-blue-50/50');
        const dot = row.querySelector('.w-2.h-2.rounded-full');
        if (dot) dot.remove();
      }
      const badge = document.getElementById('notif-unread-badge');
      const headerCount = document.getElementById('notif-header-count');
      if (badge && !badge.classList.contains('hidden')) {
        let count = parseInt(badge.textContent.trim()) || 0;
        count = Math.max(0, count - 1);
        badge.textContent = count;
        if (count === 0) badge.classList.add('hidden');
        if (headerCount) headerCount.textContent = count + ' unread';
      }
      if (linkUrl && linkUrl !== '#' && linkUrl !== '') {
        window.location.href = linkUrl;
      }
    }
  } catch (err) {
    console.error('Error marking notification read:', err);
  }
};

window.markAllNotificationsRead = async function() {
  try {
    const fd = new FormData();
    fd.append('action', 'mark_all_notifications_read');

    const res = await fetch('actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      document.querySelectorAll('.notif-row').forEach(r => {
        r.classList.remove('bg-blue-50/50');
        const dot = r.querySelector('.w-2.h-2.rounded-full');
        if (dot) dot.remove();
      });
      const badge = document.getElementById('notif-unread-badge');
      const headerCount = document.getElementById('notif-header-count');
      if (badge) badge.classList.add('hidden');
      if (headerCount) headerCount.textContent = '0 unread';
    }
  } catch (err) {
    console.error('Error marking all notifications read:', err);
  }
};

// =====================================================================
// GLOBAL UCMS ANNOUNCEMENT EDIT & DELETE (VANILLA JS)
// =====================================================================
window.openEditAnnouncementModal = function(id, title, content, audience, expiresAt) {
  const modal = document.getElementById('edit-announcement-modal');
  if (modal) {
    document.getElementById('edit-ann-id').value = id;
    document.getElementById('edit-ann-title').value = title;
    document.getElementById('edit-ann-content').value = content;
    if (document.getElementById('edit-ann-audience')) {
      document.getElementById('edit-ann-audience').value = audience || 'all';
    }
    if (document.getElementById('edit-ann-expires')) {
      document.getElementById('edit-ann-expires').value = expiresAt || '';
    }
    modal.classList.add('open');
  }
};

window.closeEditAnnouncementModal = function(e) {
  const modal = document.getElementById('edit-announcement-modal');
  if (modal) modal.classList.remove('open');
};

window.deleteAnnouncement = async function(id, title) {
  if (!confirm(`Are you sure you want to permanently delete circular "${title}"?`)) return;
  try {
    const fd = new FormData();
    fd.append('action', 'delete_announcement');
    fd.append('announcement_id', id);

    const res = await fetch('actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      alert(data.message || 'Circular deleted successfully.');
      window.location.reload();
    } else {
      alert('Delete error: ' + (data.error || 'Failed to delete circular.'));
    }
  } catch (err) {
    alert('Network error deleting announcement.');
  }
};

// =====================================================================
// GLOBAL UCMS LIGHTBOX VIEWER FOR ANNOUNCEMENT ATTACHMENTS (VANILLA JS)
// =====================================================================
window.openLightbox = function(url, title, size) {
  const modal = document.getElementById('ucms-lightbox-modal');
  const img = document.getElementById('ucms-lightbox-img');
  const titleEl = document.getElementById('ucms-lightbox-title');
  const sizeEl = document.getElementById('ucms-lightbox-size');
  const dlLink = document.getElementById('ucms-lightbox-download');

  if (modal && img) {
    img.src = url;
    if (titleEl) titleEl.textContent = title || 'Notification Image';
    if (sizeEl) sizeEl.textContent = size || '';
    if (dlLink) dlLink.href = url;
    modal.classList.add('active');
  }
};

window.closeLightboxModal = function(e) {
  const modal = document.getElementById('ucms-lightbox-modal');
  if (modal) {
    modal.classList.remove('active');
    const img = document.getElementById('ucms-lightbox-img');
    if (img) img.src = '';
  }
};

// =====================================================================
// GLOBAL SERVER-SIDE SEARCH, FILTER & PAGINATION ENGINE (VANILLA JS)
// =====================================================================
let ucmsSearchState = { page: 1, totalPages: 1 };

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

window.ucmsRunSearch = async function(page = 1, evt = null) {
  if (evt && evt.preventDefault) evt.preventDefault();
  const scopeEl = document.getElementById('ucms-s-scope');
  const qEl = document.getElementById('ucms-s-q');
  const statusEl = document.getElementById('ucms-s-status');
  const fromEl = document.getElementById('ucms-s-from');
  const toEl = document.getElementById('ucms-s-to');
  const deptEl = document.getElementById('ucms-s-dept');
  const resultsEl = document.getElementById('ucms-search-results');
  const countEl = document.getElementById('ucms-search-count');
  const pagEl = document.getElementById('ucms-search-pagination');
  if (!scopeEl || !resultsEl) return;

  ucmsSearchState.page = page;
  resultsEl.innerHTML = '<div class="py-4 text-center text-slate-500 font-bold">Searching authorized database records...</div>';

  const params = new URLSearchParams();
  params.set('action', 'search_records');
  params.set('scope', scopeEl.value);
  params.set('page', String(page));
  params.set('per_page', '10');
  if (qEl && qEl.value.trim()) params.set('q', qEl.value.trim());
  if (fromEl && fromEl.value) params.set('date_from', fromEl.value);
  if (toEl && toEl.value) params.set('date_to', toEl.value);
  if (deptEl && deptEl.value && deptEl.value !== '0') params.set('department_id', deptEl.value);

  const stVal = statusEl ? statusEl.value : '';
  if (stVal === 'upcoming' || stVal === 'past') params.set('deadline_status', stVal);
  else if (stVal === 'read' || stVal === 'unread') params.set('read_status', stVal);
  else if (stVal) params.set('status', stVal);

  try {
    const res = await fetch('actions.php?' + params.toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const data = await res.json();
    if (!data.success) {
      resultsEl.innerHTML = `<div class="p-3 rounded-lg bg-red-50 text-red-700 font-bold">${escapeHtml(data.error || 'Search failed.')}</div>`;
      if (pagEl) pagEl.classList.add('hidden');
      return;
    }

    ucmsSearchState.totalPages = data.total_pages || 1;
    if (countEl) countEl.textContent = `${data.total} record(s) found`;

    if (!data.items || data.items.length === 0) {
      resultsEl.innerHTML = '<div class="py-6 text-center text-slate-500 font-medium">No matching records found within your authorized scope.</div>';
      if (pagEl) pagEl.classList.add('hidden');
      return;
    }

    const rowsHtml = data.items.map(item => {
      const title = item.title || item.full_name || item.subject || item.name || item.action || 'Record';
      const sub = [
        item.course_code || item.code || item.username || item.category || '',
        item.department_name || '',
        item.due_date || item.quiz_date || item.created_at || item.timeslot || '',
        item.room || item.status || item.role || ''
      ].filter(Boolean).join(' · ');
      const actionLink = (data.scope === 'handouts' && item.id)
        ? `<a href="download.php?id=${Number(item.id)}" class="px-2.5 py-1 bg-blue-900 text-white rounded-lg text-[11px] font-bold">Download</a>`
        : '';
      return `<div class="p-3 bg-white border border-slate-200 rounded-xl flex items-center justify-between gap-3">
        <div>
          <div class="font-bold text-slate-900">${escapeHtml(title)}</div>
          <div class="text-[11px] text-slate-500 mt-0.5">${escapeHtml(sub)}</div>
        </div>
        ${actionLink}
      </div>`;
    }).join('');

    resultsEl.innerHTML = `<div class="space-y-2">${rowsHtml}</div>`;

    if (pagEl) {
      pagEl.classList.remove('hidden');
      document.getElementById('ucms-page-info').textContent = `Page ${data.page} of ${data.total_pages}`;
      document.getElementById('ucms-prev-page').disabled = data.page <= 1;
      document.getElementById('ucms-next-page').disabled = data.page >= data.total_pages;
    }
  } catch (err) {
    resultsEl.innerHTML = '<div class="p-3 rounded-lg bg-red-50 text-red-700 font-bold">Network error executing search.</div>';
  }
};

window.ucmsChangeSearchPage = function(delta) {
  const next = ucmsSearchState.page + delta;
  if (next >= 1 && next <= ucmsSearchState.totalPages) {
    ucmsRunSearch(next);
  }
};

window.ucmsResetSearch = function() {
  const form = document.getElementById('ucms-server-search-form');
  if (form) form.reset();
  ucmsRunSearch(1);
};
