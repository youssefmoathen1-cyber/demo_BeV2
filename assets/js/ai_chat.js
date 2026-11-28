/**
 * AI Chat Widget - المساعد الذكي للعيادة
 */
;(function() {
    'use strict';

    var API_URL = window._aiChatApiUrl || (window.BASE_URL || '') + '/pages/api/chat.php';
    var conversationId = null;
    var isOpen = false;
    var isLoading = false;
    var userId = null;

    var SUGGESTIONS = [
        'حجز موعد جديد',
        'جدول طبيب اليوم',
        'البحث عن مريض',
        'إنشاء فاتورة',
        'مواعيد الغد'
    ];

    function init() {
        userId = typeof window._aiUserId !== 'undefined' ? window._aiUserId : null;
        buildWidget();
        attachEvents();
    }

    function buildWidget() {
        var container = document.createElement('div');
        container.id = 'aiChatWidget';
        container.innerHTML =
            '<button class="ai-chat-fab" id="aiChatFab" aria-label="المساعد الذكي">' +
                '<span class="pulse"></span>' +
                '<i class="fas fa-robot"></i>' +
            '</button>' +
            '<div class="ai-chat-panel" id="aiChatPanel">' +
                '<div class="ai-chat-header">' +
                    '<div>' +
                        '<h6><i class="fas fa-robot ms-1"></i>المساعد الذكي</h6>' +
                        '<div class="ai-status"><span class="dot"></span>متصل</div>' +
                    '</div>' +
                    '<button class="ai-chat-close" id="aiChatClose"><i class="fas fa-times"></i></button>' +
                '</div>' +
                '<div class="ai-chat-messages" id="aiChatMessages">' +
                    '<div class="ai-chat-welcome">' +
                        '<i class="fas fa-robot"></i>' +
                        '<p>مرحباً! أنا المساعد الذكي للعيادة.<br>كيف يمكنني مساعدتك؟</p>' +
                    '</div>' +
                '</div>' +
                '<div class="ai-suggestions" id="aiSuggestions">' +
                    SUGGESTIONS.map(function(s) {
                        return '<span class="ai-suggestion-chip" data-query="' + s + '">' + s + '</span>';
                    }).join('') +
                '</div>' +
                '<div class="ai-chat-input-area">' +
                    '<textarea class="ai-chat-input" id="aiChatInput" rows="1" placeholder="اكتب سؤالك هنا..." enterkeyhint="send"></textarea>' +
                    '<button class="ai-chat-send" id="aiChatSend" disabled><i class="fas fa-paper-plane"></i></button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(container);
    }

    function attachEvents() {
        var fab = document.getElementById('aiChatFab');
        var panel = document.getElementById('aiChatPanel');
        var close = document.getElementById('aiChatClose');
        var input = document.getElementById('aiChatInput');
        var send = document.getElementById('aiChatSend');
        var messages = document.getElementById('aiChatMessages');

        fab.addEventListener('click', function() {
            isOpen = !isOpen;
            panel.classList.toggle('open', isOpen);
            if (isOpen) {
                setTimeout(function() { input.focus(); }, 300);
                messages.scrollTop = messages.scrollHeight;
            }
        });

        close.addEventListener('click', function() {
            isOpen = false;
            panel.classList.remove('open');
        });

        input.addEventListener('input', function() {
            send.disabled = this.value.trim().length === 0;
            this.style.height = 'auto';
            this.style.height = Math.min(this.scrollHeight, 120) + 'px';
        });

        input.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
            }
        });

        send.addEventListener('click', sendMessage);

        document.getElementById('aiSuggestions').addEventListener('click', function(e) {
            var chip = e.target.closest('.ai-suggestion-chip');
            if (chip) {
                document.getElementById('aiChatInput').value = chip.dataset.query;
                send.disabled = false;
                sendMessage();
            }
        });
    }

    function sendMessage() {
        var input = document.getElementById('aiChatInput');
        var send = document.getElementById('aiChatSend');
        var query = input.value.trim();
        if (!query || isLoading) return;

        input.value = '';
        input.style.height = 'auto';
        send.disabled = true;

        addMessage(query, 'user');
        removeWelcome();
        showTyping();
        isLoading = true;

        var body = JSON.stringify({
            query: query,
            conversation_id: conversationId
        });

        fetch(API_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: body
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            hideTyping();
            if (data.action_url) {
                window.location.href = data.action_url;
            } else if (data.success && data.response) {
                conversationId = data.conversation_id || null;
                addMessage(data.response, 'bot');
            } else {
                addMessage(data.message || 'عذراً، حدث خطأ في معالجة طلبك', 'bot');
            }
        })
        .catch(function() {
            hideTyping();
            addMessage('عذراً، تعذر الاتصال بالمساعد الذكي', 'bot');
        })
        .then(function() {
            isLoading = false;
        });
    }

    function addMessage(text, type) {
        var messages = document.getElementById('aiChatMessages');
        var now = new Date();
        var time = now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0');
        var div = document.createElement('div');
        div.className = 'ai-msg ' + type;
        var urlRegex = /(\/?Final_BC\/[^\s]+)/g;
        var lastIdx = 0;
        var match;
        while ((match = urlRegex.exec(text)) !== null) {
            if (match.index > lastIdx) {
                div.appendChild(document.createTextNode(text.slice(lastIdx, match.index)));
            }
            var link = document.createElement('a');
            link.href = match[1];
            link.target = '_self';
            link.textContent = '🔗 فتح إضبارة المريض';
            link.style.cssText = 'color:#fff;text-decoration:underline;font-weight:bold;display:inline-block;padding:6px 12px;background:rgba(255,255,255,0.2);border-radius:8px;margin:4px 0;';
            link.addEventListener('click', function(e) {
                e.preventDefault();
                window.open(this.href, '_blank');
            });
            div.appendChild(link);
            lastIdx = match.index + match[0].length;
        }
        if (lastIdx < text.length) {
            div.appendChild(document.createTextNode(text.slice(lastIdx)));
        }
        var timeSpan = document.createElement('span');
        timeSpan.className = 'msg-time';
        timeSpan.textContent = time;
        div.appendChild(timeSpan);
        messages.appendChild(div);
        messages.scrollTop = messages.scrollHeight;
    }

    function removeWelcome() {
        var welcome = document.querySelector('.ai-chat-welcome');
        if (welcome) welcome.remove();
    }

    function showTyping() {
        var messages = document.getElementById('aiChatMessages');
        var div = document.createElement('div');
        div.className = 'ai-typing';
        div.id = 'aiTyping';
        div.innerHTML = '<span></span><span></span><span></span>';
        messages.appendChild(div);
        messages.scrollTop = messages.scrollHeight;
    }

    function hideTyping() {
        var typing = document.getElementById('aiTyping');
        if (typing) typing.remove();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
