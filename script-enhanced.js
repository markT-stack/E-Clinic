// ============================================================================
// CTU E-Clinic - script-enhanced.js
// ============================================================================

let students = [];
let appointments = [];
let queries = [];
let selectedStudentId = null;
let selectedAppointmentId = null;
let role = sessionStorage.getItem('role');
let studentId = sessionStorage.getItem('studentId');
let activityChart = null;
let activeQueryId = null;
let queryChatTimer = null;
let queryChatLastMessageId = 0;
let queryChatRequestInFlight = false;
let queryChatSendInFlight = false;
let queryChatGeneration = 0;
let passwordResetSearchInFlight = false;
let passwordResetActionInFlight = false;
const QUERY_CHAT_POLL_INTERVAL = 4000;

// ============================================================================
// NOTIFICATIONS
// ============================================================================

function showNotification(message, type = 'info', duration = 3500) {
    const n = document.createElement('div');
    n.className = `notification ${type}`;
    n.textContent = message;
    n.style.display = 'block';
    document.body.appendChild(n);
    setTimeout(() => n.remove(), duration);
}
function showSuccess(msg) { showNotification(msg, 'success'); }
function showError(msg)   { showNotification(msg, 'error');   console.error(msg); }
function showWarning(msg) { showNotification(msg, 'warning'); }
function showInfo(msg)    { showNotification(msg, 'info'); }

// ============================================================================
// VALIDATION
// ============================================================================

function validateEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}
function validatePhone(phone) {
    return /^[\d\s\-\+\(\)]{7,}$/.test(phone);
}
function validateDate(dateString) {
    const date = new Date(dateString);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    return date instanceof Date && !isNaN(date) && date >= today;
}
function validateStudentForm() {
    const firstName = document.getElementById('studentFirstName')?.value.trim();
    const lastName  = document.getElementById('studentLastName')?.value.trim();
    const idNumber = document.getElementById('idNumber')?.value.trim();
    const course   = document.getElementById('course')?.value.trim();
    const yearLevel = document.getElementById('yearLevel')?.value;
    const section  = document.getElementById('section')?.value.trim();
    const shift    = document.getElementById('shift')?.value;
    if (!firstName || !lastName || !idNumber || !course || !yearLevel || !section || !shift) {
        showWarning('Please fill in all required fields');
        return false;
    }
    return true;
}

// ============================================================================
// APPOINTMENT FORM VALUES
// For student dashboard: name comes from the editable first/last-name fields.
// ============================================================================

function getAppointmentFormValues() {
    const date    = document.getElementById('appointmentDate')?.value;
    const time    = document.getElementById('appointmentTime')?.value;
    const concern = document.getElementById('concern')?.value;

    let name = '';
    let id   = '';

    if (role === 'admin') {
        name = document.getElementById('studentName')?.value.trim() || '';
        id   = document.getElementById('studentId')?.value.trim()   || '';
    } else {
        name = getCurrentUserDisplayName();
        id   = document.getElementById('studentIdInput')?.value.trim() || studentId || '';
    }

    return { name, id, date, time, concern };
}

function validateAppointmentForm() {
    const { name, id, date, time, concern } = getAppointmentFormValues();
    if (!name || !id || !date || !time || !concern) {
        showWarning('Please fill in all required fields');
        return false;
    }
    if (!validateDate(date)) {
        showWarning('Please select a future date');
        return false;
    }
    return true;
}

// ============================================================================
// UTILITIES
// ============================================================================

function getWeeklyAppointments() {
    const weekData = [0,0,0,0,0,0,0];
    appointments.forEach(a => {
        if (a.date) {
            const day = new Date(a.date).getDay();
            weekData[day === 0 ? 6 : day - 1]++;
        }
    });
    return weekData;
}

function formatDate(d) {
    if (!d) return '';
    return new Date(d).toLocaleDateString('en-US', { year:'numeric', month:'short', day:'numeric' });
}
function formatTime(t) {
    if (!t) return '';
    const [h, m] = t.split(':');
    const hour = parseInt(h);
    return `${hour % 12 || 12}:${m} ${hour >= 12 ? 'PM' : 'AM'}`;
}
function formatDateTime(d, t) { return `${formatDate(d)} at ${formatTime(t)}`; }

function getCurrentUserDisplayName() {
    const firstName = document.getElementById('firstName')?.value.trim() || '';
    const lastName = document.getElementById('lastName')?.value.trim() || '';
    return [firstName, lastName].filter(Boolean).join(' ')
        || document.getElementById('fullName')?.value.trim()
        || sessionStorage.getItem('currentUser')
        || 'Student';
}

// ============================================================================
// FIX: STUDENT ID AUTO-FILL
// Reads studentId from sessionStorage and fills all relevant fields.
// Element IDs confirmed from student-dashboard.html:
//   - #studentIdInput  (My Information section, readonly)
// ============================================================================

function prefillStudentIdFields() {
    if (role !== 'student' || !studentId) return;

    // All element IDs that should display the logged-in student's ID
    const targets = ['studentIdInput', 'studentId', 'profileStudentId'];
    targets.forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = studentId;
    });
}

// ============================================================================
// FORM CLEARING
// ============================================================================

function clearStudentForm() {
    document.querySelector('.student-form')
        ?.querySelectorAll('input, select')
        .forEach(field => field.value = '');
    selectedStudentId = null;
    setStudentFormMode(false);
}

function clearAppointmentForm() {
    const form = document.querySelector('.appointment-form');
    if (form) {
        form.querySelectorAll('input:not([readonly])').forEach(i => i.value = '');
        form.querySelectorAll('select').forEach(s => s.value = '');
        form.querySelectorAll('textarea').forEach(t => t.value = '');
    }
    // Always re-fill student ID after clearing
    prefillStudentIdFields();
    selectedAppointmentId = null;
    setAppointmentMode(false);
}

function clearStudentInfoForm() {
    const form = document.querySelector('.student-info-form');
    if (form) {
        form.querySelectorAll('input:not([readonly])').forEach(i => i.value = '');
        form.querySelectorAll('textarea').forEach(t => t.value = '');
    }
    prefillStudentIdFields();
}

