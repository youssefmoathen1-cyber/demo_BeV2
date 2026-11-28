(function() {
    'use strict';

    class DashboardWidgetManager {
        constructor(options) {
            this.options = Object.assign({
                containerSelector: '.dashboard-widgets',
                widgetSelector: '.dashboard-widget',
                handleSelector: '.widget-handle',
                saveUrl: '../includes/save_widget_preferences.php'
            }, options);

            this.widgetOrder = [];
            this.widgetVisibility = {};
            this.init();
        }

        init() {
            this.loadState();
            this.applyVisibility();
            this.bindToggleEvents();
            this.initDragAndDrop();
            this.addSettingsUI();
        }

        loadState() {
            var widgets = document.querySelectorAll(this.options.widgetSelector);
            widgets.forEach(function(w, index) {
                var key = w.dataset.widgetKey;
                if (!key) return;
                // Default: visible
                this.widgetOrder.push(key);
                this.widgetVisibility[key] = w.style.display !== 'none';
            }.bind(this));

            // If we saved preferences, override defaults
            var saved = localStorage.getItem('dashboard_widget_order');
            if (saved) {
                try {
                    var parsed = JSON.parse(saved);
                    if (Array.isArray(parsed) && parsed.length > 0) {
                        this.widgetOrder = parsed;
                    }
                } catch(e) {}
            }
        }

        applyVisibility() {
            var container = document.querySelector(this.options.containerSelector);
            if (!container) return;
            var widgets = container.querySelectorAll(this.options.widgetSelector);
            var fragment = document.createDocumentFragment();

            // Reorder widgets based on saved order
            this.widgetOrder.forEach(function(key) {
                var w = container.querySelector('[data-widget-key="' + key + '"]');
                if (w) {
                    fragment.appendChild(w);
                    if (this.widgetVisibility[key] === false) {
                        w.style.display = 'none';
                    } else {
                        w.style.display = '';
                    }
                }
            }.bind(this));

            // Append any widgets not in saved order
            widgets.forEach(function(w) {
                if (!fragment.contains(w)) {
                    fragment.appendChild(w);
                }
            });

            container.appendChild(fragment);
        }

        bindToggleEvents() {
            document.addEventListener('click', function(e) {
                var toggle = e.target.closest('[data-widget-toggle]');
                if (toggle) {
                    e.preventDefault();
                    var key = toggle.dataset.widgetToggle;
                    this.toggleWidget(key);
                }
            }.bind(this));
        }

        toggleWidget(key) {
            var widget = document.querySelector('[data-widget-key="' + key + '"]');
            if (!widget) return;

            var isVisible = widget.style.display !== 'none';
            if (isVisible) {
                widget.style.display = 'none';
                this.widgetVisibility[key] = false;
            } else {
                widget.style.display = '';
                this.widgetVisibility[key] = true;
            }

            this.savePreferences();
        }

        initDragAndDrop() {
            var container = document.querySelector(this.options.containerSelector);
            if (!container) return;

            var dragSrcEl = null;

            container.addEventListener('dragstart', function(e) {
                var widget = e.target.closest(this.options.widgetSelector);
                if (!widget) return;
                var handle = widget.querySelector(this.options.handleSelector);
                if (handle && !handle.contains(e.target)) return;

                dragSrcEl = widget;
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/html', widget.innerHTML);
                widget.classList.add('dragging');
            }.bind(this));

            container.addEventListener('dragenter', function(e) {
                var widget = e.target.closest(this.options.widgetSelector);
                if (!widget || widget === dragSrcEl) return;
                widget.classList.add('drag-over');
                e.preventDefault();
            }.bind(this));

            container.addEventListener('dragover', function(e) {
                e.preventDefault();
            });

            container.addEventListener('dragleave', function(e) {
                var widget = e.target.closest(this.options.widgetSelector);
                if (widget) widget.classList.remove('drag-over');
            }.bind(this));

            container.addEventListener('drop', function(e) {
                e.preventDefault();
                var target = e.target.closest(this.options.widgetSelector);
                if (!target || target === dragSrcEl || !dragSrcEl) return;

                target.classList.remove('drag-over');

                var allWidgets = Array.from(container.querySelectorAll(this.options.widgetSelector));
                var fromIndex = allWidgets.indexOf(dragSrcEl);
                var toIndex = allWidgets.indexOf(target);

                if (fromIndex < toIndex) {
                    target.parentNode.insertBefore(dragSrcEl, target.nextSibling);
                } else {
                    target.parentNode.insertBefore(dragSrcEl, target);
                }

                this.updateOrder();
                dragSrcEl = null;
            }.bind(this));

            container.addEventListener('dragend', function(e) {
                var widgets = container.querySelectorAll(this.options.widgetSelector);
                widgets.forEach(function(w) { w.classList.remove('dragging'); w.classList.remove('drag-over'); });
                dragSrcEl = null;
            }.bind(this));
        }

        updateOrder() {
            var container = document.querySelector(this.options.containerSelector);
            var widgets = container.querySelectorAll(this.options.widgetSelector);
            this.widgetOrder = Array.from(widgets).map(function(w) { return w.dataset.widgetKey; });
            this.savePreferences();
        }

        savePreferences() {
            var data = [];
            this.widgetOrder.forEach(function(key) {
                data.push({
                    widget_key: key,
                    is_visible: this.widgetVisibility[key] !== false ? 1 : 0,
                    sort_order: data.length + 1
                });
            }.bind(this));

            // Save to localStorage as fallback
            localStorage.setItem('dashboard_widget_order', JSON.stringify(this.widgetOrder));

            // Save to server
            fetch(this.options.saveUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': window.csrfToken || ''
                },
                body: JSON.stringify({ widgets: data })
            }).catch(function(err) {
                console.warn('Failed to save widget preferences:', err);
            });
        }

        addSettingsUI() {
            var container = document.querySelector(this.options.containerSelector);
            if (!container) return;

            var widgets = container.querySelectorAll(this.options.widgetSelector);
            widgets.forEach(function(w) {
                if (!w.querySelector('.widget-actions')) {
                    var actions = document.createElement('div');
                    actions.className = 'widget-actions';
                    actions.innerHTML = '<span class="widget-handle" draggable="true" title="اسحب لإعادة الترتيب"><i class="fas fa-grip-lines"></i></span>' +
                        '<a href="#" class="widget-toggle-btn" data-widget-toggle="' + (w.dataset.widgetKey || '') + '" title="إظهار/إخفاء">' +
                        '<i class="fas fa-eye"></i></a>';
                    var header = w.querySelector('.panel-header, .widget-header');
                    if (header) {
                        header.appendChild(actions);
                    } else {
                        w.insertBefore(actions, w.firstChild);
                    }
                }
            }.bind(this));

            // Add "manage widgets" button
            var pageHeader = document.querySelector('.page-header') || document.querySelector('.db-wrap');
            if (pageHeader && !document.getElementById('manageWidgetsBtn')) {
                var manageBtn = document.createElement('button');
                manageBtn.id = 'manageWidgetsBtn';
                manageBtn.className = 'btn btn-sm btn-outline-primary me-2';
                manageBtn.innerHTML = '<i class="fas fa-th-large me-1"></i>إدارة الودجتس';
                manageBtn.onclick = this.showWidgetManagerModal.bind(this);
                var headerActions = pageHeader.querySelector('.d-flex > div:last-child, .d-flex');
                if (headerActions) {
                    headerActions.appendChild(manageBtn);
                }
            }
        }

        showWidgetManagerModal() {
            // Remove existing modal if any
            var existing = document.getElementById('widgetManagerModal');
            if (existing) existing.remove();

            var widgets = document.querySelectorAll(this.options.widgetSelector);
            var itemsHtml = '';
            widgets.forEach(function(w) {
                var key = w.dataset.widgetKey;
                var title = w.dataset.widgetTitle || key;
                var isVisible = w.style.display !== 'none';
                var icon = isVisible ? 'fa-eye text-success' : 'fa-eye-slash text-muted';
                itemsHtml += '<div class="d-flex align-items-center justify-content-between py-2 border-bottom" data-widget-key="' + key + '">' +
                    '<span><i class="fas fa-grip-vertical me-2 cursor-move" style="cursor:grab;color:var(--text-muted);"></i>' +
                    '<span>' + title + '</span></span>' +
                    '<button class="btn btn-sm btn-link widget-manager-toggle" data-widget-key="' + key + '">' +
                    '<i class="fas ' + icon + ' fa-lg"></i></button></div>';
            }.bind(this));

            var modalHtml = '<div class="modal fade" id="widgetManagerModal" tabindex="-1" aria-hidden="true">' +
                '<div class="modal-dialog modal-dialog-centered">' +
                '<div class="modal-content"><div class="modal-header"><h5 class="modal-title"><i class="fas fa-th-large me-2"></i>إدارة ودجتس لوحة التحكم</h5>' +
                '<button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>' +
                '<div class="modal-body"><p class="small text-muted mb-3">اسحب لإعادة الترتيب. اضغط على الأيقونة لإظهار/إخفاء الودجت.</p>' +
                '<div id="widgetManagerList">' + itemsHtml + '</div></div>' +
                '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button></div></div></div></div>';

            document.body.insertAdjacentHTML('beforeend', modalHtml);
            var modal = new bootstrap.Modal(document.getElementById('widgetManagerModal'));
            modal.show();

            // Bind toggle events in modal
            document.querySelectorAll('.widget-manager-toggle').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    var key = this.dataset.widgetKey;
                    var icon = this.querySelector('i');
                    var isVisible = icon.classList.contains('fa-eye');
                    if (isVisible) {
                        icon.className = 'fas fa-eye-slash fa-lg text-muted';
                    } else {
                        icon.className = 'fas fa-eye fa-lg text-success';
                    }
                    this._widgetKey = key;
                    this.toggleWidget(key);
                    // Re-trigger visibility on the actual widget
                    var actualWidget = document.querySelector('[data-widget-key="' + key + '"]');
                    if (actualWidget) {
                        if (isVisible) {
                            actualWidget.style.display = 'none';
                        } else {
                            actualWidget.style.display = '';
                        }
                    }
                }.bind(this));
            }.bind(this));

            // Drag and drop in the modal
            var list = document.getElementById('widgetManagerList');
            if (list) {
                var dragItem = null;
                list.addEventListener('dragstart', function(e) {
                    dragItem = e.target.closest('[data-widget-key]');
                    if (dragItem) e.dataTransfer.effectAllowed = 'move';
                });
                list.addEventListener('dragover', function(e) { e.preventDefault(); });
                list.addEventListener('drop', function(e) {
                    e.preventDefault();
                    var target = e.target.closest('[data-widget-key]');
                    if (!target || !dragItem || target === dragItem) return;
                    var rect = target.getBoundingClientRect();
                    var mid = rect.top + rect.height / 2;
                    if (e.clientY < mid) {
                        target.parentNode.insertBefore(dragItem, target);
                    } else {
                        target.parentNode.insertBefore(dragItem, target.nextSibling);
                    }
                    dragItem = null;
                });
                list.querySelectorAll('[data-widget-key]').forEach(function(el) {
                    el.draggable = true;
                });
            }

            // Save button in footer
            var footer = document.querySelector('#widgetManagerModal .modal-footer');
            if (footer) {
                var saveBtn = document.createElement('button');
                saveBtn.type = 'button';
                saveBtn.className = 'btn btn-primary';
                saveBtn.innerHTML = '<i class="fas fa-save me-1"></i>حفظ التغييرات';
                saveBtn.onclick = function() {
                    // Apply order from modal to actual dashboard
                    var orderedKeys = Array.from(list.querySelectorAll('[data-widget-key]')).map(function(el) {
                        return el.dataset.widgetKey;
                    });
                    var container = document.querySelector(this.options.containerSelector);
                    if (container) {
                        orderedKeys.forEach(function(key) {
                            var w = container.querySelector('[data-widget-key="' + key + '"]');
                            if (w) container.appendChild(w);
                        });
                    }
                    modal.hide();
                }.bind(this);
                footer.appendChild(saveBtn);
            }
        }
    }

    window.DashboardWidgetManager = DashboardWidgetManager;

    // Auto-init on DOM ready
    document.addEventListener('DOMContentLoaded', function() {
        if (document.querySelector('.dashboard-widgets')) {
            window.dashboardWidgets = new DashboardWidgetManager();
        }
    });
})();