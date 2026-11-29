import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['source', 'button'];

    async copy() {
        try {
            await navigator.clipboard.writeText(this.sourceTarget.value || this.sourceTarget.textContent);
            this.buttonTarget.textContent = 'Kopiert';
        } catch (e) {
            this.sourceTarget.select?.();
        }
    }
}