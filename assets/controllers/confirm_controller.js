import { Controller } from '@hotwired/stimulus';

/**
 * Asks for confirmation before submitting a destructive form (inline handlers are blocked by the CSP).
 */
export default class extends Controller {
    static values = { message: String };

    submit(event) {
        if (!window.confirm(this.messageValue || 'Sind Sie sicher?')) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }
}