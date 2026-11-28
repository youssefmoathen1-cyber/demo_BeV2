/**
 * Keyboard Shortcuts Manager - MMC System
 * نظام اختصارات لوحة المفاتيح المركزي
 */

(function() {
    'use strict';

    class KeyboardShortcutsManager {
        constructor() {
            this.shortcuts = new Map();
            this.enabled = true;
            this.helpModal = null;
            this.init();
        }

        init() {
            this.registerDefaultShortcuts();
            this.bindGlobalListener();
            this.createHelpModal();
            this.addHelpTrigger();
        }

        registerDefaultShortcuts() {
            const defaults = [
                {
                    key: '/',
                    description: 'التركيز على البحث',
                    action: () => this.focusSearch(),
                    preventDefault: true,
                    global: true
                },
                {
                    key: 'Escape',
                    description: 'إغلاق النوافذ المنبثقة والقوائم',
                    action: () => this.closeAllModalsAndDropdowns(),
                    global: true
                },
                {
                    key: 'Alt+N',
                    description: 'مريض جديد',
                    action: () => this.navigate('../patients/patients.php?action=add'),
                    global: true,
                    permission: 'patients.allow_add'
                },
                {
                    key: 'Alt+I',
                    description: 'فاتورة جديدة',
                    action: () => this.navigate('../invoices/create_invoice.php'),
                    global: true,
                    permission: 'invoices.allow_add'
                },
                {
                    key: 'Alt+R',
                    description: 'المقبوضات',
                    action: () => this.navigate('../receivables/receivables.php'),
                    global: true,
                    permission: 'receivables.allow_view'
                },
                {
                    key: 'Alt+P',
                    description: 'المدفوعات',
                    action: () => this.navigate('../payments/payments.php'),
                    global: true,
                    permission: 'payments.allow_view'
                },
                {
                    key: 'Alt+A',
                    description: 'المواعيد',
                    action: () => this.navigate('../appointments/appointments.php'),
                    global: true,
                    permission: 'appointments.allow_view'
                },
                {
                    key: 'Alt+D',
                    description: 'لوحة التحكم',
                    action: () => this.navigate('../dashboard/dashboard.php'),
                    global: true,
                    permission: 'dashboard.allow_view'
                },
                {
                    key: 'Alt+U',
                    description: 'المستخدمين',
                    action: () => this.navigate('../users/users.php'),
                    global: true,
                    permission: 'users.allow_view'
                },
                {
                    key: 'Alt+S',
                    description: 'الإعدادات',
                    action: () => this.navigate('../settings/settings.php'),
                    global: true,
                    permission: 'settings.allow_view'
                },
                {
                    key: 'F1',
                    description: 'عرض مساعدة الاختصارات',
                    action: () => this.showHelp(),
                    preventDefault: true,
                    global: true
                },
                {
                    key: '?',
                    shiftKey: true,
                    description: 'عرض مساعدة الاختصارات',
                    action: () => this.showHelp(),
                    preventDefault: true,
                    global: true
                }
            ];

            defaults.forEach(s => this.register(s));
        }

        register(shortcut) {
            const normalizedKey = this.normalizeKey(shortcut.key, shortcut.shiftKey, shortcut.ctrlKey, shortcut.altKey);
            const entry = {
                ...shortcut,
                normalizedKey,
                id: shortcut.id || normalizedKey
            };
            this.shortcuts.set(normalizedKey, entry);
        }

        unregister(key) {
            const normalizedKey = this.normalizeKey(key);
            this.shortcuts.delete(normalizedKey);
        }

        normalizeKey(key, shiftKey = false, ctrlKey = false, altKey = false) {
            let normalized = key.toUpperCase();
            const parts = [];
            if (ctrlKey) parts.push('CTRL');
            if (altKey) parts.push('ALT');
            if (shiftKey) parts.push('SHIFT');
            parts.push(normalized);
            return parts.join('+');
        }

        parseEvent(e) {
            const parts = [];
            if (e.ctrlKey || e.metaKey) parts.push('CTRL');
            if (e.altKey) parts.push('ALT');
            if (e.shiftKey) parts.push('SHIFT');
            parts.push(e.key.toUpperCase());
            return parts.join('+');
        }

        isInputFocused() {
            const active = document.activeElement;
            if (!active) return false;
            const tag = active.tagName.toLowerCase();
            const type = (active.type || '').toLowerCase();
            return tag === 'input' || tag === 'textarea' || tag === 'select' ||
                   active.isContentEditable ||
                   (tag === 'input' && ['text', 'search', 'email', 'password', 'number', 'tel', 'url'].includes(type));
        }

        bindGlobalListener() {
            document.addEventListener('keydown', (e) => {
                if (!this.enabled) return;

                const isInput = this.isInputFocused();
                const eventKey = this.parseEvent(e);

                this.shortcuts.forEach((shortcut, normalizedKey) => {
                    if (normalizedKey !== eventKey) return;

                    if (!shortcut.global && isInput) return;
                    if (shortcut.global && isInput && !shortcut.allowInInput) return;

                    if (this.hasPermission(shortcut.permission)) {
                        if (shortcut.preventDefault) {
                            e.preventDefault();
                        }
                        shortcut.action(e);
                    }
                });
            }, true);
        }

        hasPermission(perm) {
            if (!perm) return true;
            return window.userPermissions && window.userPermissions[perm] === true;
        }

        focusSearch() {
            const searchInputs = document.querySelectorAll('input[type="search"], input[name="search"], #searchInput, .filter-input');
            for (const input of searchInputs) {
                if (input.offsetParent !== null) {
                    input.focus();
                    input.select();
                    return true;
                }
            }
            return false;
        }

        closeAllModalsAndDropdowns() {
            document.querySelectorAll('.modal.show, .dropdown-menu.show').forEach(el => {
                const modal = bootstrap.Modal.getInstance(el);
                if (modal) modal.hide();
                else el.classList.remove('show');
            });
            document.querySelectorAll('[data-bs-dismiss="modal"]').forEach(btn => btn.click());
        }

        navigate(url) {
            window.location.href = url;
        }

        createHelpModal() {
            const modalHtml = `
                <div class="modal fade" id="keyboardShortcutsHelpModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-lg modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title"><i class="fas fa-keyboard me-2"></i>اختصارات لوحة المفاتيح</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row" id="shortcutsHelpContent"></div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            document.body.insertAdjacentHTML('beforeend', modalHtml);
            this.helpModal = new bootstrap.Modal(document.getElementById('keyboardShortcutsHelpModal'));
        }

        addHelpTrigger() {
            document.addEventListener('keydown', (e) => {
                if ((e.key === 'F1' || (e.key === '?' && e.shiftKey)) && !this.isInputFocused()) {
                    e.preventDefault();
                    this.showHelp();
                }
            }, true);
        }

        showHelp() {
            const container = document.getElementById('shortcutsHelpContent');
            if (!container) return;

            const categorized = this.categorizeShortcuts();
            let html = '';

            for (const [category, shortcuts] of Object.entries(categorized)) {
                html += `
                    <div class="col-12 col-md-6 mb-3">
                        <h6 class="text-primary border-bottom pb-2">${category}</h6>
                        <div class="shortcuts-list">
                `;
                shortcuts.forEach(s => {
                    html += `
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                            <kbd class="shortcut-keys">${this.formatKeysForDisplay(s.normalizedKey)}</kbd>
                            <span class="text-muted ms-3">${s.description}</span>
                        </div>
                    `;
                });
                html += '</div></div>';
            }

            container.innerHTML = html;
            this.helpModal.show();
        }

        categorizeShortcuts() {
            const categories = {
                'عام': [],
                'تنقل': [],
                'إجراءات': []
            };

            this.shortcuts.forEach(s => {
                if (['/', 'ESCAPE', 'F1', 'SHIFT+?'].includes(s.normalizedKey)) {
                    categories['عام'].push(s);
                } else if (s.normalizedKey.startsWith('ALT+')) {
                    categories['تنقل'].push(s);
                } else {
                    categories['إجراءات'].push(s);
                }
            });

            return categories;
        }

        formatKeysForDisplay(normalizedKey) {
            return normalizedKey.split('+').map(k => {
                const keyMap = {
                    'ESCAPE': 'Esc',
                    'CONTROL': 'Ctrl',
                    'ALT': 'Alt',
                    'SHIFT': 'Shift',
                    'META': '⌘'
                };
                return keyMap[k] || k;
            }).join(' + ');
        }

        setEnabled(enabled) {
            this.enabled = enabled;
        }

        getAllShortcuts() {
            return Array.from(this.shortcuts.values());
        }
    }

    window.KeyboardShortcutsManager = KeyboardShortcutsManager;

    document.addEventListener('DOMContentLoaded', () => {
        window.keyboardShortcuts = new KeyboardShortcutsManager();

        if (window.userPermissions) {
            window.keyboardShortcuts.shortcuts.forEach(s => {
                if (s.permission && !window.userPermissions[s.permission]) {
                    s.disabled = true;
                }
            });
        }
    });
})();