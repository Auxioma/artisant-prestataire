import { Controller } from '@hotwired/stimulus';

/*
 * Motif « disclosure » (menus déroulants, méga-menu) : bouton aria-expanded + panneau.
 * Échap ferme et rend le focus au bouton ; clic extérieur ou sortie du focus ferme ; un seul panneau ouvert à la fois.
 * Posé sur un <details> natif (sans cibles) : mêmes fermetures, le <summary> tenant lieu de bouton.
 */
export default class extends Controller {
    static targets = ['button', 'panel'];

    connect() {
        this.onDocumentClick = (event) => {
            if (!this.element.contains(event.target)) {
                this.close();
            }
        };
        this.onKeydown = (event) => {
            if (event.key === 'Escape' && this.isOpen()) {
                this.close();
                this.trigger()?.focus();
            }
        };
        this.onOtherOpened = (event) => {
            if (event.detail !== this) {
                this.close();
            }
        };
        document.addEventListener('click', this.onDocumentClick);
        document.addEventListener('keydown', this.onKeydown);
        document.addEventListener('tm:disclosure-opened', this.onOtherOpened);
        if (this.isDetails()) {
            this.element.addEventListener('toggle', () => this.element.open && document.dispatchEvent(new CustomEvent('tm:disclosure-opened', { detail: this })));
        }
        this.element.addEventListener('focusout', (event) => {
            if (event.relatedTarget && !this.element.contains(event.relatedTarget)) {
                this.close();
            }
        });
    }

    disconnect() {
        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('keydown', this.onKeydown);
        document.removeEventListener('tm:disclosure-opened', this.onOtherOpened);
    }

    isOpen() {
        if (this.isDetails()) {
            return this.element.open;
        }

        return this.buttonTarget.getAttribute('aria-expanded') === 'true';
    }

    isDetails() {
        return this.element instanceof HTMLDetailsElement && !this.hasButtonTarget;
    }

    trigger() {
        return this.isDetails() ? this.element.querySelector('summary') : this.buttonTarget;
    }

    toggle(event) {
        event.preventDefault();
        this.isOpen() ? this.close() : this.open();
    }

    open() {
        if (this.isDetails()) {
            this.element.open = true;
            document.dispatchEvent(new CustomEvent('tm:disclosure-opened', { detail: this }));
            return;
        }
        this.buttonTarget.setAttribute('aria-expanded', 'true');
        this.panelTarget.hidden = false;
        document.dispatchEvent(new CustomEvent('tm:disclosure-opened', { detail: this }));
    }

    close() {
        if (this.isDetails()) {
            this.element.open = false;
            return;
        }
        this.buttonTarget.setAttribute('aria-expanded', 'false');
        this.panelTarget.hidden = true;
    }
}