// ============================================================================
// FIX: STUDENT PROFILE LOAD
// Correct DB column name mapping + always prefer sessionStorage for student ID
// ============================================================================

async function loadStudentProfile() {
    if (role !== 'student') return;

    // Fill student ID immediately — don't wait for API
    prefillStudentIdFields();

    try {
        const response = await fetch('api/student_profile.php', {
            credentials: 'same-origin'
        });

        if (!response.ok) {
            if (response.status === 404) {
                // New student with no profile yet — just keep ID filled
                prefillStudentIdFields();
                return;
            }
            console.error('Profile load failed:', response.status);
            return;
        }

        const profile = await response.json();

        // FIX: map HTML element IDs → actual DB column names (snake_case)
        const nameParts = String(profile.name || '').trim().split(/\s+/).filter(Boolean);
        const fallbackFirstName = nameParts[0] || '';
        const fallbackLastName = nameParts.slice(1).join(' ');
        document.getElementById('firstName').value = profile.first_name || fallbackFirstName;
        document.getElementById('lastName').value = profile.last_name || fallbackLastName;
        document.getElementById('course').value = profile.course || '';
        document.getElementById('contactNumber').value = profile.contact_number || '';
        document.getElementById('emailAddress').value = profile.email_address || '';
        document.getElementById('allergies').value = profile.allergies || '';
        document.getElementById('medications').value = profile.medications || '';
        document.getElementById('medicalConditions').value = profile.medical_conditions || '';

        let yearLevel = profile.year_level ? String(profile.year_level) : '';
        let section = String(profile.section || '');
        const legacySection = /^([1-4])\s*-?\s*([A-E])$/i.exec(section);
        if (legacySection) {
            if (!yearLevel) yearLevel = legacySection[1];
            section = legacySection[2].toUpperCase();
        }
        document.getElementById('yearLevel').value = yearLevel;
        document.getElementById('section').value = section;
        document.getElementById('shift').value = profile.shift || '';

        // FIX: always use sessionStorage over API for student ID
        const studentIdInput = document.getElementById('studentIdInput');
        if (studentIdInput) studentIdInput.value = studentId || profile.student_id || '';

        const usernameInput = document.getElementById('username');
        if (usernameInput) usernameInput.value = sessionStorage.getItem('currentUser') || '';

        // Re-fill all ID fields after profile loads
        prefillStudentIdFields();

    } catch (err) {
        console.error('Error loading profile:', err);
        prefillStudentIdFields(); // Still fill ID even on error
    }
}

async function saveStudentInfo() {
    const firstName         = document.getElementById('firstName')?.value.trim();
    const lastName          = document.getElementById('lastName')?.value.trim();
    const program           = document.getElementById('course')?.value;
    const yearLevel         = document.getElementById('yearLevel')?.value;
    const section           = document.getElementById('section')?.value;
    const shift             = document.getElementById('shift')?.value;
    const contactNumber     = document.getElementById('contactNumber')?.value.trim();
    const emailAddress      = document.getElementById('emailAddress')?.value.trim();
    const allergies         = document.getElementById('allergies')?.value.trim() || '';
    const medications       = document.getElementById('medications')?.value.trim() || '';
    const medicalConditions = document.getElementById('medicalConditions')?.value.trim() || '';

    if (!firstName || !lastName || !program || !yearLevel || !section || !shift || !contactNumber || !emailAddress) {
        showWarning('Please complete all required fields.');
        return;
    }
    if (!validateEmail(emailAddress)) {
        showWarning('Please enter a valid email address.');
        return;
    }
    if (!validatePhone(contactNumber)) {
        showWarning('Please enter a valid contact number.');
        return;
    }

    try {
        const response = await fetch('api/student_profile.php', {
            method: 'PUT',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ firstName, lastName, program, yearLevel, section, shift, contactNumber, emailAddress, allergies, medications, medicalConditions })
        });

        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'Failed to save profile');
        showSuccess('Personal information saved successfully.');
    } catch (err) {
        showError('Save failed: ' + err.message);
    }
}

// ============================================================================
// QUERIES
// ============================================================================

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    })[character]);
}

async function loadQueries() {
    try {
        const url = role === 'admin' ? 'api/queries.php' : `api/queries.php?student_id=${studentId}`;
        const res = await fetch(url, { credentials: 'same-origin' });
        queries = res.ok ? await res.json() : [];
    } catch (e) {
        console.error('Error loading queries:', e);
        queries = [];
    }
}

function renderQueriesTable() {
    const tbody = document.getElementById('queriesTableBody');
    if (!tbody) return;
    tbody.innerHTML = '';

    const list = role === 'admin' ? queries : queries.filter(q => q.student_id === studentId);

    if (list.length === 0) {
        tbody.innerHTML = `<tr><td colspan="${role === 'admin' ? 7 : 6}" style="text-align:center;padding:20px;">No queries found</td></tr>`;
        return;
    }

    list.forEach(q => {
        const date = q.submitted_at
            ? `${formatDate(q.submitted_at.split(' ')[0])} ${new Date(q.submitted_at).toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'})}`
            : 'Unknown';

        const queryId = Number(q.id);
        const safeStatus = q.status === 'Resolved' ? 'Resolved' : 'Pending';
        const badge   = `<span class="status-badge ${safeStatus === 'Resolved' ? 'resolved' : 'pending'}">${safeStatus}</span>`;
        const actions = role === 'admin'
            ? `<button type="button" class="edit" onclick="openQueryChat(${queryId})">Open chat</button> <button type="button" class="edit" onclick="resolveQuery(${queryId})">Resolve</button> <button type="button" class="delete" onclick="deleteQueryEntry(${queryId})">Delete</button>`
            : `<button type="button" class="edit" onclick="openQueryChat(${queryId})">Open chat</button> <button type="button" class="delete" onclick="deleteQueryEntry(${queryId})">Cancel</button>`;

        const tr = document.createElement('tr');
        tr.innerHTML = role === 'admin'
            ? `<td>${escapeHtml(q.student_name || '')}</td><td>${escapeHtml(q.student_id || '')}</td><td>${escapeHtml(q.type || '')}</td><td>${escapeHtml(q.message || '')}</td><td>${escapeHtml(date)}</td><td>${badge}</td><td>${actions}</td>`
            : `<td>${escapeHtml(date)}</td><td>${escapeHtml(q.type || '')}</td><td>${escapeHtml(q.message || '')}</td><td>${badge}</td><td>${escapeHtml(q.response || 'No response yet')}</td><td>${actions}</td>`;
        tbody.appendChild(tr);
    });
}

