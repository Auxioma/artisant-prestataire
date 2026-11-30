/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * P06 — sélection de plusieurs métiers dans l'annuaire (<details> natif : fonctionne sans JavaScript). Ajoute la
 * recherche dans la liste, le compteur, « Tout décocher », la fermeture par Échap ou clic extérieur.
 */
export default class extends Controller {
    static targets = ['summary', 'search', 'option', 'group', 'empty', 'clear'];

    connect() {
        this.searchTarget.hidden = false;
        this.count();
        this.onDocumentClick = (event) => {
            if (this.element.open && !this.element.contains(event.target)) {
                this.element.open = false;
            }
        };
        this.onKeydown = (event) => {
            if (event.key === 'Escape' && this.element.open) {
                this.element.open = false;
                this.element.querySelector('summary').focus();
            }
        };
        document.addEventListener('click', this.onDocumentClick);
        document.addEventListener('keydown', this.onKeydown);
    }

    disconnect() {
        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('keydown', this.onKeydown);
    }

    toggled() {
        if (this.element.open && window.matchMedia('(pointer: fine)').matches) {
            this.searchTarget.focus();
        }
    }

    filter() {
        const words = this.searchTarget.value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').split(/\s+/).filter(Boolean);
        let visible = 0;
        this.optionTargets.forEach((option) => {
            const terms = option.dataset.terms.normalize('NFD').replace(/[̀-ͯ]/g, '');
            option.hidden = !words.every((word) => terms.includes(word));
            visible += option.hidden ? 0 : 1;
        });
        this.groupTargets.forEach((group) => {
            group.hidden = !group.querySelector('.tm-check:not([hidden])');
        });
        this.emptyTarget.hidden = visible > 0;
    }

    count() {
        const checked = this.optionTargets.filter((option) => option.querySelector('input').checked);
        this.summaryTarget.textContent = checked.length === 0
            ? 'Tous les métiers'
            : (checked.length === 1 ? checked[0].textContent.trim() : `${checked.length} métiers`);
        this.clearTarget.hidden = checked.length === 0;
    }

    clear() {
        this.optionTargets.forEach((option) => {
            option.querySelector('input').checked = false;
        });
        this.count();
    }
}
