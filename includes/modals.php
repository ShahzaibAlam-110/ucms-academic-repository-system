<?php
/**
 * UCMS Reusable Shared Modals Include
 * 1. Image / Notification Lightbox Viewer Modal
 * 2. Mandatory First-Time Password Change Modal
 */
?>
<!-- UCMS ATTACHMENT IMAGE LIGHTBOX MODAL -->
<div id="ucms-lightbox-modal" class="ucms-lightbox-modal" onclick="closeLightboxModal(event)">
  <div class="ucms-lightbox-content" onclick="event.stopPropagation()">
    <div style="display:flex; align-items:center; justify-content:space-between; padding:0.75rem 1.25rem; border-bottom:1px solid #e2e8f0; background:#f8fafc;">
      <div style="display:flex; align-items:center; gap:0.5rem;">
        <span style="font-size:0.875rem; font-weight:800; color:#1e3a8a;" id="ucms-lightbox-title">Attachment Preview</span>
        <span id="ucms-lightbox-size" style="font-size:0.75rem; font-weight:700; color:#64748b; background:#e2e8f0; padding:0.15rem 0.5rem; border-radius:9999px;"></span>
      </div>
      <div style="display:flex; align-items:center; gap:0.5rem;">
        <a id="ucms-lightbox-download" href="#" download class="ucms-btn ucms-btn-primary" style="padding:0.35rem 0.75rem; font-size:0.75rem; text-decoration:none;">Download Original</a>
        <button type="button" onclick="closeLightboxModal()" style="background:none; border:none; font-size:1.5rem; line-height:1; cursor:pointer; color:#64748b; padding:0.25rem 0.5rem;">&times;</button>
      </div>
    </div>
    <div style="padding:1rem; display:flex; align-items:center; justify-content:center; background:#0f172a; overflow:auto;">
      <img id="ucms-lightbox-img" src="" alt="Attachment Full View" class="ucms-lightbox-img">
    </div>
  </div>
</div>

<!-- MANDATORY FIRST-TIME PASSWORD SETUP MODAL -->
<div id="first-login-modal" class="first-login-modal <?= (isset($_SESSION['user']) && empty($_SESSION['user']['has_changed_password'])) ? 'open' : ''; ?>">
  <div class="first-login-content">
    <div style="width:48px; height:48px; border-radius:50%; background:#fef3c7; border:2px solid #d97706; display:flex; align-items:center; justify-content:center; margin-bottom:1rem; font-size:1.5rem;">
      🔐
    </div>
    <h3 style="font-size:1.25rem; font-weight:900; color:#0f172a; margin-bottom:0.5rem;">Security Credential Setup</h3>
    <p style="font-size:0.8125rem; color:#64748b; margin-bottom:1.25rem; line-height:1.5;">
      You are currently accessing your institutional portal using default initial credentials. Please establish a personalized, secure password to continue.
    </p>

    <form id="password-change-form" style="display:flex; flex-direction:column; gap:0.875rem;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()); ?>">
      <div>
        <label style="display:block; font-size:0.75rem; font-weight:800; text-transform:uppercase; color:#334155; margin-bottom:0.25rem;">New Secure Password *</label>
        <input type="password" id="new-password-input" name="new_password" required minlength="8" placeholder="At least 8 characters" class="ucms-input" style="width:100%;">
      </div>
      <div>
        <label style="display:block; font-size:0.75rem; font-weight:800; text-transform:uppercase; color:#334155; margin-bottom:0.25rem;">Confirm New Password *</label>
        <input type="password" id="confirm-password-input" name="confirm_password" required minlength="8" placeholder="Re-enter password" class="ucms-input" style="width:100%;">
      </div>
      <div id="password-change-feedback" style="font-size:0.75rem; color:#dc2626; font-weight:700;"></div>
      <button type="submit" class="ucms-btn ucms-btn-primary" style="margin-top:0.5rem; justify-content:center;">Save Secure Password & Access Portal →</button>
    </form>
  </div>
</div>

<!-- EDIT ANNOUNCEMENT MODAL -->
<div id="edit-announcement-modal" class="ucms-modal-backdrop" onclick="closeEditAnnouncementModal(event)">
  <div class="ucms-modal-content" onclick="event.stopPropagation()">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1.25rem; border-bottom:1px solid #e2e8f0; padding-bottom:0.75rem;">
      <h3 style="font-size:1.15rem; font-weight:900; color:#1e3a8a;">Edit Institutional Circular / Notice</h3>
      <button type="button" onclick="closeEditAnnouncementModal()" style="background:none; border:none; font-size:1.5rem; line-height:1; cursor:pointer; color:#64748b;">&times;</button>
    </div>
    <form id="edit-announcement-form" style="display:flex; flex-direction:column; gap:1rem;">
      <input type="hidden" name="action" value="edit_announcement">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()); ?>">
      <input type="hidden" name="announcement_id" id="edit-ann-id" value="">

      <div>
        <label class="ucms-label">Circular Title *</label>
        <input type="text" name="title" id="edit-ann-title" required class="ucms-input">
      </div>

      <div>
        <label class="ucms-label">Target Audience *</label>
        <select name="audience" id="edit-ann-audience" class="ucms-select" required>
          <option value="all">Campus Wide (All Students, Faculty & Staff)</option>
          <option value="students">Enrolled Students Only</option>
          <option value="teachers">Academic Faculty & Staff Only</option>
          <option value="cs_only">Department of Computer Science Only</option>
        </select>
      </div>

      <div>
        <label class="ucms-label">Expiration Date (Optional)</label>
        <input type="date" name="expires_at" id="edit-ann-expires" class="ucms-input">
      </div>

      <div>
        <label class="ucms-label">Notice Content / Instructions *</label>
        <textarea name="content" id="edit-ann-content" rows="4" required class="ucms-textarea"></textarea>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:0.75rem; margin-top:0.5rem;">
        <button type="button" onclick="closeEditAnnouncementModal()" class="ucms-btn ucms-btn-secondary">Cancel</button>
        <button type="submit" class="ucms-btn ucms-btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT ASSIGNMENT DEADLINE MODAL -->