function setQueryChatStatus(message, isError = false) {
    const status = document.getElementById('queryChatStatus');
    if (!status) return;
    status.textContent = message;
    status.classList.toggle('is-error', isError);
}

function stopQueryChatPolling() {
    if (queryChatTimer !== null) {
        window.clearInterval(queryChatTimer);
        queryChatTimer = null;
    }
}

function startQueryChatPolling() {
    if (!activeQueryId || document.hidden || queryChatTimer !== null) return;
    queryChatTimer = window.setInterval(pollQueryChat, QUERY_CHAT_POLL_INTERVAL);
}

function formatChatTimestamp(value) {
    if (!value) return '';
    const timestamp = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(timestamp.getTime())) return '';
    return timestamp.toLocaleString([], { dateStyle: 'short', timeStyle: 'short' });
}

function appendQueryChatMessage(message) {
    const container = document.getElementById('queryChatMessages');
    if (!container) return;

    const shouldScroll = container.scrollHeight - container.scrollTop - container.clientHeight < 48;
    const bubble = document.createElement('article');
    bubble.className = `chat-message${message.sender_role === role ? ' is-mine' : ''}`;

    const meta = document.createElement('div');
    meta.className = 'chat-message-meta';
    const sender = document.createElement('span');
    sender.className = 'chat-message-sender';
    sender.textContent = message.sender_name || (message.sender_role === 'admin' ? 'Clinic Staff' : 'Student');
    const timestamp = document.createElement('time');
    timestamp.textContent = formatChatTimestamp(message.created_at);
    if (message.created_at) timestamp.dateTime = String(message.created_at).replace(' ', 'T');
    meta.append(sender, timestamp);

    const text = document.createElement('p');
    text.className = 'chat-message-text';
    text.textContent = message.message || '';
    bubble.append(meta, text);
    container.appendChild(bubble);

    if (shouldScroll) container.scrollTop = container.scrollHeight;
}

async function loadQueryChatMessages() {
    if (!activeQueryId || queryChatRequestInFlight) return 0;
    const requestedQueryId = activeQueryId;
    const generation = queryChatGeneration;
    queryChatRequestInFlight = true;
    try {
        const url = `api/query_messages.php?query_id=${encodeURIComponent(requestedQueryId)}&after_id=${queryChatLastMessageId}`;
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
        const result = await response.json();
        if (generation !== queryChatGeneration || requestedQueryId !== activeQueryId) return 0;
        if (!response.ok) throw new Error(result.error || 'Unable to load conversation.');

        const messages = Array.isArray(result.messages) ? result.messages : [];
        messages.forEach(message => {
            appendQueryChatMessage(message);
            queryChatLastMessageId = Math.max(queryChatLastMessageId, Number(message.id) || 0);
        });

        if (queryChatLastMessageId === 0) {
            setQueryChatStatus('No messages yet.');
        } else {
            setQueryChatStatus('');
        }
        return messages.length;
    } catch (error) {
        if (generation !== queryChatGeneration || requestedQueryId !== activeQueryId) return 0;
        setQueryChatStatus(error.message || 'Unable to load messages. Retrying…', true);
        return 0;
    } finally {
        queryChatRequestInFlight = false;
    }
}

async function pollQueryChat() {
    if (!activeQueryId || document.hidden || queryChatRequestInFlight) return;
    const messageCount = await loadQueryChatMessages();
    if (messageCount > 0 && role === 'admin') {
        await loadQueries();
        renderQueriesTable();
        updateDashboard();
    }
}

async function openQueryChat(id) {
    const query = queries.find(item => String(item.id) === String(id));
    const panel = document.getElementById('queryChatPanel');
    if (!query || !panel) {
        showWarning('Query not found.');
        return;
    }

    stopQueryChatPolling();
    queryChatGeneration++;
    activeQueryId = Number(query.id);
    queryChatLastMessageId = 0;
    document.getElementById('queryChatMessages').replaceChildren();
    document.getElementById('queryChatTitle').textContent = role === 'admin'
        ? `${query.student_name || 'Student'} — ${query.type || 'Query'}`
        : `${query.type || 'Clinic'} conversation`;
    document.getElementById('queryChatSubtitle').textContent = role === 'admin'
        ? `Conversation with ${query.student_name || 'the student'}.`
        : 'Chat with clinic personnel about your query.';
    setQueryChatStatus('Loading conversation…');
    panel.hidden = false;

    await loadQueryChatMessages();
    startQueryChatPolling();
    document.getElementById('queryChatInput')?.focus();
    panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function closeQueryChat() {
    stopQueryChatPolling();
    queryChatGeneration++;
    activeQueryId = null;
    queryChatLastMessageId = 0;
    const panel = document.getElementById('queryChatPanel');
    if (panel) panel.hidden = true;
}

async function sendQueryMessage(event) {
    event.preventDefault();
    const input = document.getElementById('queryChatInput');
    const button = event.currentTarget.querySelector('button[type="submit"]');
    const message = input?.value.trim();
    if (!activeQueryId || !message || queryChatSendInFlight) return;

    const queryId = activeQueryId;
    const generation = queryChatGeneration;
    queryChatSendInFlight = true;
    if (button) button.disabled = true;
    setQueryChatStatus('Sending…');
    try {
        const response = await fetch('api/query_messages.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ query_id: queryId, message })
        });
        const result = await response.json();
        if (generation !== queryChatGeneration || queryId !== activeQueryId) return;
        if (!response.ok || !result.success) {
            throw new Error(result.message || result.error || 'Failed to send message.');
        }

        input.value = '';
        await loadQueryChatMessages();
        await loadQueries();
        renderQueriesTable();
        updateDashboard();
        input.focus();
    } catch (error) {
        if (generation !== queryChatGeneration || queryId !== activeQueryId) return;
        setQueryChatStatus(error.message || 'Failed to send message. Please try again.', true);
    } finally {
        queryChatSendInFlight = false;
        if (button) button.disabled = false;
    }
}

