'use strict';

const $ = (id) => document.getElementById(id);
const api = (path, opts) => fetch(path, opts).then((r) => r.json());

// --- Tab switching -----------------------------------------------------------
document.querySelectorAll('nav button').forEach((btn) => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('nav button').forEach((b) => b.classList.remove('active'));
    btn.classList.add('active');
    document.querySelectorAll('.tab').forEach((t) => t.classList.add('hidden'));
    $('tab-' + btn.dataset.tab).classList.remove('hidden');
    if (btn.dataset.tab === 'members') loadMembers();
    if (btn.dataset.tab === 'logs') loadLogs();
  });
});

// --- Enroll: webcam + file ---------------------------------------------------
let stream = null;
let capturedBlob = null;

$('e-start').addEventListener('click', async () => {
  try {
    stream = await navigator.mediaDevices.getUserMedia({ video: true });
    const v = $('e-video');
    v.srcObject = stream;
    v.classList.remove('hidden');
    $('e-preview').classList.add('hidden');
  } catch (err) {
    showMsg('e-msg', 'เปิดกล้องไม่ได้: ' + err.message, false);
  }
});

$('e-capture').addEventListener('click', () => {
  const v = $('e-video');
  if (!stream) { showMsg('e-msg', 'กรุณาเปิดกล้องก่อน', false); return; }
  const c = $('e-canvas');
  c.width = v.videoWidth; c.height = v.videoHeight;
  c.getContext('2d').drawImage(v, 0, 0);
  c.toBlob((blob) => {
    capturedBlob = blob;
    const img = $('e-preview');
    img.src = URL.createObjectURL(blob);
    img.classList.remove('hidden');
    $('e-video').classList.add('hidden');
  }, 'image/jpeg', 0.92);
});

$('e-file').addEventListener('change', (ev) => {
  const f = ev.target.files[0];
  if (!f) return;
  capturedBlob = f;
  const img = $('e-preview');
  img.src = URL.createObjectURL(f);
  img.classList.remove('hidden');
  $('e-video').classList.add('hidden');
});

$('e-submit').addEventListener('click', async () => {
  const name = $('e-name').value.trim();
  if (!name) { showMsg('e-msg', 'กรุณากรอกชื่อ', false); return; }
  if (!capturedBlob) { showMsg('e-msg', 'กรุณาถ่ายภาพหรือเลือกไฟล์รูป', false); return; }
  const fd = new FormData();
  fd.append('name', name);
  fd.append('code', $('e-code').value.trim());
  fd.append('email', $('e-email').value.trim());
  fd.append('phone', $('e-phone').value.trim());
  fd.append('note', $('e-note').value.trim());
  fd.append('image', capturedBlob, 'face.jpg');
  try {
    const res = await api('/api/enroll', { method: 'POST', body: fd });
    if (res.ok) {
      showMsg('e-msg', `บันทึกสำเร็จ (member #${res.member_id}, ใบหน้า ${res.faces} รูป)`, true);
      ['e-name', 'e-code', 'e-email', 'e-phone', 'e-note'].forEach((id) => ($(id).value = ''));
    } else {
      showMsg('e-msg', 'ผิดพลาด: ' + res.error, false);
    }
  } catch (err) {
    showMsg('e-msg', 'ผิดพลาด: ' + err.message, false);
  }
});

// --- Members -----------------------------------------------------------------
async function loadMembers() {
  const res = await api('/api/members');
  renderMembers('m-body', res.members || [], true);
}

function renderMembers(bodyId, members, withDelete) {
  const tb = $(bodyId);
  tb.innerHTML = '';
  members.forEach((m) => {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td>${m.id}</td><td>${esc(m.code)}</td><td>${esc(m.name)}</td>
      <td>${esc(m.email)}</td><td>${esc(m.phone)}</td>
      <td><span class="badge">${m.face_count}</span></td>`;
    if (withDelete) {
      const td = document.createElement('td');
      const btn = document.createElement('button');
      btn.textContent = 'ลบ';
      btn.onclick = async () => {
        if (!confirm('ลบสมาชิก ' + m.name + ' ?')) return;
        await api('/api/members/' + m.id, { method: 'DELETE' });
        loadMembers();
      };
      td.appendChild(btn);
      tr.appendChild(td);
    }
    tb.appendChild(tr);
  });
}

// --- Search ------------------------------------------------------------------
let searchTimer = null;
$('s-q').addEventListener('input', (ev) => {
  clearTimeout(searchTimer);
  const q = ev.target.value.trim();
  searchTimer = setTimeout(async () => {
    const res = await api('/api/search?q=' + encodeURIComponent(q));
    renderMembers('s-body', res.members || [], false);
  }, 250);
});

// --- Logs --------------------------------------------------------------------
async function loadLogs() {
  const res = await api('/api/logs');
  const tb = $('l-body');
  tb.innerHTML = '';
  (res.logs || []).forEach((l) => {
    const tr = document.createElement('tr');
    const result = l.matched == 1
      ? '<span class="badge" style="background:#065f46">พบ</span>'
      : '<span class="badge" style="background:#7f1d1d">ไม่พบ</span>';
    tr.innerHTML = `<td>${esc(l.created_at)}</td><td>${esc(l.device_id)}</td>
      <td>${result}</td><td>${esc(l.member_name)}</td>
      <td>${l.similarity != null ? Number(l.similarity).toFixed(3) : '-'}</td>`;
    tb.appendChild(tr);
  });
}

function esc(s) {
  if (s == null) return '';
  return String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}
function showMsg(id, text, ok) {
  const el = $(id);
  el.className = 'msg ' + (ok ? 'ok' : 'err');
  el.textContent = text;
}
