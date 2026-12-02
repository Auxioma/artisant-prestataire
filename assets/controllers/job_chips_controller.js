/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Plusieurs métiers dans la barre de recherche principale (accueil, « Nos professionnels », catégories, résultats) :
 * chaque métier choisi dans la saisie assistée devient une pastille (champ caché `metiers[]`, retirable) et la saisie
 * se vide pour en ajouter un autre, jusqu'à `max`. Posé sur le même élément que le contrôleur autocomplete, dont il
 * écoute l'événement `autocomplete:selected`. Retour arrière dans une saisie vide : retire la dernière pastille.
 */
export default class extends Controller {
    static targets = ['input', 'value', 'chips'];
    static values = { max: { type: Number, default: 10 }, more: { type: String, default: 'Ajouter un métier…' } };

    connect() {
        this.placeholder = this.inputTarget.getAttribute('placeholder') ?? '';
        this.onKeydown = (event) => {
            if ('Backspace' === event.key && '' === this.inputTarget.value) {
                const last = this.chipsTarget.querySelector('li:last-child');
                if (last) {
                    event.preventDefault();
                    this.remove({ currentTarget: last.querySelector('button') });
                }
            }
        };
        this.inputTarget.addEventListener('keydown', this.onKeydown);
        this.sync();
    }

    disconnect() {
        this.inputTarget.removeEventListener('keydown', this.onKeydown);
    }

    pick(event) {
        if ('metier' !== event.detail?.scope) {
            return;
        }
        const slug = event.detail.value;
        const label = this.inputTarget.value.trim();
        this.inputTarget.value = '';
        this.valueTarget.value = '';
        if (!slug || this.slugs().includes(slug) || this.slugs().length >= this.maxValue) {
            this.sync();
            return;
        }
        const chip = document.createElement('li');
        chip.className = 'tm-job-chips__chip';
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'metiers[]';
        hidden.value = slug;
        const text = document.createElement('span');
        text.textContent = label;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'tm-job-chips__remove';
        button.setAttribute('aria-label', `Retirer ${label}`);
        button.dataset.action = 'job-chips#remove';
        button.textContent = '×';
        chip.append(hidden, text, button);
        this.chipsTarget.append(chip);
        this.sync();
        this.inputTarget.focus();
    }

    remove(event) {
        event.currentTarget.closest('li')?.remove();
        this.sync();
        this.inputTarget.focus();
    }

    slugs() {
        return [...this.chipsTarget.querySelectorAll('input[name="metiers[]"]')].map((input) => input.value);
    }

    sync() {
        const count = this.slugs().length;
        this.chipsTarget.hidden = 0 === count;
        this.inputTarget.setAttribute('placeholder', 0 === count ? this.placeholder : this.moreValue);
        this.inputTarget.disabled = count >= this.maxValue;
    }
}