async function submitQuery() {
    const type    = document.getElementById('queryType')?.value;
    const message = document.getElementById('queryMessage')?.value.trim();

    if (!type || !message) { showWarning('Please provide a query type and message.'); return; }

    try {
        const res = await fetch('api/queries.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ student_id: studentId, student_name: getCurrentUserDisplayName(), type, message })
        });
        const result = await res.json();
        if (result.success) {
            showSuccess('Query submitted successfully.');
            document.getElementById('queryType').value    = '';
            document.getElementById('queryMessage').value = '';
            await loadQueries();
            renderQueriesTable();
            await openQueryChat(result.id);
        } else {
            showError(result.message || 'Failed to submit query');
        }
    } catch (e) { showError('Error: ' + e.message); }
}

async function resolveQuery(id) {
    try {
        const res = await fetch('api/queries.php', {
            method: 'PUT',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id, status: 'Resolved', response: 'Your query has been reviewed. The clinic staff will follow up shortly.' })
        });
        const result = await res.json();
        if (result.success) {
            showSuccess('Query resolved.');
            await loadQueries();
            renderQueriesTable();
            if (activeQueryId === Number(id)) await loadQueryChatMessages();
        }
        else showError(result.message || 'Failed');
    } catch (e) { showError('Error: ' + e.message); }
}

async function deleteQueryEntry(id) {
    const q = queries.find(q => q.id === id);
    if (!q) { showWarning('Query not found'); return; }
    if (role !== 'admin' && q.student_id !== studentId) { showWarning('Unauthorized'); return; }
    if (!confirm('Delete this query?')) return;

    try {
        const res = await fetch(`api/queries.php?id=${id}`, { method: 'DELETE', credentials: 'same-origin' });
        const result = await res.json();
        if (result.success) {
            showSuccess('Query deleted.');
            if (activeQueryId === Number(id)) closeQueryChat();
            await loadQueries();
            renderQueriesTable();
        }
        else showError(result.message || 'Failed');
    } catch (e) { showError('Error: ' + e.message); }
}

// ============================================================================
// PASSWORD
// ============================================================================

async function updatePassword() {
    const currentPassword = document.getElementById('currentPassword')?.value;
    const newPassword = document.getElementById('newPassword')?.value;
    const confirmPassword = document.getElementById('confirmPassword')?.value;

    if (!currentPassword || !newPassword || !confirmPassword) {
        showWarning('Please fill in all password fields.');
        return;
    }
    if (newPassword !== confirmPassword) {
        showWarning('Passwords do not match.');
        return;
    }
    if (newPassword.length < 8) {
        showWarning('Password must be at least 8 characters.');
        return;
    }
    if (new TextEncoder().encode(newPassword).length > 72) {
        showWarning('Password must not exceed 72 bytes.');
        return;
    }

    const updateButton = document.querySelector('#profile button[onclick="updatePassword()"]');
    if (updateButton) {
        updateButton.disabled = true;
        updateButton.textContent = 'Updating…';
    }
    try {
        const response = await fetch('api/password.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'change',
                current_password: currentPassword,
                new_password: newPassword,
                confirm_password: confirmPassword
            })
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Password update failed.');
        }

        document.getElementById('currentPassword').value = '';
        document.getElementById('newPassword').value = '';
        document.getElementById('confirmPassword').value = '';
        showSuccess('Password updated successfully.');
    } catch (error) {
        showError(error.message || 'Password update failed.');
    } finally {
        if (updateButton) {
            updateButton.disabled = false;
            updateButton.textContent = 'Update Password';
        }
    }
}

function setPasswordResetStatus(message, isError = false) {
    const status = document.getElementById('passwordResetSearchStatus');
    if (!status) return;
    status.textContent = message;
    status.classList.toggle('is-error', isError);
}

async function searchPasswordResetAccounts(event) {
    event.preventDefault();
    if (passwordResetSearchInFlight || passwordResetActionInFlight) return;

    const search = document.getElementById('passwordResetSearch').value.trim();
    const resultsContainer = document.getElementById('passwordResetResults');
    clearTemporaryPassword();
    resultsContainer.replaceChildren();

    if (search.length < 2) {
        setPasswordResetStatus('Enter at least 2 characters to search.', true);
        return;
    }

    passwordResetSearchInFlight = true;
    setPasswordResetStatus('Searching…');
    try {
        const response = await fetch('api/password.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'search', query: search })
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || result.error || 'Search failed.');
        }

        const accounts = Array.isArray(result.accounts) ? result.accounts : [];
        if (accounts.length === 0) {
            setPasswordResetStatus('No registered student accounts matched that search.');
            return;
        }

        const table = document.createElement('table');
        table.className = 'table';
        const thead = document.createElement('thead');
        const headerRow = document.createElement('tr');
        ['Student Name', 'Student ID', 'Username', 'Account', 'Action'].forEach(label => {
            const th = document.createElement('th');
            th.textContent = label;
            headerRow.appendChild(th);
        });
        thead.appendChild(headerRow);
        const tbody = document.createElement('tbody');

        accounts.forEach(account => {
            const row = document.createElement('tr');
            [account.name, account.student_id, account.username,
                Number(account.must_change_password) === 1 ? 'Reset pending' : 'Active'
            ].forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value || '';
                row.appendChild(cell);
            });

            const actionCell = document.createElement('td');
            const resetButton = document.createElement('button');
            resetButton.type = 'button';
            resetButton.className = 'edit';
            resetButton.textContent = 'Generate temporary password';
            resetButton.addEventListener('click', () => resetStudentPassword(account));
            actionCell.appendChild(resetButton);
            row.appendChild(actionCell);
            tbody.appendChild(row);
        });

        table.append(thead, tbody);
        resultsContainer.className = 'password-reset-results';
        resultsContainer.appendChild(table);
        setPasswordResetStatus(`${accounts.length} account${accounts.length === 1 ? '' : 's'} found.`);
    } catch (error) {
        setPasswordResetStatus(error.message || 'Search failed.', true);
    } finally {
        passwordResetSearchInFlight = false;
    }
}

