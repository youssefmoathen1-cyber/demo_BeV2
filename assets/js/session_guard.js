/**
 * حارس الجلسة — يمنع انتهاء الجلسة أثناء عمل المستخدم.
 * الميزات:
 *   1) تجديد دوري (keepalive) لإبقاء الجلسة حيّة أثناء عمل المستخدم.
 *   2) تنبيه قبل الانتهاء بـ 2 دقيقة مع زر "تجديد".
 *
 * ملاحظة: أُلغيت خاصية حفظ/استعادة مسودات النماذج (الإصدار السابق 3 و4)
 * لأن استعادتها الآلية كانت تطلق أحداث change على قوائم ذات
 * onchange="this.form.submit()" فتسبب تنقلاً متسلسلاً لا نهائياً بين الروابط
 * (لا سيما في صفحة التقارير المالية). ونظّفنا مفاتيح المسودات القديمة أدناه.
 */
(function () {
    'use strict';

    var LIFETIME = (window.__SESSION_LIFETIME__ && window.__SESSION_LIFETIME__ > 0) ? window.__SESSION_LIFETIME__ : 1800;
    var WARN_BEFORE = 120; // ثانية قبل الانتهاء
    var PING_INTERVAL = Math.max(60, Math.floor(LIFETIME / 2)); // ثانية
    var LAST_ACTIVITY = Math.floor(Date.now() / 1000);
    var MODAL_SHOWN = false;

    function ping() {
        if (typeof fetch !== 'function') return;
        fetch(window.location.origin + '/auth/keepalive.php', { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (j) { if (j.ok) LAST_ACTIVITY = Math.floor(Date.now() / 1000); })
            .catch(function () { /* تجاهل */ });
    }

    function showWarnModal() {
        if (MODAL_SHOWN) return;
        MODAL_SHOWN = true;
        if (document.getElementById('mmcSessionModal')) return;
        var ov = document.createElement('div');
        ov.id = 'mmcSessionModal';
        ov.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100000;display:flex;align-items:center;justify-content:center;';
        ov.innerHTML = '<div style="background:#fff;color:#222;border-radius:12px;padding:24px;max-width:420px;font-family:Tahoma,Arial;direction:rtl;text-align:center;">' +
            '<h5 style="margin-bottom:12px;">ستنتهي جلستك قريبًا</h5>' +
            '<p style="font-size:14px;color:#555;">بقي أقل من دقيقتين. لتجنّب فقدان ما كتبته، جدّد الجلسة.</p>' +
            '<button id="mmcRenew" style="background:#0d6efd;color:#fff;border:0;border-radius:8px;padding:10px 18px;margin-top:8px;cursor:pointer;">تجديد الجلسة</button>' +
            '</div>';
        document.body.appendChild(ov);
        document.getElementById('mmcRenew').onclick = function () {
            ping();
            LAST_ACTIVITY = Math.floor(Date.now() / 1000);
            MODAL_SHOWN = false;
            ov.remove();
        };
    }

    function tick() {
        var now = Math.floor(Date.now() / 1000);
        var idle = now - LAST_ACTIVITY;
        var remaining = LIFETIME - idle;
        if (remaining <= WARN_BEFORE && remaining > 0) {
            showWarnModal();
        }
    }

    /** تنظيف لمرة واحدة: مفاتيح مسودات قديمة من الإصدار الملغى */
    function purgeLegacyDrafts() {
        try {
            var doomed = [];
            for (var i = 0; i < sessionStorage.length; i++) {
                var k = sessionStorage.key(i);
                if (k && k.indexOf('mmc_draft_') === 0) doomed.push(k);
            }
            doomed.forEach(function (k) { sessionStorage.removeItem(k); });
        } catch (e) { /* تجاهل */ }
    }

    document.addEventListener('DOMContentLoaded', function () {
        purgeLegacyDrafts();
        setInterval(ping, PING_INTERVAL * 1000);
        setInterval(tick, 15 * 1000);
        // تسجيل آخر نشاط عند التفاعل
        ['click', 'keydown', 'mousemove', 'scroll', 'input'].forEach(function (ev) {
            window.addEventListener(ev, function () { LAST_ACTIVITY = Math.floor(Date.now() / 1000); }, { passive: true });
        });
    });
})();