<div id="edit-assignment-deadline-modal" class="ucms-modal-backdrop" onclick="closeEditAssignmentDeadlineModal(event)">
  <div class="ucms-modal-content" onclick="event.stopPropagation()">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1.25rem; border-bottom:1px solid #e2e8f0; padding-bottom:0.75rem;">
      <h3 style="font-size:1.15rem; font-weight:900; color:#1e3a8a;">Modify Assignment Deadline</h3>
      <button type="button" onclick="closeEditAssignmentDeadlineModal()" style="background:none; border:none; font-size:1.5rem; line-height:1; cursor:pointer; color:#64748b;">&times;</button>
    </div>
    <form id="edit-assignment-deadline-form" style="display:flex; flex-direction:column; gap:1rem;">
      <input type="hidden" name="action" value="update_assignment_deadline">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()); ?>">
      <input type="hidden" name="deadline_id" id="edit-asg-id" value="">

      <div>
        <label class="ucms-label">Assignment Title *</label>
        <input type="text" name="title" id="edit-asg-title" required class="ucms-input">
      </div>

      <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
        <div>
          <label class="ucms-label">Due Date *</label>
          <input type="date" name="due_date" id="edit-asg-date" required class="ucms-input">
        </div>
        <div>
          <label class="ucms-label">Cutoff Time *</label>
          <input type="time" name="due_time" id="edit-asg-time" required class="ucms-input">
        </div>
      </div>

      <div>
        <label class="ucms-label">Task Brief / Instructions *</label>
        <textarea name="description" id="edit-asg-desc" rows="4" required class="ucms-textarea"></textarea>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:0.75rem; margin-top:0.5rem;">
        <button type="button" onclick="closeEditAssignmentDeadlineModal()" class="ucms-btn ucms-btn-secondary">Cancel</button>
        <button type="submit" class="ucms-btn ucms-btn-primary">Update Deadline</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT QUIZ DEADLINE MODAL -->
<div id="edit-quiz-deadline-modal" class="ucms-modal-backdrop" onclick="closeEditQuizDeadlineModal(event)">
  <div class="ucms-modal-content" onclick="event.stopPropagation()">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1.25rem; border-bottom:1px solid #e2e8f0; padding-bottom:0.75rem;">
      <h3 style="font-size:1.15rem; font-weight:900; color:#1e3a8a;">Modify Quiz Schedule & Venue</h3>
      <button type="button" onclick="closeEditQuizDeadlineModal()" style="background:none; border:none; font-size:1.5rem; line-height:1; cursor:pointer; color:#64748b;">&times;</button>
    </div>
    <form id="edit-quiz-deadline-form" style="display:flex; flex-direction:column; gap:1rem;">
      <input type="hidden" name="action" value="update_quiz_deadline">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()); ?>">
      <input type="hidden" name="quiz_id" id="edit-quiz-id" value="">

      <div>
        <label class="ucms-label">Quiz Title *</label>
        <input type="text" name="title" id="edit-quiz-title" required class="ucms-input">
      </div>

      <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
        <div>
          <label class="ucms-label">Quiz Date *</label>
          <input type="date" name="quiz_date" id="edit-quiz-date" required class="ucms-input">
        </div>
        <div>
          <label class="ucms-label">Start Time *</label>
          <input type="time" name="quiz_time" id="edit-quiz-time" required class="ucms-input">
        </div>
      </div>

      <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
        <div>
          <label class="ucms-label">Room / Lab / Venue *</label>
          <input type="text" name="room" id="edit-quiz-room" required class="ucms-input">
        </div>
        <div>
          <label class="ucms-label">Duration (Minutes) *</label>
          <input type="number" name="duration_minutes" id="edit-quiz-duration" min="5" max="180" required class="ucms-input">
        </div>
      </div>

      <div>
        <label class="ucms-label">Topics Covered / Instructions *</label>
        <textarea name="description" id="edit-quiz-desc" rows="4" required class="ucms-textarea"></textarea>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:0.75rem; margin-top:0.5rem;">
        <button type="button" onclick="closeEditQuizDeadlineModal()" class="ucms-btn ucms-btn-secondary">Cancel</button>
        <button type="submit" class="ucms-btn ucms-btn-primary">Update Schedule</button>
      </div>
    </form>
  </div>
</div>