async function resetStudentPassword(account) {
    if (passwordResetActionInFlight) return;
    if (!confirm(`Confirm you verified ${account.name} (${account.student_id}) in person before resetting this account?`)) {
        return;
    }

    passwordResetActionInFlight = true;
    const searchButton = document.querySelector('#passwordResetSearchForm button[type="submit"]');
    if (searchButton) searchButton.disabled = true;
    document.querySelectorAll('#passwordResetResults button').forEach(button => {
        button.disabled = true;
    });
    clearTemporaryPassword();
    setPasswordResetStatus('Generating a temporary password…');
    try {
        const response = await fetch('api/password.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'reset', user_id: account.user_id })
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || result.error || 'Password reset failed.');
        }

        document.getElementById('temporaryPasswordValue').textContent = result.temporary_password;
        document.getElementById('temporaryPasswordNotice').hidden = false;
        setPasswordResetStatus(`Temporary password created for ${account.name}.`);
        document.getElementById('temporaryPasswordNotice').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } catch (error) {
        setPasswordResetStatus(error.message || 'Password reset failed.', true);
    } finally {
        passwordResetActionInFlight = false;
        if (searchButton) searchButton.disabled = false;
        document.querySelectorAll('#passwordResetResults button').forEach(button => {
            button.disabled = false;
        });
    }
}

async function copyTemporaryPassword() {
    const password = document.getElementById('temporaryPasswordValue')?.textContent;
    if (!password) return;
    try {
        await navigator.clipboard.writeText(password);
        showSuccess('Temporary password copied. Share it with the student privately.');
    } catch (error) {
        showWarning('Copy is unavailable here. Select the temporary password and copy it manually.');
    }
}

function clearTemporaryPassword() {
    const notice = document.getElementById('temporaryPasswordNotice');
    const value = document.getElementById('temporaryPasswordValue');
    if (value) value.textContent = '';
    if (notice) notice.hidden = true;
}

async function checkPasswordResetStatus() {
    try {
        const response = await fetch('api/password.php', { credentials: 'same-origin', cache: 'no-store' });
        const result = await response.json();
        if (result.must_change_password) {
            sessionStorage.setItem('passwordChangeRequired', 'true');
            sessionStorage.setItem('passwordChangeExpired', result.reset_expired ? 'true' : 'false');
            window.location.replace('login.html');
            return false;
        }
        if (!response.ok) {
            sessionStorage.clear();
            window.location.replace('login.html');
            return false;
        }
        sessionStorage.removeItem('passwordChangeRequired');
        sessionStorage.removeItem('passwordChangeExpired');
        return true;
    } catch (error) {
        showError('Unable to verify account status: ' + error.message);
        return false;
    }
}

// ============================================================================
// FORM MODE
// ============================================================================

function setStudentFormMode(editMode) {
    const add = document.querySelector('.student-form button[onclick="addStudent()"]');
    const upd = document.querySelector('.student-form button[onclick="updateStudent()"]');
    if (add) add.style.display = editMode ? 'none'         : 'inline-block';
    if (upd) upd.style.display = editMode ? 'inline-block' : 'none';
}
function setAppointmentMode(editMode) {
    const btn = document.querySelector('.appointment-form button[onclick="saveAppointment()"]');
    if (btn) btn.textContent = editMode ? 'Update Appointment' : 'Request Appointment';
}

// ============================================================================
// ACTIVITY
// ============================================================================

function addActivity(action) {
    const tbody = document.getElementById('activityTable');
    if (!tbody) return;
    const tr = document.createElement('tr');
    [
        sessionStorage.getItem('currentUser') || 'System',
        action,
        new Date().toLocaleString('en-US', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
    ].forEach(value => {
        const cell = document.createElement('td');
        cell.textContent = value;
        tr.appendChild(cell);
    });
    tbody.prepend(tr);
    while (tbody.children.length > 10) tbody.removeChild(tbody.lastChild);
}

// ============================================================================
// DASHBOARD STATS
// ============================================================================

function updateDashboard() {
    const qs = document.getElementById('totalStudents');
    const qq = document.getElementById('totalQueries');
    const qa = document.getElementById('totalAppointments');
    const qt = document.getElementById('todayAppointments');

    if (qs) qs.innerText = students.length;
    if (qq) qq.innerText = role === 'admin' ? queries.length : queries.filter(q => q.student_id === studentId).length;
    if (qa) qa.innerText = role === 'admin'
        ? appointments.filter(a => a.status === 'Approved').length
        : appointments.filter(a => a.student_id === studentId && a.status === 'Approved').length;
    if (qt) {
        if (role === 'admin') {
            qt.innerText = appointments.filter(a => a.status === 'Pending').length;
        } else {
            const today = new Date().toISOString().split('T')[0];
            qt.innerText = appointments.filter(a => a.date === today && a.status === 'Approved').length;
        }
    }

    if (activityChart) {
        try { activityChart.data.datasets[0].data = getWeeklyAppointments(); activityChart.update(); }
        catch (e) { console.warn('Chart update failed:', e); }
    }
}

// ============================================================================
// LOAD DATA
// ============================================================================

async function loadData() {
    try {
        if (role === 'admin') {
            const res = await fetch('api/students.php', { credentials: 'same-origin' });
            students = res.ok ? await res.json() || [] : [];
        } else {
            students = [];
        }

        const apptRes = await fetch('api/appointments.php', { credentials: 'same-origin' });
        appointments = apptRes.ok ? await apptRes.json() || [] : [];

        renderStudentTable();
        renderAppointmentTable();

        try { initializeChart(); } catch (e) { console.warn('Chart failed:', e); }

        await loadStudentProfile();
        await loadQueries();
        renderQueriesTable();
        updateDashboard();

    } catch (e) { showError('Error loading data: ' + e.message); }
}

// ============================================================================
// AUTH
// ============================================================================

async function logout() {
    try { await fetch('api/logout.php', { credentials: 'same-origin' }); } catch (e) {}
    sessionStorage.clear();
    window.location.href = 'landing.html';
}

// ============================================================================
// STUDENT MANAGEMENT (ADMIN)
// ============================================================================

async function addStudent() {
    if (role !== 'admin') { showWarning('Unauthorized'); return; }
    if (!validateStudentForm()) return;

    const firstName = document.getElementById('studentFirstName').value.trim();
    const lastName  = document.getElementById('studentLastName').value.trim();
    const idNumber = document.getElementById('idNumber').value.trim();
    const course   = document.getElementById('course').value;
    const yearLevel = document.getElementById('yearLevel').value;
    const section  = document.getElementById('section').value.trim();
    const shift    = document.getElementById('shift').value;
    const name = `${firstName} ${lastName}`;

    try {
        const res = await fetch('api/students.php', {
            credentials: 'same-origin', method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ firstName, lastName, idNumber, course, yearLevel, section, shift })
        });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess(`Student "${name}" added`);
        await loadData();
        addActivity(`Added student: ${name}`);
        clearStudentForm();
    } catch (e) { showError(e.message); }
}

