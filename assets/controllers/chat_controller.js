import { Controller } from '@hotwired/stimulus';

/**
 * Progressive enhancement for the chat form: submits via fetch and appends the
 * server-rendered (escaped) message HTML. Without JavaScript the form posts normally.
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

        try {
            const response = await fetch(this.formTarget.action, {
                method: 'POST',
                body: new FormData(this.formTarget),
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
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
            this.messagesTarget.insertAdjacentHTML('beforeend', payload.html);
            this.inputTarget.value = '';
            this.updateCounter();
            this.hideStatus();
            this.scrollToEnd();
        } catch (e) {
            this.showStatus('Netzwerkfehler. Bitte prüfen Sie Ihre Verbindung.', true);
        } finally {
            this.busy = false;
            this.submitTarget.disabled = false;
            this.inputTarget.readOnly = false;
            this.inputTarget.focus();
        }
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