/**
 * REQ-16.02 — the explorer's interactive half.
 *
 * WHAT THIS FILE MUST NOT DO
 * --------------------------
 * Decide anything. It moves a row after the server says the move succeeded, and
 * on any other answer it puts the row back and says why. An implementation that
 * reorders the DOM first and tells the server afterwards looks correct in a demo
 * and leaves the stored `folder_id` where it was — the file appears moved,
 * survives a refresh as unmoved, and nobody notices until a client opens the
 * folder from the other machine.
 *
 * The same rule covers delete: the row goes only after a 200.
 *
 * WHY THE CSRF TOKEN COMES FROM THE META TAG
 * ------------------------------------------
 * The page is Blade-rendered, so the token is already in the document. Reading
 * it here keeps every mutation on the same session token the forms use; minting a
 * second one from a cookie would work until the session rotates.
 */

(() => {
  const root = document.querySelector('[data-workspace]');
  if (!root) return;

  const workspaceId = root.dataset.workspace;
  const status = root.querySelector('[data-status]');
  const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

  const say = (message) => {
    if (status) status.textContent = message;
  };

  const jsonHeaders = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-CSRF-TOKEN': token,
  };

  /* ── drag and drop ──────────────────────────────────────────────────── */

  let dragging = null;

  root.querySelectorAll('[data-file][data-movable="1"]').forEach((row) => {
    row.addEventListener('dragstart', (event) => {
      dragging = row;
      event.dataTransfer.effectAllowed = 'move';
      /* Some browsers cancel a drag with no payload; the uuid is what the
       * server needs, and it is also how the drop handler knows what to move
       * when the event's own dataTransfer is empty. */
      event.dataTransfer.setData('text/plain', row.dataset.file);
      row.classList.add('is-dragging');
    });

    row.addEventListener('dragend', () => {
      row.classList.remove('is-dragging');
      dragging = null;
    });
  });

  root.querySelectorAll('[data-drop-target], .v-ws-tree__link').forEach((zone) => {
    zone.addEventListener('dragover', (event) => {
      if (!dragging) return;
      event.preventDefault();          // mandatory, or `drop` never fires
      event.dataTransfer.dropEffect = 'move';
      zone.classList.add('is-droppable');
    });

    zone.addEventListener('dragleave', () => zone.classList.remove('is-droppable'));

    zone.addEventListener('drop', async (event) => {
      if (!dragging) return;
      event.preventDefault();
      zone.classList.remove('is-droppable');

      const row = dragging;
      const uuid = row.dataset.file;

      /* The drop target carries its folder id in the href of a tree link, or is
       * the current folder's list. Read it from the URL rather than inventing a
       * second attribute that can fall out of step with the navigation. */
      let targetFolder = root.dataset.folder || null;

      if (zone.tagName === 'A') {
        const url = new URL(zone.href, window.location.origin);
        targetFolder = url.searchParams.get('folder');
      }

      if (String(targetFolder ?? '') === String(root.dataset.folder ?? '')) {
        say('فایل همین حالا در این پوشه است.');
        return;
      }

      try {
        const response = await fetch(`/workspace/${workspaceId}/files/${uuid}/move`, {
          method: 'PATCH',
          headers: jsonHeaders,
          body: JSON.stringify({ folder_id: targetFolder === null ? null : Number(targetFolder) }),
          credentials: 'same-origin',
        });

        if (response.ok) {
          row.remove();
          say('فایل منتقل شد.');
          return;
        }

        /* 423 = someone else holds the lock. Saying so is the whole point of
         * having the lock; a generic "failed" would send the user to support. */
        const reason = response.status === 423
          ? 'این فایل توسط کاربر دیگری قفل شده است.'
          : response.status === 403
            ? 'اجازهٔ جابه‌جایی این فایل را ندارید.'
            : 'انتقال انجام نشد.';

        say(reason);
        row.classList.add('is-refused');
        setTimeout(() => row.classList.remove('is-refused'), 1200);
      } catch {
        say('ارتباط با سرور برقرار نشد. دوباره تلاش کنید.');
      }
    });
  });

  /* ── delete ─────────────────────────────────────────────────────────── */

  root.querySelectorAll('[data-delete]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();

      if (!window.confirm('این فایل به سبد حذف منتقل می‌شود. ادامه می‌دهید؟')) return;

      const response = await fetch(form.action, {
        method: 'POST',
        headers: jsonHeaders,
        /* The route is DELETE; the form is POST because a browser cannot send a
         * DELETE, and Laravel reads `_method`. */
        body: JSON.stringify({ _method: 'DELETE' }),
        credentials: 'same-origin',
      });

      if (response.ok) {
        form.closest('[data-file]')?.remove();
        say('فایل به سبد حذف منتقل شد.');
      } else if (response.status === 423) {
        say('این فایل قفل است و فعلاً حذف نمی‌شود.');
      } else {
        say('حذف انجام نشد.');
      }
    });
  });

  /* ── upload with progress and retry ─────────────────────────────────── */

  const upload = root.querySelector('[data-upload]');

  upload?.addEventListener('submit', (event) => {
    event.preventDefault();

    const bar = upload.querySelector('progress');
    const body = new FormData(upload);

    /* XHR rather than fetch: fetch still has no upload-progress event, and
     * "Drag&Drop با پیشرفت" in §5.2 means a real percentage, not a spinner. */
    const send = () => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', upload.action);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.setRequestHeader('X-CSRF-TOKEN', token);

      if (bar) bar.hidden = false;

      xhr.upload.addEventListener('progress', (e) => {
        if (bar && e.lengthComputable) bar.value = Math.round((e.loaded / e.total) * 100);
      });

      xhr.addEventListener('load', () => {
        if (xhr.status >= 200 && xhr.status < 300) {
          say('بارگذاری انجام شد.');
          window.location.reload();
          return;
        }

        /* RETRY, NOT SILENT FAILURE. A dropped connection mid-upload is the
         * common case on a slow office line, and the user's only sane next
         * action is to try again — so the control offers it instead of asking
         * them to find the file again. */
        say('بارگذاری ناموفق بود.');
        const again = document.createElement('button');
        again.type = 'button';
        again.className = 'v-btn v-btn--sm';
        again.textContent = 'تلاش دوباره';
        again.addEventListener('click', () => {
          again.remove();
          send();
        });
        upload.appendChild(again);
      });

      xhr.addEventListener('error', () => say('ارتباط قطع شد. تلاش دوباره کنید.'));

      xhr.send(body);
    };

    send();
  });
})();