async function updateStudent() {
    if (role !== 'admin' || !selectedStudentId) return;
    if (!validateStudentForm()) return;

    const firstName = document.getElementById('studentFirstName').value.trim();
    const lastName  = document.getElementById('studentLastName').value.trim();
    const idNumber = document.getElementById('idNumber').value.trim();
    const course   = document.getElementById('course').value;
    const yearLevel = document.getElementById('yearLevel').value;
    const section  = document.getElementById('section').value.trim();
    const shift    = document.getElementById('shift').value;
    const name = `${firstName} ${lastName}`;

    try {
        const res = await fetch('api/students.php', {
            credentials: 'same-origin', method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: selectedStudentId, firstName, lastName, idNumber, course, yearLevel, section, shift })
        });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess(`Student "${name}" updated`);
        await loadData();
        addActivity(`Updated student: ${name}`);
        clearStudentForm();
    } catch (e) { showError(e.message); }
}

function editStudent(id) {
    const s = students.find(s => s.id == id);
    if (!s) { showWarning('Not found'); return; }
    selectedStudentId = id;
    const nameParts = String(s.name || '').trim().split(/\s+/).filter(Boolean);
    const academic = getStudentAcademicFields(s);
    document.getElementById('studentFirstName').value = s.first_name || nameParts[0] || '';
    document.getElementById('studentLastName').value  = s.last_name || nameParts.slice(1).join(' ');
    document.getElementById('idNumber').value = s.student_id;
    document.getElementById('course').value   = s.course;
    document.getElementById('yearLevel').value = academic.yearLevel;
    document.getElementById('section').value  = academic.section;
    document.getElementById('shift').value = s.shift || '';
    setStudentFormMode(true);
    window.scrollTo(0, 0);
}

async function deleteStudent(id) {
    if (role !== 'admin') { showWarning('Unauthorized'); return; }
    const s = students.find(s => s.id == id);
    if (!s) { showWarning('Not found'); return; }
    if (!confirm(`Delete ${s.name}?`)) return;

    try {
        const res = await fetch(`api/students.php?id=${id}`, { credentials: 'same-origin', method: 'DELETE' });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess(`"${s.name}" deleted`);
        await loadData();
        addActivity(`Deleted student: ${s.name}`);
    } catch (e) { showError(e.message); }
}

function renderStudentTable() {
    const tbody = document.getElementById('studentTableBody');
    if (!tbody) return;
    tbody.replaceChildren();
    if (students.length === 0) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:20px;">No students found</td></tr>';
        return;
    }
    students.forEach(s => {
        const tr = document.createElement('tr');
        const nameParts = String(s.name || '').trim().split(/\s+/).filter(Boolean);
        const academic = getStudentAcademicFields(s);
        const cells = [
            ['First Name', s.first_name || nameParts[0] || ''],
            ['Last Name', s.last_name || nameParts.slice(1).join(' ')],
            ['Student ID', s.student_id],
            ['Program', getStudentProgramLabel(s.course)],
            ['Year Level', academic.yearLevel ? `${academic.yearLevel}${getOrdinalSuffix(academic.yearLevel)} Year` : ''],
            ['Section / Block', academic.section],
            ['Shift', s.shift],
            ['Contact', s.contact_number],
            ['Email', s.email_address]
        ];
        cells.forEach(([label, value]) => {
            const cell = document.createElement('td');
            cell.dataset.label = label;
            cell.textContent = value || '';
            tr.appendChild(cell);
        });

        const actions = document.createElement('td');
        actions.dataset.label = 'Actions';
        const editButton = document.createElement('button');
        editButton.type = 'button';
        editButton.className = 'edit';
        editButton.textContent = 'Edit';
        editButton.addEventListener('click', () => editStudent(s.id));

        const deleteButton = document.createElement('button');
        deleteButton.type = 'button';
        deleteButton.className = 'delete';
        deleteButton.textContent = 'Delete';
        deleteButton.addEventListener('click', () => deleteStudent(s.id));
        actions.append(editButton, document.createTextNode(' '), deleteButton);
        tr.appendChild(actions);
        tbody.appendChild(tr);
    });
}

function getStudentAcademicFields(student) {
    let yearLevel = student.year_level ? String(student.year_level) : '';
    let section = String(student.section || '').trim();
    const legacySection = /^([1-4])\s*-?\s*([A-E])$/i.exec(section);
    if (legacySection) {
        if (!yearLevel) yearLevel = legacySection[1];
        section = legacySection[2].toUpperCase();
    }
    return { yearLevel, section };
}

function getStudentProgramLabel(program) {
    if (!program) return '';
    const courseSelect = document.getElementById('course');
    const option = courseSelect && Array.from(courseSelect.options).find(item => item.value === program);
    return option ? option.textContent : program;
}

