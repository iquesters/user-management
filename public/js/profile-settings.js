// Settings page (resources/views/profile/profile-setting.blade.php).
// The forms themselves are schema forms (form.js); this only keeps the open
// section in the URL (?tab=) so a reload, or a redirect after saving, stays on it,
// and saves the file of "Download my data".
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('#settingsNav [data-bs-toggle="pill"]').forEach(function (button) {
        button.addEventListener('shown.bs.tab', function () {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', button.dataset.section);
            history.replaceState(null, '', url);
        });
    });

    // Download my data: the button asks for a code, the form "account-data-code" sends it, and
    // its answer is the file.
    const box = document.getElementById('download-data');
    if (!box) return;
    const start = document.getElementById('download-my-data');
    const step = document.getElementById('download-my-data-code');
    const message = document.getElementById('download-my-data-message');
    const say = function (text, failed) {
        message.textContent = text;
        message.className = 'small mt-3 ' + (failed ? 'text-danger' : 'text-success');
    };
    const showCode = function (show) {
        step.hidden = !show;
        start.hidden = show;
        document.getElementById('account-data-code')?.reset?.();
    };

    start.addEventListener('click', async function () {
        start.disabled = true;
        say('', false);
        try {
            const response = await fetch(box.dataset.codeUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', ...window.uiCsrfHeaders(box.dataset.codeUrl) },
                credentials: 'same-origin',
            });
            const answer = await response.json().catch(function () { return null; });
            const sent = answer?.response_schema?.data;
            if (!response.ok || !sent?.masked_identifier) {
                throw new Error(answer?.message || 'Something went wrong. Please try again.');
            }
            step.querySelector('[data-sent-to]').textContent = sent.masked_identifier;
            step.querySelector('[data-sent-by]').textContent = sent.delivery_channel === 'whatsapp' ? ' on WhatsApp' : '';
            showCode(true);
        } catch (e) {
            say(e instanceof TypeError ? "You're offline. Check your connection and try again." : e.message, true);
        } finally {
            start.disabled = false;
        }
    });

    document.getElementById('download-my-data-cancel').addEventListener('click', function () { showCode(false); });

    window.addEventListener('lab-form:submitted', function (event) {
        if (event.detail.formId !== 'account-data-code') return;
        event.preventDefault(); // the page shows it: no reload
        const answer = event.detail.response;
        const data = answer?.response_schema?.data || answer?.data;
        if (!data?.file) return;
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([JSON.stringify(data.file, null, 2)], { type: 'application/json' }));
        link.download = data.file_name;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(link.href); }, 10000);
        showCode(false);
        say('Your data is downloaded. The file is private, so keep it safe.', false);
    });
});
