(() => {
    'use strict';

    const payload = document.getElementById('glint-ops-pairing-json');
    const canvas = document.getElementById('glint-ops-pairing-qr');
    const fallback = document.getElementById('glint-ops-pairing-fallback');
    const copy = document.getElementById('glint-ops-copy-pairing');
    const copied = document.getElementById('glint-ops-copy-status');
    if (!payload || !canvas || !fallback || !copy || !copied) return;

    copy.hidden = false;
    copy.addEventListener('click', async () => {
        copied.hidden = true;
        try {
            await navigator.clipboard.writeText(payload.value);
            copied.hidden = false;
        } catch {
            payload.focus();
            payload.select();
        }
    });

    try {
        const qr = window.qrcode(0, 'M');
        // PHP's compact JSON keeps non-ASCII characters escaped inside the QR payload.
        qr.addData(payload.value, 'Byte');
        qr.make();

        const cellSize = 5;
        const quietZone = 4 * cellSize;
        const size = qr.getModuleCount() * cellSize + 2 * quietZone;
        canvas.width = size;
        canvas.height = size;
        const context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, size, size);
        context.translate(quietZone, quietZone);
        qr.renderTo2dContext(context, cellSize);
        canvas.hidden = false;
    } catch {
        fallback.open = true;
    }
})();