function getOrdinalSuffix(yearLevel) {
    return yearLevel === '1' ? 'st' : yearLevel === '2' ? 'nd' : yearLevel === '3' ? 'rd' : 'th';
}

// ============================================================================
// APPOINTMENTS
// ============================================================================

async function saveAppointment() {
    selectedAppointmentId ? await updateAppointment() : await addAppointment();
}

async function addAppointment() {
    if (!validateAppointmentForm()) return;
    const { name, id, date, time, concern } = getAppointmentFormValues();

    if (role !== 'admin' && id !== studentId) {
        showWarning('You can only book appointments for yourself');
        return;
    }

    try {
        const res = await fetch('api/appointments.php', {
            credentials: 'same-origin', method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name, id, date, time, concern })
        });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess(`Appointment scheduled for ${formatDateTime(date, time)}`);
        await loadData();
        addActivity(`Scheduled appointment on ${formatDate(date)}`);
        clearAppointmentForm();
    } catch (e) { showError(e.message); }
}

async function updateAppointment() {
    if (!selectedAppointmentId || !validateAppointmentForm()) return;
    const { name, id, date, time, concern } = getAppointmentFormValues();

    if (role !== 'admin' && id !== studentId) {
        showWarning('You can only update your own appointments');
        return;
    }

    try {
        const res = await fetch('api/appointments.php', {
            credentials: 'same-origin', method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: selectedAppointmentId, name, student_id: id, date, time, concern })
        });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess('Appointment updated');
        await loadData();
        clearAppointmentForm();
    } catch (e) { showError(e.message); }
}

function editAppointment(id) {
    const a = appointments.find(a => a.id == id);
    if (!a) { showWarning('Not found'); return; }
    if (role !== 'admin' && a.student_id !== studentId) { showWarning('Unauthorized'); return; }

    selectedAppointmentId = id;
    document.getElementById('appointmentDate').value = a.date;
    document.getElementById('appointmentTime').value = a.time;
    document.getElementById('concern').value         = a.concern;

    if (role !== 'admin') {
        const si = document.getElementById('studentIdInput');
        if (si) si.value = a.student_id;
    }

    setAppointmentMode(true);
    window.scrollTo(0, 0);
}

async function deleteAppointment(id) {
    const a = appointments.find(a => a.id == id);
    if (!a) { showWarning('Not found'); return; }
    if (role !== 'admin' && a.student_id !== studentId) { showWarning('Unauthorized'); return; }
    if (!confirm(`Delete appointment on ${formatDate(a.date)}?`)) return;

    try {
        const res = await fetch(`api/appointments.php?id=${id}`, { credentials: 'same-origin', method: 'DELETE' });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess('Appointment deleted');
        await loadData();
        clearAppointmentForm();
    } catch (e) { showError(e.message); }
}

async function updateAppointmentStatus(id, status) {
    if (role !== 'admin') { showError('Unauthorized'); return; }
    const adminNotes = status === 'Rejected' ? (prompt('Reason for rejection (optional):') || '') : '';

    try {
        const res = await fetch('api/appointments.php', {
            credentials: 'same-origin', method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id, status, admin_notes: adminNotes })
        });
        const result = await res.json();
        if (!res.ok) throw new Error(result.error || result.message || 'Failed');
        showSuccess(`Appointment ${status.toLowerCase()}`);
        await loadData();
    } catch (e) { showError(e.message); }
}

function renderAppointmentTable() {
    const tbody = document.querySelector('#appointmentTable tbody');
    if (!tbody) return;
    tbody.innerHTML = '';

    const list = role === 'admin' ? appointments : appointments.filter(a => a.student_id === studentId);
    const isAdmin = role === 'admin';

    if (list.length === 0) {
        tbody.innerHTML = `<tr><td colspan="${isAdmin ? 7 : 5}" style="text-align:center;padding:20px;">No appointments found</td></tr>`;
        return;
    }

    list.forEach(a => {
        const canEdit = role === 'admin' || (a.student_id === studentId && a.status === 'Pending');
        let btns = '';
        if (canEdit) btns += `<button class="edit" onclick="editAppointment(${a.id})">Edit</button> <button class="delete" onclick="deleteAppointment(${a.id})">Delete</button> `;
        if (isAdmin && a.status === 'Pending') btns += `<button class="approve" onclick="updateAppointmentStatus(${a.id},'Approved')">Approve</button> <button class="reject" onclick="updateAppointmentStatus(${a.id},'Rejected')">Reject</button>`;

        const statusClass = a.status === 'Approved' ? 'resolved' : a.status === 'Rejected' ? 'error' : 'pending';
        const badge = `<span class="status-badge ${statusClass}">${a.status}</span>`;
        const tr = document.createElement('tr');

        tr.innerHTML = isAdmin
            ? `<td>${escapeHtml(a.name || '')}</td><td>${escapeHtml(a.student_id || '')}</td><td>${escapeHtml(formatDate(a.date))}</td><td>${escapeHtml(formatTime(a.time))}</td><td>${escapeHtml(a.concern || '')}</td><td>${badge}</td><td>${btns}</td>`
            : `<td>${escapeHtml(formatDate(a.date))}</td><td>${escapeHtml(formatTime(a.time))}</td><td>${escapeHtml(a.concern || '')}</td><td>${badge}</td><td>${btns}</td>`;
        tbody.appendChild(tr);
    });
}

// ============================================================================
// CHART
// ============================================================================

function initializeChart() {
    const el = document.getElementById('activityChart');
    if (!el) return;
    const ctx = el.getContext('2d');
    if (!ctx) return;
    if (activityChart) { try { activityChart.destroy(); } catch(e){} activityChart = null; }

    activityChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'],
            datasets: [{ label:'Appointments', data: getWeeklyAppointments(), borderColor:'#1e88e5', backgroundColor:'rgba(30,136,229,0.1)', borderWidth:2, fill:true, tension:0.4, pointBackgroundColor:'#1e88e5', pointBorderColor:'#fff', pointBorderWidth:2, pointRadius:5, pointHoverRadius:7 }]
        },
        options: { responsive:true, maintainAspectRatio:true, plugins:{legend:{display:true,position:'top'}}, scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
    });
}

