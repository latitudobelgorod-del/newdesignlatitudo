'use strict';
// GSM 03.38 default alphabet and extension table. ESC itself is not printable.
const SmsComposer = (() => {
    const basic = new Set(Array.from('@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà'));
    const extended = new Set(Array.from('\f^{}\\[~]|€'));
    function count(raw) {
        // Exactly the same trim used by the submit handler, with LF line endings.
        const text = raw.replace(/\r\n?/g, '\n').trim();
        const chars = Array.from(text);
        const gsm = chars.every(c => basic.has(c) || extended.has(c));
        const weights = chars.map(c => gsm ? (extended.has(c) ? 2 : 1) : c.length);
        const units = weights.reduce((sum, n) => sum + n, 0);
        const single = gsm ? 160 : 70, multipart = gsm ? 153 : 67;
        let parts = units ? 1 : 0;
        if (units > single) {
            parts = 1;
            let used = 0;
            for (const weight of weights) {
                if (used + weight > multipart) { parts++; used = 0; }
                used += weight;
            }
        }
        return { text, characters: chars.length, units, parts, encoding: gsm ? 'GSM-7' : 'Unicode', limit: units > single ? multipart : single };
    }
    return { count };
})();
if (typeof module !== 'undefined' && module.exports) module.exports = SmsComposer;
