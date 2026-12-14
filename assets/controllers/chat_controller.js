import { Controller } from '@hotwired/stimulus';

/**
 * Progressive enhancement for the chat form. With JavaScript the message is sent to the
 * streaming endpoint and the answer is rendered token by token (Server-Sent-Events);
 * without JavaScript the form posts normally and the full page answer arrives at once.
 *
 * Protocol of POST <conversation>/stream (Content-Type: text/event-stream):
 *   event: delta  data: {"text": "..."}          answer token chunk
 *   event: tool   data: {"tool": "...", "status": "..."}
 *   event: done   data: {"html": "...", "role": "...", "deltas": n}
 *   event: error  data: {"message": "..."}
 * The streamed bubble is replaced by the server-rendered "done" html, which carries
 * sources, tool details and token counts; deltas are inserted as text nodes only.
 */
export default class extends Controller {
    static targets = ['form', 'messages', 'input', 'submit', 'status', 'counter'];
    static values = { max: Number };

    connect() {
        this.scrollToEnd();
        this.updateCounter();
    }

    keydown(event) {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            this.formTarget.requestSubmit();
        }
    }

    updateCounter() {
        if (!this.hasCounterTarget || !this.hasInputTarget) {
            return;
        }
        const length = this.inputTarget.value.length;
        this.counterTarget.textContent = `${length.toLocaleString('de-DE')} / ${this.maxValue.toLocaleString('de-DE')}`;
        this.counterTarget.classList.toggle('text-red-600', length > this.maxValue);
    }

    async submit(event) {
        event.preventDefault();
        const text = this.inputTarget.value.trim();
        if (text === '' || this.busy) {
            return;
        }
        this.busy = true;
        this.submitTarget.disabled = true;
        this.inputTarget.readOnly = true;
        this.showStatus('Antwort wird erstellt …', false);

        this.appendUserBubble(text);
        this.inputTarget.value = '';
        this.updateCounter();

        try {
            const response = await fetch(this.streamUrl(), {
                method: 'POST',
                body: new FormData(this.formTarget),
                headers: { Accept: 'text/event-stream' },
                credentials: 'same-origin',
            });
            const contentType = response.headers.get('Content-Type') || '';
            if (response.ok && contentType.includes('text/event-stream')) {
                await this.consumeStream(response);
            } else {
                let payload = {};
                try {
                    payload = await response.json();
                } catch (e) {
                    payload = { error: 'Unerwartete Antwort des Servers. Bitte laden Sie die Seite neu.' };
                }
                if (!response.ok) {
                    this.showStatus(payload.error || 'Die Nachricht konnte nicht gesendet werden.', true);
                    return;
                }
                this.finish(payload.html);
            }
        } catch (e) {
            this.showStatus('Netzwerkfehler. Bitte prüfen Sie Ihre Verbindung.', true);
        } finally {
            this.busy = false;
            this.submitTarget.disabled = false;
            this.inputTarget.readOnly = false;
            this.inputTarget.focus();
        }
    }

    /**
     * Reads the SSE body chunk by chunk, dispatches complete events. The streamed
     * bubble is created on the first delta and filled with plain text nodes.
     */
    async consumeStream(response) {
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        let bubble = null;

        const dispatch = (raw) => {
            let event = 'message';
            let data = '';
            for (const line of raw.split('\n')) {
                if (line.startsWith('event:')) {
                    event = line.slice(6).trim();
                } else if (line.startsWith('data:')) {
                    data += line.slice(5).trim();
                }
            }
            if (!data) {
                return;
            }
            const payload = JSON.parse(data);
            if (event === 'delta') {
                if (!bubble) {
                    bubble = this.createStreamBubble();
                }
                bubble.textContent += payload.text;
                this.scrollToEnd();
            } else if (event === 'tool') {
                this.showStatus(`Werkzeug: ${payload.tool}`, false);
            } else if (event === 'error') {
                if (bubble) {
                    bubble.remove();
                }
                this.showStatus(payload.message, true);
            } else if (event === 'done') {
                this.finish(payload.html);
            }
        };

        while (true) {
            const { done, value } = await reader.read();
            if (done) {
                break;
            }
            buffer += decoder.decode(value, { stream: true });
            let boundary;
            while ((boundary = buffer.indexOf('\n\n')) !== -1) {
                dispatch(buffer.slice(0, boundary));
                buffer = buffer.slice(boundary + 2);
            }
        }
    }

    /** Local mirror of the persisted user message (server html arrives with the next full render). */
    appendUserBubble(text) {
        const wrapper = document.createElement('div');
        wrapper.className = 'mb-4 flex justify-end';
        const bubble = document.createElement('div');
        bubble.className = 'max-w-[85%] rounded-lg bg-brand-600 px-4 py-2.5 text-white';
        const prose = document.createElement('div');
        prose.className = 'prose-chat';
        prose.textContent = text;
        const time = document.createElement('div');
        time.className = 'mt-1 text-right text-[11px] text-brand-100';
        time.textContent = new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
        bubble.append(prose, time);
        wrapper.appendChild(bubble);
        this.messagesTarget.insertAdjacentElement('beforeend', wrapper);
        this.scrollToEnd();
    }

    /** Appends the assistant bubble used while tokens stream in. */
    createStreamBubble() {
        const wrapper = document.createElement('div');
        wrapper.className = 'mb-4 flex';
        wrapper.dataset.streamed = '1';
        const bubble = document.createElement('div');
        bubble.className = 'max-w-[85%] rounded-lg border border-slate-200 bg-slate-50 px-4 py-2.5 prose-chat text-slate-800';
        wrapper.appendChild(bubble);
        this.messagesTarget.insertAdjacentElement('beforeend', wrapper);
        return bubble;
    }

    /** Replaces streamed state with the final server html and resets the form. */
    finish(html) {
        this.messagesTarget.querySelector('[data-streamed]')?.remove();
        this.messagesTarget.insertAdjacentHTML('beforeend', html);
        this.updateCounter();
        this.hideStatus();
        this.scrollToEnd();
    }

    /** URL of the streaming endpoint for this conversation, derived from the form action. */
    streamUrl() {
        return this.formTarget.action.replace(/\/messages$/, '/stream');
    }

    showStatus(message, isError) {
        if (!this.hasStatusTarget) {
            return;
        }
        this.statusTarget.textContent = message;
        this.statusTarget.hidden = false;
        this.statusTarget.classList.toggle('text-red-600', isError);
        this.statusTarget.classList.toggle('text-slate-500', !isError);
    }

    hideStatus() {
        if (this.hasStatusTarget) {
            this.statusTarget.hidden = true;
        }
    }

    scrollToEnd() {
        if (this.hasMessagesTarget) {
            this.messagesTarget.scrollTop = this.messagesTarget.scrollHeight;
        }
    }
}