// ============================================================================
// INIT
// ============================================================================

async function init() {
    if (sessionStorage.getItem('isLoggedIn') !== 'true') {
        window.location.href = 'login.html';
        return;
    }
    if (sessionStorage.getItem('passwordChangeRequired') === 'true') {
        window.location.replace('login.html');
        return;
    }
    if (!await checkPasswordResetStatus()) return;

    if (typeof window.bindPasswordStrength === 'function') {
        window.bindPasswordStrength('newPassword', 'newPasswordGuidance');
        window.bindPasswordMatch('newPassword', 'confirmPassword', 'confirmPasswordMatch');
    }

    const page = window.location.pathname.split('/').pop();
    if (role === 'admin'   && page === 'student-dashboard.html') { window.location.href = 'admin-dashboard.html'; return; }
    if (role === 'student' && page === 'admin-dashboard.html')   { window.location.href = 'student-dashboard.html'; return; }

    if (role !== 'admin') document.querySelectorAll('.admin-only').forEach(el => el.style.display = 'none');

    setStudentFormMode(false);
    setAppointmentMode(false);

    // *** FIX: Fill student ID fields right now, before any API call ***
    prefillStudentIdFields();

    document.getElementById('logoutLink')?.addEventListener('click', e => { e.preventDefault(); logout(); });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stopQueryChatPolling();
        } else if (activeQueryId) {
            pollQueryChat();
            startQueryChatPolling();
        }
    });

    await loadData();
    window.initComplete = true;
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}

// ============================================================================
// GLOBAL EXPORTS
// ============================================================================
window.logout                  = logout;
window.showSuccess             = showSuccess;
window.showError               = showError;
window.showWarning             = showWarning;
window.addStudent              = addStudent;
window.updateStudent           = updateStudent;
window.editStudent             = editStudent;
window.deleteStudent           = deleteStudent;
window.saveAppointment         = saveAppointment;
window.addAppointment          = addAppointment;
window.updateAppointment       = updateAppointment;
window.editAppointment         = editAppointment;
window.deleteAppointment       = deleteAppointment;
window.updateAppointmentStatus = updateAppointmentStatus;
window.clearStudentForm        = clearStudentForm;
window.clearAppointmentForm    = clearAppointmentForm;
window.clearStudentInfoForm    = clearStudentInfoForm;
window.saveStudentInfo         = saveStudentInfo;
window.submitQuery             = submitQuery;
window.openQueryChat            = openQueryChat;
window.closeQueryChat           = closeQueryChat;
window.sendQueryMessage         = sendQueryMessage;
window.updatePassword          = updatePassword;
window.searchPasswordResetAccounts = searchPasswordResetAccounts;
window.copyTemporaryPassword   = copyTemporaryPassword;
window.clearTemporaryPassword = clearTemporaryPassword;
window.resolveQuery            = resolveQuery;
window.deleteQueryEntry        = deleteQueryEntry;

// ============================================================================
// STUDENT CHATBOT
// ============================================================================

const clinicChatHistory = [];

function normalizeChatMessage(message) {
    return String(message || '')
        .replace(/\s+/g, ' ')
        .trim();
}

async function getClinicChatReply(message) {
    const input = normalizeChatMessage(message);

    if (!input) {
        return 'Please type your question so I can help you.';
    }

    try {
        const response = await fetch('api/chatbot.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                question: input,
                history: clinicChatHistory.slice(-8)
            })
        });

        const data = await response.json().catch(() => null);

        if (!response.ok || !data || !data.reply) {
            throw new Error(data && data.error ? data.error : 'AI service is unavailable');
        }

        clinicChatHistory.push({ role: 'user', content: input });
        clinicChatHistory.push({ role: 'assistant', content: data.reply });

        return data.reply;
    } catch (error) {
        return error && error.message
            ? error.message
            : 'The assistant is temporarily unavailable. Please try again or contact the clinic desk.';
    }
}

function appendChatMessage(role, text) {
    const messages = document.getElementById('chatbotMessages');
    if (!messages) return;

    const bubble = document.createElement('div');
    bubble.className = `chatbot-bubble ${role}`;
    bubble.textContent = text;
    messages.appendChild(bubble);
    messages.scrollTop = messages.scrollHeight;
}

let chatbotBusy = false;

async function sendChatbotMessage(message) {
    const input = document.getElementById('chatbotInput');
    const text = String(message || '').trim();
    if (!text || chatbotBusy) return;

    chatbotBusy = true;
    appendChatMessage('user', text);
    if (input) input.value = '';

    // Typing indicator while waiting for the AI
    appendChatMessage('bot', 'Typing...');
    const messages = document.getElementById('chatbotMessages');
    const typingBubble = messages ? messages.lastElementChild : null;

    try {
        const reply = await getClinicChatReply(text);
        if (typingBubble) typingBubble.textContent = reply;
    } finally {
        chatbotBusy = false;
        if (messages) messages.scrollTop = messages.scrollHeight;
    }
}

function initChatbot() {
    const toggle = document.getElementById('chatbotToggle');
    const closeBtn  = document.getElementById('chatbotClose');
    const panel = document.getElementById('chatbotPanel');
    const form = document.getElementById('chatbotForm');
    const input = document.getElementById('chatbotInput');
    const suggestions = document.querySelectorAll('.suggestion-pill');

    if (!toggle || !panel || !form) return;

    toggle.addEventListener('click', () => {
        const isOpen = panel.classList.contains('open');
        panel.classList.toggle('open', !isOpen);
    });

    closeBtn?.addEventListener('click', () => panel.classList.remove('open'));

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        sendChatbotMessage(input?.value || '');
    });

    suggestions.forEach((button) => {
        button.addEventListener('click', () => {
            sendChatbotMessage(button.dataset.prompt || button.textContent);
            panel.classList.add('open');
        });
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initChatbot);
} else {
    initChatbot();
}