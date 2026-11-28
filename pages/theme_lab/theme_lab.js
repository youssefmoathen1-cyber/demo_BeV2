/* مختبر الثيمات - منطق المعاينة الحيّة ومفتش الخصائص */
(function () {
    'use strict';

    var cfg = window.LAB || {};
    var model = document.getElementById('theme-model');
    if (!model || !cfg.themes) return;

    var themeList = document.getElementById('labThemeList');
    var overrideStyle = document.getElementById('labOverrideStyle');
    var liveStyle = document.getElementById('labLiveStyle');
    var fontFaceStyle = document.createElement('style');
    document.head.appendChild(fontFaceStyle);
    var propsBox = document.getElementById('labProps');
    var saveBtn = document.getElementById('labSaveBtn');
    var resetBtn = document.getElementById('labResetBtn');
    var PROPS = Object.keys(cfg.props || {});
    var PROP_GROUPS = [
        { name: 'الألوان والخلفية', props: ['color', 'background-color', 'background-image', 'border-color'] },
        { name: 'الخط والنص', props: ['font-family', 'font-size', 'font-weight', 'line-height', 'text-align'] },
        { name: 'المساحات والحدود', props: ['border-radius', 'padding'] },
        { name: 'التأثيرات', props: ['box-shadow', 'opacity'] }
    ];
    var propFilter = '';
    var MODE_KEYS = ['--body-bg', '--card-bg', '--text-color', '--text-muted', '--border-color',
        '--input-bg', '--filter-bg', '--sidebar-text', '--header-bg'];
    var RGB_KEYS = ['--primary', '--primary-dark', '--secondary', '--success', '--danger', '--warning', '--info'];

    var state = {
        theme: null,
        vars: {},
        // نبدأ من وضع الصفحة المحفوظ في الهيدر حتى تبقى المعاينة متزامنة معه
        mode: document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark',
        overrides: {},
        selectedKey: null,
        selectedEl: null,
        draft: null,
        draftToken: 0,
        busy: false
    };

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function hexToRgb(hex) {
        var m = /^#([0-9a-f]{6})$/i.exec(String(hex || '').trim());
        if (!m) return null;
        return parseInt(m[1].substr(0, 2), 16) + ',' + parseInt(m[1].substr(2, 2), 16) + ',' + parseInt(m[1].substr(4, 2), 16);
    }

    function toHex(value) {
        var v = String(value || '').trim();
        if (/^#[0-9a-f]{6}$/i.test(v)) return v;
        if (/^#[0-9a-f]{3}$/i.test(v)) {
            return '#' + v[1] + v[1] + v[2] + v[2] + v[3] + v[3];
        }
        var m = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i.exec(v);
        if (m) {
            return '#' + [m[1], m[2], m[3]].map(function (n) {
                return ('0' + parseInt(n, 10).toString(16)).slice(-2);
            }).join('');
        }
        return '#000000';
    }

    // دمج قيم الثيم مع قيم الوضع (المفتاح -dark / -light واللاحقة __mode)
    function resolvedVars(vars, mode) {
        var out = {};
        Object.keys(vars || {}).forEach(function (k) { out[k] = vars[k]; });

        MODE_KEYS.forEach(function (k) {
            var v = vars[k + '-' + mode];
            if (typeof v === 'string' && v !== '' && v !== 'Array') out[k] = v;
        });
        var suffix = '__' + mode;
        Object.keys(vars || {}).forEach(function (k) {
            if (k.length > suffix.length && k.slice(-suffix.length) === suffix) {
                out[k.slice(0, -suffix.length)] = vars[k];
            }
        });
        RGB_KEYS.forEach(function (k) {
            if (!out[k + '-rgb']) {
                var rgb = hexToRgb(out[k]);
                if (rgb) out[k + '-rgb'] = rgb;
            }
        });
        out['--font-family-primary'] = "'" + (out['--font-family'] || 'Tajawal') + "', 'Segoe UI', -apple-system, sans-serif";
        return out;
    }

    function applyVars(mode) {
        var vars = resolvedVars(state.vars, mode);
        model.style.cssText = '';
        Object.keys(vars).forEach(function (k) {
            var v = vars[k];
            if (typeof v === 'string' || typeof v === 'number') {
                model.style.setProperty(k, String(v));
            }
        });
    }

    function renderThemes() {
        themeList.innerHTML = '';
        cfg.themes.forEach(function (t) {
            var card = document.createElement('div');
            card.className = 'lab-theme-card';
            card.setAttribute('data-key', t.key);
            card.innerHTML =
                '<span class="lab-active-tick"><i class="bi bi-check-circle-fill"></i></span>' +
                '<div class="lab-swatches">' +
                '<i style="background:' + esc(t.primary) + '"></i>' +
                '<i style="background:' + esc(t.secondary) + '"></i>' +
                '<i style="background:' + esc(t.card) + '"></i></div>' +
                '<div class="lab-theme-name">' + esc(t.name) + '</div>' +
                '<div class="lab-theme-key">' + esc(t.key) + '</div>';
            card.addEventListener('click', function () { selectTheme(t.key); });
            themeList.appendChild(card);
        });
    }

    function buildCss(map) {
        var css = '';
        Object.keys(map || {}).forEach(function (key) {
            if (!model.querySelector('[data-element="' + key + '"]')) return;
            ['light', 'dark'].forEach(function (mode) {
                var props = (map[key] || {})[mode] || {};
                var decl = PROPS.filter(function (p) {
                    return typeof props[p] === 'string' && props[p] !== '';
                }).map(function (p) { return p + ':' + props[p] + '!important'; }).join(';');
                if (decl) {
                    css += '#theme-model[data-mode="' + mode + '"] [data-element="' + key + '"]{' + decl + '}\n';
                }
            });
        });
        return css;
    }

    function renderOverrideCss() {
        overrideStyle.textContent = buildCss(state.overrides);
    }

    // معاينة فورية أثناء التعديل قبل الحفظ: تُدمج القيم المحفوظة مع مسوّدة العنصر المحدد.
    function renderLiveCss() {
        if (!liveStyle) return;
        var map = {};
        Object.keys(state.overrides || {}).forEach(function (k) {
            map[k] = {
                light: Object.assign({}, state.overrides[k].light || {}),
                dark: Object.assign({}, state.overrides[k].dark || {})
            };
        });
        if (state.selectedKey && state.draft) {
            var merged = map[state.selectedKey] || { light: {}, dark: {} };
            ['light', 'dark'].forEach(function (mode) {
                var d = state.draft[mode];
                if (!d) return;
                PROPS.forEach(function (p) {
                    if (d.on[p]) merged[mode][p] = d.values[p];
                    else delete merged[mode][p];
                });
            });
            map[state.selectedKey] = merged;
        }
        liveStyle.textContent = buildCss(map);
    }

    async function loadOverrides() {
        try {
            var res = await fetch(cfg.ajaxUrl + '?action=overrides&style_key=' + encodeURIComponent(state.theme.key), {
                headers: { 'Accept': 'application/json' }
            });
            var j = await res.json();
            state.overrides = j.success && j.data ? j.data : {};
        } catch (e) {
            state.overrides = {};
            toast('تعذّر تحميل تخصيصات الثيم', 'error');
        }
    }

    async function selectTheme(key) {
        var t = null;
        cfg.themes.forEach(function (x) { if (x.key === key) t = x; });
        if (!t) return;
        state.theme = t;
        state.vars = t.vars || {};

        Array.prototype.forEach.call(themeList.children, function (card) {
            card.classList.toggle('active', card.getAttribute('data-key') === key);
        });
        document.getElementById('labActiveThemeLabel').textContent = 'الثيم: ' + t.name;

        applyVars(state.mode);
        await loadOverrides();
        renderOverrideCss();
        if (liveStyle) liveStyle.textContent = '';
        if (state.selectedKey) initDraft(state.selectedKey);
    }

    // مزامنة وضع المختبر مع آلية الهيدر نفسها: data-theme على <html> + حفظ في DB،
    // حتى يتأثر الهيدر والشريط الجانبي وبقية الصفقة بالوضع الليلي/النهاري.
    function syncGlobalMode(mode) {
        var root = document.documentElement;
        root.setAttribute('data-theme', mode);
        root.classList.remove('light-mode', 'dark-mode');
        root.classList.add(mode + '-mode');

        var toLight = (mode === 'light');
        var text = document.getElementById('themeToggleText');
        var icon = document.getElementById('themeToggleIcon');
        var headerToggle = document.getElementById('headerThemeToggle');
        var headerIcon = document.getElementById('headerThemeIcon');
        if (text) text.textContent = toLight ? 'الوضع الليلي' : 'الوضع النهاري';
        if (icon) { icon.classList.toggle('fa-sun', !toLight); icon.classList.toggle('fa-moon', toLight); }
        if (headerToggle) headerToggle.title = toLight ? 'الوضع الليلي' : 'الوضع النهاري';
        if (headerIcon) { headerIcon.classList.toggle('fa-sun', !toLight); headerIcon.classList.toggle('fa-moon', toLight); }

        fetch('../../includes/toggle_theme_mode.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: 'mode=' + encodeURIComponent(mode) + '&csrf_token=' + encodeURIComponent(cfg.csrf || '')
        }).catch(function () {});
    }

    function setMode(mode, fromGlobal) {
        if (mode !== 'light' && mode !== 'dark') return;
        state.mode = mode;
        model.setAttribute('data-mode', mode);
        applyVars(mode);
        var buttons = document.querySelectorAll('.lab-mode-btn, .lab-inspector-tabs button');
        Array.prototype.forEach.call(buttons, function (b) {
            if (b.getAttribute('data-mode')) b.classList.toggle('active', b.getAttribute('data-mode') === mode);
        });
        if (!fromGlobal) syncGlobalMode(mode);
        if (state.selectedKey) renderProps();
    }

    function computedFor(el, mode) {
        var prev = model.getAttribute('data-mode');
        if (prev !== mode) {
            model.setAttribute('data-mode', mode);
            applyVars(mode);
        }
        var cs = window.getComputedStyle(el);
        var out = {};
        PROPS.forEach(function (p) { out[p] = cs.getPropertyValue(p).trim(); });
        if (prev !== mode) {
            model.setAttribute('data-mode', prev);
            applyVars(prev);
        }
        return out;
    }

    async function initDraft(key) {
        var el = model.querySelector('[data-element="' + key + '"]');
        if (!el) return;
        var token = ++state.draftToken;
        state.selectedKey = key;
        state.selectedEl = el;

        document.getElementById('labInspectorEmpty').style.display = 'none';
        document.getElementById('labInspectorSelected').style.display = 'block';
        document.getElementById('labInspectorBody').classList.add('visible');
        document.getElementById('labSelectedName').textContent = (cfg.elements || {})[key] || key;
        document.getElementById('labSelectedKey').textContent = key;
        resetBtn.disabled = true;
        if (liveStyle) liveStyle.textContent = '';

        // جلب القيم المحفوظة للعنصر من قاعدة البيانات عند كل تحديد (وليس من كاش قديم)
        var saved = { light: {}, dark: {} };
        if (state.theme) {
            try {
                var res = await fetch(cfg.ajaxUrl + '?action=element&style_key=' + encodeURIComponent(state.theme.key) +
                    '&element_key=' + encodeURIComponent(key), { headers: { 'Accept': 'application/json' } });
                var j = await res.json();
                if (j.success && j.data) saved = j.data;
            } catch (e) { /* عند تعذّر الجلب تُستخدم القيم المحسوبة كقيم افتراضية */ }
        }
        if (token !== state.draftToken) return; // تم اختيار عنصر آخر أثناء الجلب

        state.overrides[key] = saved;
        state.draft = {};
        ['light', 'dark'].forEach(function (mode) {
            var computed = computedFor(el, mode);
            var sv = saved[mode] || {};
            var values = {}, on = {};
            PROPS.forEach(function (p) {
                values[p] = typeof sv[p] === 'string' ? sv[p] : (computed[p] || '');
                if (typeof sv[p] === 'string') on[p] = true;
            });
            state.draft[mode] = { values: values, on: on, computed: computed };
        });

        renderOverrideCss();
        resetBtn.disabled = !(saved.light && Object.keys(saved.light).length) && !(saved.dark && Object.keys(saved.dark).length);
        var sel = document.getElementById('labElementSelect');
        if (sel) sel.value = key;
        renderProps();
    }

    function currentDraft() { return state.draft && state.draft[state.mode]; }

    function collectDraft() {
        if (!state.draft) return;
        Array.prototype.forEach.call(propsBox.querySelectorAll('.lab-prop'), function (row) {
            var p = row.getAttribute('data-prop');
            var d = state.draft[state.mode];
            var input = row.querySelector('.lab-prop-value');
            if (d && input) d.values[p] = input.value;
        });
    }

    function markCustom(p, row, on) {
        var d = currentDraft(); if (!d) return;
        d.on[p] = on;
        if (row) {
            row.classList.toggle('is-custom', on);
            var cb = row.querySelector('.lab-prop-on');
            if (cb) cb.checked = on;
        }
        renderLiveCss();
    }

    function setProp(p, value, row, autoOn) {
        var d = currentDraft(); if (!d) return;
        d.values[p] = value;
        if (autoOn && !d.on[p]) markCustom(p, row, true);
        else renderLiveCss();
    }

    function parseGradient(value) {
        var s = String(value || '').trim();
        // القيمة المحسوبة للعناصر غير المتدرجة هي "none"؛ نبدأ بوضع خطي ولونين افتراضيين
        // ليتمكن المستخدم من اختيار اللونين مباشرة، ويمكنه اختيار «بدون» لإلغاء التدرج.
        if (s === 'none' || s === '') return { type: 'linear', angle: 135, c1: '#22c55e', c2: '#ffffff' };
        var m = /^(linear|radial)-gradient\((.*)\)$/i.exec(s);
        if (!m) return { type: 'linear', angle: 135, c1: '#22c55e', c2: '#ffffff' };
        var inner = m[2];
        var am = /(\d+)deg/i.exec(inner);
        var parts = inner.split(',').map(function (x) { return x.trim(); });
        if (am) parts.shift();
        return {
            type: m[1].toLowerCase(),
            angle: am ? parseInt(am[1], 10) : 135,
            c1: parts[0] ? parts[0].split(/\s+/)[0] : '#22c55e',
            c2: parts[1] ? parts[1].split(/\s+/)[0] : '#ffffff'
        };
    }

    function buildGradient(g) {
        if (g.type === 'none') return 'none';
        if (g.type === 'radial') return 'radial-gradient(circle, ' + g.c1 + ' 0%, ' + g.c2 + ' 100%)';
        return 'linear-gradient(' + g.angle + 'deg, ' + g.c1 + ' 0%, ' + g.c2 + ' 100%)';
    }

    function fontOptions() {
        var out = [];
        ((cfg.props['font-family'] || {}).options || []).concat(cfg.fonts || []).forEach(function (f) {
            if (out.indexOf(f) === -1) out.push(f);
        });
        return out;
    }

    function addOption(select, value) {
        if (!select) return;
        var exists = false;
        Array.prototype.forEach.call(select.options, function (o) { if (o.value === value) exists = true; });
        if (!exists) select.appendChild(new Option(value, value));
    }

    function uploadFont(row, familyInput, fileInput) {
        var file = fileInput.files && fileInput.files[0];
        if (!file) { toast('اختر ملف خط أولاً', 'error'); return; }
        var fd = new FormData();
        fd.append('csrf_token', cfg.csrf || '');
        fd.append('family', familyInput.value.trim());
        fd.append('font_file', file);
        fetch(cfg.ajaxUrl + '?action=upload_font', {
            method: 'POST', headers: { 'Accept': 'application/json' }, body: fd
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j.success) throw new Error(j.message || 'فشل رفع الخط');
            var n = file.name.toLowerCase();
            var fmt = n.endsWith('.woff2') ? 'woff2' : n.endsWith('.woff') ? 'woff' : n.endsWith('.ttf') ? 'truetype' : 'opentype';
            fontFaceStyle.textContent += "@font-face{font-family:'" + j.family + "';src:url('" + j.url + "') format('" + fmt + "');font-display:swap;}\n";
            if ((cfg.fonts || []).indexOf(j.family) === -1) cfg.fonts = (cfg.fonts || []).concat([j.family]);
            Array.prototype.forEach.call(document.querySelectorAll('.lab-font-select'), function (sel) { addOption(sel, j.family); });
            var valueInput = row.querySelector('.lab-prop-value');
            if (valueInput) valueInput.value = j.family;
            setProp('font-family', j.family, row, true);
            toast(j.message || 'تم رفع الخط', 'success');
        }).catch(function (e) { toast(e.message || 'تعذّر رفع الخط', 'error'); });
    }

    function renderProps() {
        var d = currentDraft();
        if (!d) return;
        propsBox.innerHTML = '';
        var groups = PROP_GROUPS.slice();
        var grouped = [];
        groups.forEach(function (g) { grouped = grouped.concat(g.props); });
        var rest = PROPS.filter(function (p) { return grouped.indexOf(p) === -1; });
        if (rest.length) groups.push({ name: 'أخرى', props: rest });
        groups.forEach(function (group) {
            var visible = group.props.filter(function (p) {
                if (PROPS.indexOf(p) === -1) return false;
                if (!propFilter) return true;
                var def = cfg.props[p] || {};
                return (String(def.label || '') + ' ' + p).toLowerCase().indexOf(propFilter) !== -1;
            });
            if (!visible.length) return;
            var groupHeader = document.createElement('div');
            groupHeader.className = 'lab-group-title';
            groupHeader.textContent = group.name;
            propsBox.appendChild(groupHeader);
            visible.forEach(function (p) {
            var def = cfg.props[p] || { label: p, kind: 'text', type: 'text' };
            var kind = def.kind || def.type || 'text';
            var val = d.values[p] || '';
            var row = document.createElement('div');
            row.className = 'lab-prop' + (kind === 'color' || kind === 'gradient' ? ' is-color' : '') + (d.on[p] ? ' is-custom' : '');
            row.setAttribute('data-prop', p);

            var controlsHtml;
            if (kind === 'color') {
                controlsHtml = '<div class="lab-prop-fields"><input type="text" class="lab-prop-value" dir="ltr" value="' + esc(val) + '">' +
                    '<input type="color" class="lab-prop-picker" value="' + toHex(val) + '"></div>';
            } else if (kind === 'gradient') {
                var g = parseGradient(val);
                controlsHtml = '<div class="lab-grad-preview" style="background:' + esc(buildGradient(g)) + '"></div>' +
                    '<div class="lab-grad-row"><label>من <input type="color" class="lab-grad-c1" value="' + toHex(g.c1) + '"><input type="text" class="lab-grad-c1t" dir="ltr" value="' + esc(g.c1) + '"></label>' +
                    '<button type="button" class="lab-grad-swap" title="عكس الاتجاه"><i class="bi bi-arrow-left-right"></i></button>' +
                    '<label>إلى <input type="color" class="lab-grad-c2" value="' + toHex(g.c2) + '"><input type="text" class="lab-grad-c2t" dir="ltr" value="' + esc(g.c2) + '"></label></div>' +
                    '<div class="lab-grad-row"><label>الزاوية <input type="range" class="lab-grad-angle" min="0" max="360" step="5" value="' + g.angle + '"><span class="lab-grad-angle-v">' + g.angle + '°</span></label>' +
                    '<select class="lab-grad-type"><option value="linear"' + (g.type === 'linear' ? ' selected' : '') + '>خطي</option><option value="radial"' + (g.type === 'radial' ? ' selected' : '') + '>دائري</option><option value="none"' + (g.type === 'none' ? ' selected' : '') + '>بدون</option></select></div>' +
                    '<input type="text" class="lab-prop-value lab-grad-value" dir="ltr" value="' + esc(val) + '">';
            } else if (kind === 'range') {
                var num = parseFloat(val);
                if (!isFinite(num)) num = def.min || 0;
                num = Math.max(def.min, Math.min(def.max, num));
                controlsHtml = '<div class="lab-prop-fields"><input type="range" class="lab-prop-range" min="' + def.min + '" max="' + def.max + '" step="' + def.step + '" value="' + num + '">' +
                    '<input type="text" class="lab-prop-value" dir="ltr" value="' + esc(val) + '"><span class="lab-unit">' + esc(def.unit || '') + '</span></div>';
            } else if (kind === 'select') {
                var opts = def.options || {};
                var html = '<div class="lab-prop-fields"><select class="lab-prop-select">';
                Object.keys(opts).forEach(function (o) {
                    html += '<option value="' + esc(o) + '"' + (val === o ? ' selected' : '') + '>' + esc(opts[o]) + '</option>';
                });
                html += '<option value="__custom"' + (val && !opts[val] ? ' selected' : '') + '>أخرى…</option></select>' +
                    '<input type="text" class="lab-prop-value" dir="ltr" value="' + esc(val) + '"></div>';
                controlsHtml = html;
            } else if (kind === 'font') {
                var html = '<div class="lab-font-row"><select class="lab-font-select"><option value="__custom">أخرى (اكتب الاسم)</option>';
                fontOptions().forEach(function (f) {
                    html += '<option value="' + esc(f) + '"' + (val === f ? ' selected' : '') + '>' + esc(f) + '</option>';
                });
                html += '</select><input type="text" class="lab-prop-value" dir="ltr" value="' + esc(val) + '" placeholder="اسم الخط"></div>' +
                    '<div class="lab-font-upload"><input type="text" class="lab-font-family" placeholder="اسم العائلة (اختياري)">' +
                    '<input type="file" class="lab-font-file" accept=".woff2,.woff,.ttf,.otf">' +
                    '<button type="button" class="lab-font-upload-btn"><i class="bi bi-upload"></i> رفع خط</button></div>';
                controlsHtml = html;
            } else {
                controlsHtml = '<div class="lab-prop-fields"><input type="text" class="lab-prop-value" dir="ltr" value="' + esc(val) + '"></div>';
            }

            row.innerHTML = '<div class="lab-prop-head">' +
                '<span class="lab-prop-label"><input type="checkbox" class="lab-prop-on"' + (d.on[p] ? ' checked' : '') + ' title="تخصيص هذه الخاصية">' +
                '<span>' + esc(def.label) + ' <small style="opacity:.55">(' + esc(p) + ')</small></span></span>' +
                '<button type="button" class="lab-prop-undo" title="إعادة للقيمة المحسوبة"><i class="bi bi-arrow-counterclockwise"></i></button>' +
                '</div><div class="lab-prop-controls">' + controlsHtml + '</div>' +
                '<div class="lab-prop-hint">الحالية: ' + esc(d.computed[p] || '—') +
                (d.on[p] ? ' • <b class="lab-saved-tag">محفوظ: ' + esc(d.values[p]) + '</b>' : '') + '</div>';

            var valueInput = row.querySelector('.lab-prop-value');
            var checkbox = row.querySelector('.lab-prop-on');
            var undo = row.querySelector('.lab-prop-undo');

            function syncCompanions(value) {
                if (kind === 'color') {
                    var pk = row.querySelector('.lab-prop-picker');
                    if (pk && /^#[0-9a-f]{6}$/i.test(value.trim())) pk.value = value.trim();
                } else if (kind === 'range') {
                    var rg = row.querySelector('.lab-prop-range');
                    var n = parseFloat(value);
                    if (rg && isFinite(n)) rg.value = Math.max(def.min, Math.min(def.max, n));
                } else if (kind === 'select' || kind === 'font') {
                    var sel = row.querySelector(kind === 'font' ? '.lab-font-select' : '.lab-prop-select');
                    if (sel) {
                        var found = false;
                        Array.prototype.forEach.call(sel.options, function (o) { if (o.value === value) found = true; });
                        sel.value = found ? value : '__custom';
                        if (!found) {
                            var custom = Array.prototype.filter.call(sel.options, function (o) { return o.value === '__custom'; })[0];
                            if (custom) custom.textContent = value || 'أخرى…';
                        }
                    }
                }
            }

            valueInput.addEventListener('input', function () {
                setProp(p, valueInput.value, row, true);
                syncCompanions(valueInput.value);
            });

            checkbox.addEventListener('change', function () {
                markCustom(p, row, checkbox.checked);
                if (checkbox.checked && !currentDraft().values[p]) {
                    currentDraft().values[p] = d.computed[p] || '';
                    valueInput.value = currentDraft().values[p];
                }
            });
            undo.addEventListener('click', function () {
                var cd = currentDraft();
                cd.on[p] = false;
                cd.values[p] = cd.computed[p] || '';
                renderProps();
                renderLiveCss();
            });

            var picker = row.querySelector('.lab-prop-picker');
            if (picker) {
                picker.addEventListener('input', function () {
                    valueInput.value = picker.value;
                    setProp(p, picker.value, row, true);
                    syncCompanions(picker.value);
                });
            }
            var range = row.querySelector('.lab-prop-range');
            if (range) {
                range.addEventListener('input', function () {
                    var v = range.value + (def.unit || '');
                    valueInput.value = v;
                    setProp(p, v, row, true);
                });
            }
            var select = row.querySelector('.lab-prop-select');
            if (select) {
                select.addEventListener('change', function () {
                    if (select.value === '__custom') { valueInput.focus(); return; }
                    valueInput.value = select.value;
                    setProp(p, select.value, row, true);
                });
            }
            var fontSelect = row.querySelector('.lab-font-select');
            if (fontSelect) {
                fontSelect.addEventListener('change', function () {
                    if (fontSelect.value === '__custom') { valueInput.focus(); return; }
                    valueInput.value = fontSelect.value;
                    setProp(p, fontSelect.value, row, true);
                });
                row.querySelector('.lab-font-upload-btn').addEventListener('click', function () {
                    uploadFont(row, row.querySelector('.lab-font-family'), row.querySelector('.lab-font-file'));
                });
            }

            if (kind === 'gradient') {
                var preview = row.querySelector('.lab-grad-preview');
                var c1 = row.querySelector('.lab-grad-c1'), c1t = row.querySelector('.lab-grad-c1t');
                var c2 = row.querySelector('.lab-grad-c2'), c2t = row.querySelector('.lab-grad-c2t');
                var angle = row.querySelector('.lab-grad-angle'), angleV = row.querySelector('.lab-grad-angle-v');
                var type = row.querySelector('.lab-grad-type');
                function applyGradient() {
                    var gg = { type: type.value, angle: parseInt(angle.value, 10), c1: c1t.value.trim() || c1.value, c2: c2t.value.trim() || c2.value };
                    var str = buildGradient(gg);
                    preview.style.background = str;
                    valueInput.value = str;
                    setProp(p, str, row, true);
                }
                c1.addEventListener('input', function () { c1t.value = c1.value; applyGradient(); });
                c1t.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(c1t.value.trim())) c1.value = c1t.value.trim(); applyGradient(); });
                c2.addEventListener('input', function () { c2t.value = c2.value; applyGradient(); });
                c2t.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(c2t.value.trim())) c2.value = c2t.value.trim(); applyGradient(); });
                angle.addEventListener('input', function () { angleV.textContent = angle.value + '°'; applyGradient(); });
                type.addEventListener('change', applyGradient);
                row.querySelector('.lab-grad-swap').addEventListener('click', function () {
                    var a = c1t.value, b = c2t.value;
                    c1t.value = b; c2t.value = a; c1.value = toHex(b); c2.value = toHex(a);
                    applyGradient();
                });
                valueInput.addEventListener('input', function () {
                    var gg = parseGradient(valueInput.value);
                    type.value = gg.type; angle.value = gg.angle; angleV.textContent = gg.angle + '°';
                    c1t.value = gg.c1; c2t.value = gg.c2; c1.value = toHex(gg.c1); c2.value = toHex(gg.c2);
                    preview.style.background = buildGradient(gg);
                });
            }
                propsBox.appendChild(row);
            });
        });
    }

    function toast(message, kind) {
        var box = document.createElement('div');
        box.textContent = message;
        box.style.cssText = 'position:fixed;bottom:24px;left:24px;z-index:99999;padding:.7rem 1.1rem;border-radius:10px;' +
            'color:#fff;font-size:.82rem;box-shadow:0 8px 24px rgba(0,0,0,.2);background:' + (kind === 'error' ? '#dc2626' : '#0d9488');
        document.body.appendChild(box);
        setTimeout(function () { box.remove(); }, 2600);
    }

    async function save() {
        if (!state.theme || !state.selectedKey || state.busy) return;
        collectDraft();
        var payload = { style_key: state.theme.key, element_key: state.selectedKey, props: {} };
        ['light', 'dark'].forEach(function (mode) {
            var d = state.draft[mode], obj = {};
            PROPS.forEach(function (p) { if (d.on[p]) obj[p] = d.values[p]; });
            payload.props[mode] = obj;
        });
        state.busy = true;
        saveBtn.disabled = true;
        try {
            var res = await fetch(cfg.ajaxUrl + '?action=save', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': cfg.csrf || '' },
                body: JSON.stringify(payload)
            });
            var j = await res.json();
            if (!j.success) throw new Error(j.message || 'فشل الحفظ');
            state.overrides[state.selectedKey] = { light: j.data.light, dark: j.data.dark };
            renderOverrideCss();
            if (liveStyle) liveStyle.textContent = '';
            initDraft(state.selectedKey);
            toast('تم حفظ خصائص العنصر', 'success');
        } catch (e) {
            toast(e.message || 'تعذّر حفظ التخصيص', 'error');
        } finally {
            state.busy = false;
            saveBtn.disabled = false;
        }
    }

    async function reset() {
        if (!state.theme || !state.selectedKey || state.busy) return;
        state.busy = true;
        resetBtn.disabled = true;
        try {
            var res = await fetch(cfg.ajaxUrl + '?action=reset', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': cfg.csrf || '' },
                body: JSON.stringify({ style_key: state.theme.key, element_key: state.selectedKey })
            });
            var j = await res.json();
            if (!j.success) throw new Error(j.message || 'فشل الإعادة');
            delete state.overrides[state.selectedKey];
            renderOverrideCss();
            if (liveStyle) liveStyle.textContent = '';
            initDraft(state.selectedKey);
            toast('تمت إعادة العنصر إلى إعدادات الثيم', 'success');
        } catch (e) {
            toast(e.message || 'تعذّر إعادة العنصر', 'error');
        } finally {
            state.busy = false;
        }
    }

    model.addEventListener('click', function (e) {
        var target = e.target.closest ? e.target.closest('[data-element]') : null;
        if (!target || !model.contains(target)) return;
        var key = target.getAttribute('data-element');
        if (!key || !(cfg.elements || {})[key]) return;
        e.preventDefault();
        Array.prototype.forEach.call(model.querySelectorAll('.lab-selected'), function (el) {
            el.classList.remove('lab-selected');
        });
        target.classList.add('lab-selected');
        initDraft(key);
    });

    // اختيار العنصر من قائمة قابلة للبحث (تصل إلى العناصر الفرعية غير الواضحة بالنقر)
    var elementSelect = document.getElementById('labElementSelect');
    var elementSearch = document.getElementById('labElementSearch');
    var elementEntries = Object.keys(cfg.elements || {});
    function fillElementSelect() {
        if (!elementSelect) return;
        var q = (elementSearch ? elementSearch.value : '').trim().toLowerCase();
        elementSelect.innerHTML = '<option value="">— اختر عنصراً —</option>';
        elementEntries.forEach(function (k) {
            var label = cfg.elements[k];
            if (q && (String(label) + ' ' + k).toLowerCase().indexOf(q) === -1) return;
            elementSelect.appendChild(new Option(label + '  (' + k + ')', k));
        });
        if (state.selectedKey) elementSelect.value = state.selectedKey;
    }
    fillElementSelect();
    if (elementSearch) elementSearch.addEventListener('input', fillElementSelect);
    if (elementSelect) elementSelect.addEventListener('change', function () {
        var key = elementSelect.value;
        if (!key) return;
        var el = model.querySelector('[data-element="' + key + '"]');
        if (!el) return;
        Array.prototype.forEach.call(model.querySelectorAll('.lab-selected'), function (x) { x.classList.remove('lab-selected'); });
        el.classList.add('lab-selected');
        initDraft(key);
    });

    var propSearch = document.getElementById('labPropSearch');
    if (propSearch) propSearch.addEventListener('input', function () {
        propFilter = propSearch.value.trim().toLowerCase();
        renderProps();
    });

    function writeDraft(mode, p, from) {
        var t = state.draft[mode];
        if (!t) return;
        if (from.on[p]) { t.values[p] = from.values[p]; t.on[p] = true; }
        else { delete t.on[p]; t.values[p] = t.computed[p] || ''; }
    }
    var copyBtn = document.getElementById('labCopyMode');
    if (copyBtn) copyBtn.addEventListener('click', function () {
        var src = currentDraft(); if (!src) return;
        var other = state.mode === 'light' ? 'dark' : 'light';
        PROPS.forEach(function (p) { writeDraft(other, p, src); });
        renderLiveCss(); renderProps();
        toast('تم نسخ الخصائص إلى الوضع ' + (other === 'light' ? 'النهاري' : 'الليلي'), 'success');
    });
    var bothBtn = document.getElementById('labApplyBoth');
    if (bothBtn) bothBtn.addEventListener('click', function () {
        var src = currentDraft(); if (!src) return;
        ['light', 'dark'].forEach(function (m) {
            if (m !== state.mode) PROPS.forEach(function (p) { writeDraft(m, p, src); });
        });
        renderLiveCss(); renderProps();
        toast('تم تطبيق الخصائص على الوضعين', 'success');
    });

    // إذا بدّل المستخدم الوضع من زر الهيدر، تنعكس الحالة على مفتاح المختبر والمعاينة
    if (window.MutationObserver) {
        new MutationObserver(function () {
            var m = document.documentElement.getAttribute('data-theme');
            if ((m === 'light' || m === 'dark') && m !== state.mode) setMode(m, true);
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    }

    Array.prototype.forEach.call(document.querySelectorAll('.lab-mode-btn, .lab-inspector-tabs button'), function (b) {
        b.addEventListener('click', function () {
            if (b.getAttribute('data-mode')) setMode(b.getAttribute('data-mode'));
        });
        if (b.getAttribute('data-mode')) {
            b.classList.toggle('active', b.getAttribute('data-mode') === state.mode);
        }
    });
    saveBtn.addEventListener('click', save);
    resetBtn.addEventListener('click', reset);

    model.setAttribute('data-mode', state.mode);
    renderThemes();
    if (cfg.themes.length) selectTheme(cfg.themes[0].key);
    else applyVars(state.mode);
})();
